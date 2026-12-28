<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Plays a computer player with a language model (docs/CORE_SPEC.md#the-language-model-driver). Each step of a session is one call:
 * the model is shown the player's state (compact, every word a player wrote cleaned and inside the data markers), told who it
 * plays and what it may call (LlmTools), and answers with tool calls, which become moves. The service plays every move through the
 * game's own actions, which check it again, so the model can ask for nothing a person could not do.
 *
 * It stops asking, and the built-in strategy plays on, when a call fails (so that wake is not wasted), when an answer cut off at the
 * token limit brings no moves, when the session's first answer brings none (unless the model ended the session itself), when the
 * player's or the game's day cap is spent, and for an empire that has fallen (starting again is the built-in's job). It ends the session, with the model's
 * part done, when the wake's own caps are reached: the admin's step cap and the cost cap. The model may also end it itself.
 */
final class LlmStrategy implements ComputerStrategy
{
    /** The most moves one answer may hold. */
    public const MOVES_PER_STEP = 8;

    /** @var array<string,string> */
    public const PERSONALITIES = [
        'builder' => 'You like to build: you grow your economy and your land steadily, keep your army modest and trade for what you lack.',
        'raider' => 'You like a fight: you keep a strong army, strike weaker neighbours when the odds are good and take what you can.',
        'trader' => 'You like a bargain: you buy cheap and sell dear, keep treaties with the neighbours and fight only when pushed.',
        'turtle' => 'You like safety: you build defences first, keep strong treaties, and attack only to answer an attack.',
    ];

    /** @var array<string,string> */
    public const DIFFICULTIES = [
        'easy' => 'You are a casual player: you sometimes make a poor choice and you keep a good part of your stores unspent.',
        'normal' => 'You are an average player: you usually make a sensible choice and spend most of what you have.',
        'hard' => 'You are a sharp player: you almost always make the best choice and put nearly all of your stores to work.',
    ];

    /** Keys of the state that are no use to the model, however big. */
    private const SKIP = ['round', 'ranking_columns', 'place', 'clock', 'turns_cap', 'turns_reminder', 'restart', 'abdicate', 'out_at', 'unread_messages',
        'out_reason', 'restarts', 'modifiers', 'news', 'reports'];

    private const VIEW_CHARS = 9000;

    private int $calls = 0;
    private int $spent = 0;
    private bool $ended = false;
    private bool $fellBack = false;

    /**
     * @param string $player the player's name, $empire the name of what it rules, $game the ruleset's name
     */
    public function __construct(
        private ComputerLlm $llm,
        private ComputerStrategy $fallback,
        private LlmTools $tools,
        private LlmPrompts $prompts,
        private string $model,
        private string $player,
        private string $game,
    ) {}

    /** How many steps a session may take: the model's own cap, and two more for the built-in strategy to finish what a failure left. */
    public function stepLimit(): int
    {
        return $this->llm->settings()->get()['steps'] + 2;
    }

    /** @return array{calls:int, cost:int, fallback:bool} what the session used */
    public function used(): array
    {
        return ['calls' => $this->calls, 'cost' => $this->spent, 'fallback' => $this->fellBack];
    }

    public function decide(ComputerContext $c): array
    {
        $empire = $c->view['empire'] ?? $c->view['side'] ?? null;   // the empire games' state, or an Orders side's
        if (!is_array($empire) || !in_array($empire['status'] ?? 'active', ['active', 'dormant'], true) || $this->fellBack) {
            return $this->fallback->decide($c);
        }
        if ($this->ended) {
            return [];
        }
        $s = $this->llm->settings()->get();
        if ($this->calls >= $s['steps'] || $this->spent >= ComputerLlmSettings::micro($s['wake_cost'])) {
            $this->ended = true;
            return [];
        }
        if ($this->llm->budgetLeft($c->userId) !== null) {
            $this->fellBack = true;
            return $this->fallback->decide($c);
        }
        $messages = [
            ['role' => 'system', 'content' => $this->prompts->system(false, ['player' => $this->player, 'empire' => (string)($empire['name'] ?? ''),
                'game' => $this->game, 'personality' => $c->personality, 'personality_note' => $this->prompts->personality($c->personality),
                'difficulty' => $c->difficulty, 'difficulty_note' => self::DIFFICULTIES[$c->difficulty] ?? self::DIFFICULTIES['normal'],
                'max_calls' => self::MOVES_PER_STEP])],
            ['role' => 'user', 'content' => $this->situation($c, $s['steps'])],
        ];
        $answer = $this->llm->complete($this->model, $messages, $this->tools->definitions());
        if (!$answer->ok) {
            $this->llm->log()->record($c->userId, 'play', $this->model, 'error', 0, 0, $answer->costMicro, 0, 0, (string)$answer->error);
            $this->llm->failed($c->userId);
            $this->fellBack = true;
            return $this->fallback->decide($c);
        }
        $this->calls++;
        $this->spent += $answer->costMicro;
        $parsed = $this->tools->parse($answer->toolCalls, self::MOVES_PER_STEP, $this->note($answer->content));
        $moves = $this->limited($parsed['moves'], $c);
        $names = array_map(static fn(ComputerMove $m): string => $m->action, $moves);
        // an answer cut off at the token limit is logged as that, never as a model that chose to do nothing, and counts as a failed call
        $this->llm->log()->record($c->userId, 'play', $this->model, $answer->cutOff ? 'cutoff' : 'ok', $answer->promptTokens, $answer->completionTokens,
            $answer->costMicro, count($moves), $parsed['dropped'] + count($parsed['moves']) - count($moves),
            ($answer->cutOff ? 'cut off at the answer limit; ' : '') . ($names === [] ? 'no moves' : implode(', ', $names))
            . ($answer->content !== '' ? ' | ' . LlmText::clean($answer->content, 200) : ''));
        if ($answer->cutOff) {
            $this->llm->failed($c->userId);
        } else {
            $this->llm->succeeded($c->userId);
        }
        // no moves from a cut-off answer, or from the session's first answer unless the model ended the session itself: the built-in
        // strategy plays on, as after a failed call, so the wake is not wasted
        if ($moves === [] && ($answer->cutOff || ($this->calls === 1 && !$parsed['ended']))) {
            $this->fellBack = true;
            return $this->fallback->decide($c);
        }
        if ($parsed['ended'] || $moves === []) {
            $this->ended = true;
        }
        return $moves;
    }

    /** A note for the moves of an answer: what the model said, short, for the admin's log. */
    private function note(string $content): string
    {
        return LlmText::clean($content, 80);
    }

    /**
     * The moves with the turn budget kept: a `turns` move asks for no more than the session's share of turns.
     * @param list<ComputerMove> $moves @return list<ComputerMove>
     */
    private function limited(array $moves, ComputerContext $c): array
    {
        $left = $c->turnBudget;
        $out = [];
        foreach ($moves as $m) {
            if ($m->action === 'turns' && isset($m->params['times']) && is_int($m->params['times'])) {
                if ($left < 1) {
                    continue;
                }
                $times = max(1, min($m->params['times'], $left, 100));
                $left -= $times;
                $m = new ComputerMove($m->action, ['times' => $times] + $m->params, $m->note);
            }
            $out[] = $m;
        }
        return $out;
    }

    // ------------------------------------------------------------------ what the model is shown

    /** The user message: what is going on, and the data inside its markers. */
    private function situation(ComputerContext $c, int $steps): string
    {
        $parts = ['Step ' . ($this->calls + 1) . ' of at most ' . $steps . ' this session.' . ($this->prompts->spendsTurns() ? ' You may spend about ' . max(0, $c->turnBudget) . ' turns now.' : ''),
            'Your ' . $this->prompts->thing() . ' as the game shows it:', LlmText::wrap('state', $this->state($c->view, $c->extra), self::VIEW_CHARS)];
        $others = $this->others($c);
        if ($others !== []) {
            $parts[] = 'Other players you may act on:';
            $parts[] = LlmText::wrap('players', (string)json_encode($others, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG), 2600);
        }
        if ($c->refused !== []) {
            $parts[] = 'The game refused these moves earlier this session, so do not repeat them:';
            $parts[] = LlmText::wrap('refused', implode('; ', array_slice($c->refused, -8)), 600);
        }
        $parts[] = 'Now choose your next moves, in character.';
        return implode("\n", $parts);
    }

    /**
     * The compact state as JSON: unneeded parts gone, every text cleaned, lists and depth cut until it fits. The ruleset's own state of
     * the player's empire (`extra`) goes in as the player's own: it is the only thing of the ruleset's that is shown, and it is cut and
     * cleaned like the rest. It holds nothing of another player.
     * @param array<string,mixed> $view @param array<string,mixed> $extra
     */
    private function state(array $view, array $extra = []): string
    {
        foreach (self::SKIP as $key) {
            unset($view[$key]);
        }
        if ($extra !== []) {
            $view['own_extra'] = $extra;
        }
        foreach (['empire', 'side'] as $own) {
            if (is_array($view[$own] ?? null)) {
                foreach (self::SKIP as $key) {
                    unset($view[$own][$key]);
                }
            }
        }
        if (is_array($view['map'] ?? null)) {
            unset($view['map']['adjacent']);   // an Orders side's units already list the places they reach
        }
        $json = '';
        foreach ([[20, 80], [12, 60], [6, 40], [3, 30]] as [$list, $text]) {
            $json = (string)json_encode(self::trim($view, $list, $text, 0), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (strlen($json) <= self::VIEW_CHARS) {
                return $json;
            }
        }
        return mb_substr($json, 0, self::VIEW_CHARS);
    }

    /** A value cut down: at most $list entries to a list, texts cleaned to $text characters, nothing deeper than six levels. */
    private static function trim(mixed $value, int $list, int $text, int $depth): mixed
    {
        if (is_string($value)) {
            return LlmText::clean($value, $text);
        }
        if (!is_array($value)) {
            return is_scalar($value) || $value === null ? $value : null;
        }
        if ($depth >= 6) {
            return null;
        }
        $out = [];
        $count = 0;
        $cap = array_is_list($value) ? $list : 60;
        foreach ($value as $k => $v) {
            if (++$count > $cap) {
                break;
            }
            $out[is_string($k) ? LlmText::clean($k, 40) : $k] = self::trim($v, $list, $text, $depth + 1);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> a few of the players the model may act on, as the family lists them */
    private function others(ComputerContext $c): array
    {
        if (!$c->has('attack') && !$c->has('cast') && !$c->has('propose_treaty') && !$c->has('declare_war')) {
            return [];
        }
        $out = [];
        foreach (array_slice($c->targets(), 0, 10) as $t) {
            $row = [];
            foreach (['empire_id', 'name', 'rank', 'score', 'networth', 'land', 'population', 'race', 'status', 'protected', 'war', 'friend', 'tag'] as $field) {
                if (isset($t[$field]) && (is_scalar($t[$field]))) {
                    $row[$field] = is_string($t[$field]) ? LlmText::clean($t[$field], 40) : $t[$field];
                }
            }
            // the ruleset's ranking columns, as the rankings page shows them
            foreach (array_slice((array)($t['columns'] ?? []), 0, 6, true) as $name => $value) {
                if (is_int($value) || is_float($value)) {
                    $row['col_' . LlmText::clean((string)$name, 20)] = $value;
                }
            }
            if ($row !== []) {
                $out[] = $row;
            }
        }
        return $out;
    }
}

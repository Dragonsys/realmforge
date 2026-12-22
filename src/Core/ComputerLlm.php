<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The language-model driver's service (docs/CORE_SPEC.md#the-language-model-driver): whether a player may be played by the model now,
 * the one call to the endpoint, and the bookkeeping of failures. It holds no game rules.
 *
 * A computer player is played by the model only when every one of these holds, otherwise the built-in strategy plays it (`blocked()`
 * names the first that fails): the player's `llm` switch and the master switch are on, there is a key and a model (the player's own, else
 * the default), the player's and the game's spend today is under its cap, and the player has not just failed three calls in a row
 * (an error, or an answer cut off at the token limit; it is tried again 30 minutes after the last). The scheduler leaves such a player to the worker while the worker's heartbeat is fresh
 * (`handledByWorker()`), and plays it with the built-in strategy when the worker has gone quiet.
 *
 * The call (`complete()`) is made only from the command line: a page load, the web cron and the scheduler's run after a response never
 * reach the endpoint, and asking from any other SAPI throws.
 */
final class ComputerLlm
{
    /** Calls in a row that fail before a player is left to the built-in strategy, and how long it is left. */
    public const MAX_FAILURES = 3;
    public const RETRY_AFTER = 1800;

    /** Seconds a call may take before it counts as failed. */
    private const TIMEOUT = 60;

    /** The most tokens a reply to a message may use: a short message, with room for a reasoning model's thinking. */
    public const CHAT_TOKENS = 800;

    /** The finish reasons (lower case) that say an answer was cut off at the token limit: OpenAI's and OpenRouter's, Anthropic's and Gemini's. */
    private const CUT_OFF = ['length', 'max_tokens', 'max_output_tokens'];

    private LlmTransport $transport;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private ComputerLlmSettings $settings,
        private ComputerLlmLog $log,
        ?LlmTransport $transport = null,
        private string $sapi = PHP_SAPI,
    ) {
        $this->transport = $transport ?? new CurlLlmTransport();
    }

    public function settings(): ComputerLlmSettings
    {
        return $this->settings;
    }

    public function log(): ComputerLlmLog
    {
        return $this->log;
    }

    /** Use another transport (tests give a fake). */
    public function useTransport(LlmTransport $transport): void
    {
        $this->transport = $transport;
    }

    /** Pretend to run in another SAPI (tests of the rule that a page load never calls the model). */
    public function useSapi(string $sapi): void
    {
        $this->sapi = $sapi;
    }

    /** @throws \LogicException when not run from the command line: the worker is never started by a page */
    public function requireCli(): void
    {
        if ($this->sapi !== 'cli') {
            throw new \LogicException('The language model is called from the command-line worker only.');
        }
    }

    // ------------------------------------------------------------------ who the model plays

    /** The model for a player: its own, else the default (empty when there is none). @param array<string,mixed> $row */
    public function model(array $row): string
    {
        $own = trim((string)($row['model'] ?? ''));
        return $own !== '' ? $own : $this->settings->get()['model'];
    }

    /**
     * Why the model may not play this player now: `off` (its switch or the master switch is off), `no_key`, `no_model`,
     * `player_budget`, `global_budget` or `retry` (failing, waiting to be tried again); null when it may.
     * @param array<string,mixed> $row the player's computer_players row
     */
    public function blocked(array $row): ?string
    {
        $s = $this->settings->get();
        if (!$s['enabled'] || (int)($row['llm'] ?? 0) !== 1) {
            return 'off';
        }
        if ($this->settings->key() === null) {
            return 'no_key';
        }
        if ($this->model($row) === '') {
            return 'no_model';
        }
        if ((int)($row['llm_failures'] ?? 0) >= self::MAX_FAILURES && (int)($row['llm_retry_at'] ?? 0) > $this->clock->now()) {
            return 'retry';
        }
        return $this->budgetLeft((int)$row['user_id']);
    }

    /** `player_budget` or `global_budget` when that day's cap is spent, else null. */
    public function budgetLeft(int $userId): ?string
    {
        $s = $this->settings->get();
        if ($this->log->playerToday($userId) >= ComputerLlmSettings::micro($s['player_day'])) {
            return 'player_budget';
        }
        return $this->log->globalToday() >= ComputerLlmSettings::micro($s['global_day']) ? 'global_budget' : null;
    }

    /** Whether the worker plays this player: the model may, and the worker's heartbeat is fresh. @param array<string,mixed> $row */
    public function handledByWorker(array $row): bool
    {
        return $this->blocked($row) === null && $this->settings->workerHealthy();
    }

    /** Whether the worker answers this player's messages. @param array<string,mixed> $row */
    public function chatByWorker(array $row): bool
    {
        return $this->settings->get()['chat'] && $this->handledByWorker($row);
    }

    // ------------------------------------------------------------------ failures

    /** A call for the player failed: after MAX_FAILURES in a row it waits RETRY_AFTER before the model is tried again. */
    public function failed(int $userId): void
    {
        $this->db->execute(
            'UPDATE computer_players SET llm_retry_at = IF(llm_failures + 1 >= :max, :retry, llm_retry_at),
                    llm_failures = LEAST(255, llm_failures + 1) WHERE user_id = :id',
            ['max' => self::MAX_FAILURES, 'retry' => $this->clock->now() + self::RETRY_AFTER, 'id' => $userId]
        );
    }

    /** A call for the player worked. */
    public function succeeded(int $userId): void
    {
        $this->db->execute('UPDATE computer_players SET llm_failures = 0, llm_retry_at = NULL WHERE user_id = :id AND llm_failures > 0', ['id' => $userId]);
    }

    // ------------------------------------------------------------------ the call

    /**
     * One chat-completion call. It never throws for a failed call (the answer says why), but refuses outright outside the command line.
     * The answer limit is $maxTokens, else the admin's `max_tokens` (a reasoning model's thinking counts against it). To OpenRouter, and
     * only there, it also asks for low reasoning effort, so a reasoning model keeps most of the limit for its answer; other
     * endpoints get no such field (one that does not know it may refuse the call).
     * @param list<array<string,mixed>> $messages
     * @param ?list<array<string,mixed>> $tools
     * @throws \LogicException when not run from the command line
     */
    public function complete(string $model, array $messages, ?array $tools, ?int $maxTokens = null): LlmAnswer
    {
        $this->requireCli();
        $key = $this->settings->key();
        if ($key === null) {
            return LlmAnswer::failed('no key');
        }
        $s = $this->settings->get();
        $body = ['model' => $model, 'messages' => $messages, 'max_tokens' => $maxTokens ?? $s['max_tokens'], 'temperature' => 0.7];
        if (self::acceptsReasoning($s['base_url'])) {
            $body['reasoning'] = ['effort' => 'low'];
        }
        if ($tools !== null) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }
        $reply = $this->transport->post($s['base_url'] . '/chat/completions', json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $key], self::TIMEOUT);
        if ($reply->error !== null || $reply->status === 0) {
            return LlmAnswer::failed(self::say(($reply->error ?? 'no answer'), $key));
        }
        $data = json_decode($reply->body, true);
        if ($reply->status !== 200) {
            $why = is_array($data) && is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null) ? ': ' . $data['error']['message'] : '';
            return LlmAnswer::failed(self::say('HTTP ' . $reply->status . $why, $key));
        }
        $message = is_array($data) && is_array($data['choices'][0]['message'] ?? null) ? $data['choices'][0]['message'] : null;
        if ($message === null) {
            return LlmAnswer::failed('the answer could not be read');
        }
        $finish = [];
        foreach (['finish_reason', 'native_finish_reason'] as $field) {
            if (is_string($data['choices'][0][$field] ?? null)) {
                $finish[] = strtolower($data['choices'][0][$field]);
            }
        }
        $content = is_string($message['content'] ?? null) ? $message['content'] : '';
        $calls = is_array($message['tool_calls'] ?? null) ? array_values($message['tool_calls']) : [];
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $in = is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : (int)ceil(strlen((string)json_encode($messages)) / 3);
        $out = is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : (int)ceil((strlen($content) + strlen((string)json_encode($calls))) / 3);
        // the provider's own figure when it gives one, else tokens times the admin's conservative price
        $cost = isset($usage['cost']) && (is_int($usage['cost']) || is_float($usage['cost'])) && $usage['cost'] >= 0
            ? ComputerLlmSettings::micro((float)$usage['cost'])
            : (int)ceil($in * $s['price_in'] + $out * $s['price_out']);
        return new LlmAnswer(true, $content, $calls, max(0, $in), max(0, $out), $cost, null, array_intersect($finish, self::CUT_OFF) !== []);
    }

    /** Whether the endpoint takes OpenRouter's `reasoning` field: only OpenRouter itself (its host or a subdomain of it). */
    public static function acceptsReasoning(string $baseUrl): bool
    {
        $host = strtolower((string)parse_url($baseUrl, PHP_URL_HOST));
        return $host === 'openrouter.ai' || str_ends_with($host, '.openrouter.ai');
    }

    /** An error text fit to store and show: cleaned, without the key, short. */
    private static function say(string $text, string $key): string
    {
        return mb_substr(LlmText::redact(LlmText::clean($text, 300), $key), 0, 200);
    }

    // ------------------------------------------------------------------ what the pages need

    /** The name of a player's account. */
    public function username(int $userId): string
    {
        return (string)$this->db->fetchValue('SELECT username FROM users WHERE user_id = :id', ['id' => $userId]);
    }

    /** Ask the worker to play this player at its next run (the admin's Wake now). */
    public function queue(int $userId): void
    {
        $this->db->execute('UPDATE computer_players SET llm_wake_at = :t WHERE user_id = :id', ['t' => $this->clock->now(), 'id' => $userId]);
    }
}

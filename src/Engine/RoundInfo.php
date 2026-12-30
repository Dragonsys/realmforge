<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\Lang;
use RealmForge\Core\RoundService;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\InvalidRoundModifiers;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Events\EventsService;
use RealmForge\Version;

/**
 * The rows of the Round settings page (docs/ENGINE_PLAN.md 0.4.0 part 3, `/round` and `GET /api/v1/round`): what the
 * round is, how fast it plays, what is limited, what is switched on, who may join, how it ends and what happens to an
 * empire that falls. The core renders what FamilyGame::roundInfo() returns; this class builds it for the empire family.
 *
 * One section per feature, each a method that returns its rows, or no rows when the ruleset does not use the feature,
 * and a section with no rows is left out. The words are the lang keys `round.section.<key>` (the title),
 * `round.row.<key>` (a row's label), `round.fmt.<key>` and the like (its value), and an optional note under the title
 * in `round.note.<key>`; a ruleset words any of them in its own lang file.
 *
 * The `season` section (first) names the season the round was started with and, for a tournament, its sign-up window
 * and rules. The `modifiers` section (after `pace`) lists the round modifiers the round was started with, by name and
 * description; the other sections already show the modified numbers, since the game runs on the modified ruleset. The
 * round's goal is two rows of the `end` section. Each reads what the round chose from RoundService::settings(), the
 * decoded `rounds.settings` (`modifiers`, `goal`, `season`).
 *
 * The `events` section (after `features`) is the round-wide random events: the game year, the events drawn each year and
 * the ones that have struck so far (EventsService::past()), newest first; it is left out when the ruleset has none.
 *
 * The same class words the round modifiers, goals and seasons for the admin (offered(), chosen(), goalsOffered(),
 * goalChosen(), seasonsOffered(), seasonChosen()).
 */
final class RoundInfo
{
    /** The sections of the page in order (each a key of `round.<key>` in Sections::KEYS). */
    public const SECTION_KEYS = ['season', 'round', 'pace', 'modifiers', 'limits', 'features', 'events', 'join', 'end',
        'defeat'];

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private Clock $clock,
        private Lang $lang,
        private RoundService $rounds,
        private RoundEnd $roundEnd,
        private Roster $roster,
    ) {}

    /** The round-wide events, when the ruleset has them (set once the game has built them). */
    private ?EventsService $events = null;

    public function useEvents(?EventsService $events): void
    {
        $this->events = $events;
    }

    /**
     * The sections for a round, in the order the page shows them; none for a round that does not exist.
     * @return list<array{key:string, title:string, note:?string, rows:list<array{key:string, label:string, value:string, data:mixed}>}>
     */
    public function sections(int $roundId): array
    {
        $round = $this->rounds->details($roundId);
        if ($round === null) {
            return [];
        }
        // the order of the page
        $builders = [
            'season' => fn(): array => $this->season($round),
            'round' => fn(): array => $this->round($round),
            'pace' => fn(): array => $this->pace(),
            'modifiers' => fn(): array => $this->modifiers((int)$round['round_id']),
            'limits' => fn(): array => $this->limits(),
            'features' => fn(): array => $this->features(),
            'events' => fn(): array => $this->eventRows((int)$round['round_id']),
            'join' => fn(): array => $this->join($round),
            'end' => fn(): array => $this->end((int)$round['round_id']),
            'defeat' => fn(): array => $this->defeat((int)$round['round_id']),
        ];
        $out = [];
        foreach (self::SECTION_KEYS as $key) {
            $rows = $builders[$key]();
            if ($rows !== []) {
                $out[] = ['key' => $key, 'title' => $this->lang->t("round.section.$key"),
                    'note' => $this->lang->has("round.note.$key") ? $this->lang->t("round.note.$key") : null, 'rows' => $rows];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ the round

    /**
     * The round itself: its name, whether it is running, when it started and ends (or ended, why and who won), the
     * ruleset and the engine. Always shown.
     * @param array<string,mixed> $round RoundService::details()
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function round(array $round): array
    {
        $now = $this->clock->now();
        $over = $round['status'] !== 'active' || $round['end_reason'] !== null || $round['ends_at'] <= $now;
        $rows = [$this->row('name', (string)$round['name'], $round['name'])];
        $state = $over ? 'over' : ($round['starts_at'] > $now ? 'pending' : 'running');
        $rows[] = $this->row('status', $this->say("round.fmt.status_$state"), $state);
        $starts = $this->row('starts', $this->when($round['starts_at']), $round['starts_at']);
        if ($state === 'pending') {
            $starts['label'] = $this->lang->t('round.row.starts_pending');
        }
        $rows[] = $starts;
        if ($over) {
            $ended = $round['ended_at'] ?? $round['ends_at'];
            $rows[] = $this->row('ended', $this->when($ended), $ended);
            if ($round['end_reason'] !== null) {
                $rows[] = $this->row('reason', ucfirst($this->lang->name($round['end_reason'], 'reason')), $round['end_reason']);
            }
            $winner = $round['winner_id'] === null ? null : $this->winnerName((int)$round['round_id'], $round['winner_id']);
            if ($winner !== null) {
                $rows[] = $this->row('winner', $winner, $winner);
            }
        } else {
            $rows[] = $this->row('ends', $this->say('round.fmt.ends', ['when' => $this->when($round['ends_at']),
                'left' => $this->lang->duration($round['ends_at'] - $now)]), $round['ends_at']);
        }
        $version = self::rulesetVersion($this->ruleset->key());
        $rows[] = $this->row('ruleset', $this->ruleset->name() . ($version === null ? '' : ' ' . $version),
            ['key' => $this->ruleset->key(), 'name' => $this->ruleset->name(), 'version' => $version]);
        $rows[] = $this->row('engine', 'RealmForge ' . Version::VERSION, Version::VERSION);
        return $rows;
    }

    /** The declared winner's name: the empire while it exists, otherwise the round's final standings. */
    private function winnerName(int $roundId, int $empireId): ?string
    {
        $name = $this->db->fetchValue('SELECT name FROM empires WHERE empire_id = :e AND round_id = :r', ['e' => $empireId, 'r' => $roundId]);
        return $name !== null ? (string)$name : ($this->rounds->results($roundId, 1)[0]['name'] ?? null);
    }

    /** The ruleset package's version, or null for a ruleset that has no package here (the test rulesets). */
    private static function rulesetVersion(string $key): ?string
    {
        try {
            $v = Rulesets::load($key)['version'] ?? null;
        } catch (\RuntimeException) {
            return null;
        }
        return is_string($v) ? $v : null;
    }

    // ------------------------------------------------------------------ pace

    /**
     * How fast the round plays, by the ruleset's turn model: turns (or action turns, or planned actions) a day, how
     * many are stored, how many an empire starts with, how long protection lasts and what it blocks, the daily
     * clock (`pace.clock`), the length of a game day in a calendar game and the nightly hour. Always shown.
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function pace(): array
    {
        $pace = $this->ruleset->pace();
        $int = static fn(string $k): int => (int)($pace[$k] ?? 0);
        $rows = [];
        $protection = 0;
        switch ($this->ruleset->turnModel()) {
            case TurnModel::DailyTurns:
                $clock = DayClock::of($this->ruleset);
                if ($clock === null) {
                    $rows[] = $this->row('turns_per_day', $this->say('round.fmt.a_day', ['n' => $int('turns_per_day')]), $int('turns_per_day'));
                    $rows[] = $this->row('max_turns', $this->say('round.fmt.n', ['n' => $int('max_turns')]), $int('max_turns'));
                } else {
                    $rows[] = $this->row('clock', $this->say($clock->bank ? 'round.fmt.clock_bank' : 'round.fmt.clock_lost', [
                        'n' => $clock->perDay, 'max' => $clock->maxTurns, 'hour' => sprintf('%02d:00', $clock->refillHour)]),
                        ['refill_hour' => $clock->refillHour, 'per_day' => $clock->perDay, 'bank' => $clock->bank,
                            'max_turns' => $clock->bank ? $clock->maxTurns : null]);
                    if (!$clock->tick) {
                        $rows[] = $this->row('clock_tick', $this->say('round.fmt.clock_no_tick'), false);
                    }
                    if ($clock->unit === 'minutes') {
                        $rows[] = $this->row('clock_unit', $this->say('round.fmt.clock_minutes'), $clock->unit);
                    }
                }
                $rows[] = $this->row('start_turns', $this->say('round.fmt.n', ['n' => $int('start_turns')]), $int('start_turns'));
                $protection = $int('protection_turns');
                if ($protection > 0) {
                    $rows[] = $this->row('protection', $this->say('round.fmt.protection_turns', ['n' => $protection]), $protection);
                }
                break;
            case TurnModel::ContinuousWithActions:
                $rows[] = $this->row('tick', $this->say('round.fmt.every', ['span' => $this->lang->duration($int('tick_minutes') * 60)]), $int('tick_minutes'));
                if ($int('turn_minutes') !== $int('tick_minutes')) {
                    $rows[] = $this->row('turn_length', $this->lang->span($int('turn_minutes') * 60), $int('turn_minutes'));
                }
                $rows[] = $this->row('action_turns_per_day', $this->say('round.fmt.a_day', ['n' => $int('action_turns_per_day')]), $int('action_turns_per_day'));
                $rows[] = $this->row('max_action_turns', $this->say('round.fmt.n', ['n' => $int('max_action_turns')]), $int('max_action_turns'));
                $rows[] = $this->row('start_action_turns', $this->say('round.fmt.n', ['n' => $int('start_action_turns')]), $int('start_action_turns'));
                $protection = $int('protection_hours');
                if ($protection > 0) {
                    $rows[] = $this->row('protection', $this->lang->span($protection * 3600), $protection);
                }
                break;
            case TurnModel::WorldCalendar:
                $rows[] = $this->row('day_length', $this->lang->span($int('day_minutes') * 60), $int('day_minutes'));
                $rows[] = $this->row('actions_per_day', $this->say('round.fmt.a_day', ['n' => $int('actions_per_day')]), $int('actions_per_day'));
                if ($int('queue_days') > 0) {
                    $rows[] = $this->row('queue_days', $this->say('round.fmt.days', ['n' => $int('queue_days')]), $int('queue_days'));
                }
                $protection = $int('protection_days');
                if ($protection > 0) {
                    $rows[] = $this->row('protection', $this->say('round.fmt.days', ['n' => $protection]), $protection);
                }
                break;
        }
        $blocks = $this->ruleset->protection()['blocks'];
        if ($protection > 0 && $blocks !== []) {
            $rows[] = $this->row('protection_blocks', implode(', ', array_map(fn(string $b): string => $this->lang->t("round.block.$b"), $blocks)), $blocks);
        }
        $nightly = $this->ruleset->nightlyHour();
        if ($nightly !== null) {
            $rows[] = $this->row('nightly', $this->say('round.fmt.nightly', ['hour' => sprintf('%02d:00', $nightly)]), $nightly);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ modifiers

    /**
     * The round modifiers the round was started with, a row each: the key, the name as the label and the description as
     * the value. Shown only when it has any.
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function modifiers(int $roundId): array
    {
        return array_map(static fn(array $m): array => ['key' => $m['key'], 'label' => $m['name'], 'value' => $m['description'],
            'data' => $m['key']], $this->chosen($roundId));
    }

    /**
     * The round modifiers an admin may start a round with, worded: each one the ruleset, its own class included, accepts
     * alone (chooseRoundModifiers()).
     * @return list<array{key:string, name:string, description:string}>
     */
    public function offered(): array
    {
        $out = [];
        foreach ($this->ruleset->roundModifiers() as $key => $def) {
            try {
                $this->ruleset->chooseRoundModifiers([(string)$key]);
            } catch (InvalidRoundModifiers) {
                continue;
            }
            $out[] = $this->worded((string)$key, $def);
        }
        return $out;
    }

    /**
     * The round modifiers a round was started with, worded (a key the ruleset no longer has keeps its name alone).
     * @return list<array{key:string, name:string, description:string}>
     */
    public function chosen(int $roundId): array
    {
        $known = $this->ruleset->roundModifiers();
        return array_map(fn(string $key): array => $this->worded($key, $known[$key] ?? null), $this->rounds->modifiers($roundId));
    }

    /**
     * A modifier's name and description: the ruleset's own words, or the engine's lang `round_modifier.<key>` and
     * `round_modifier_desc.<key>` (for the pace modifiers, `round_modifier_desc.<key>.<turn model>` first), which a
     * ruleset words in its own lang file.
     * @param ?array{name:?string, description:?string} $def
     * @return array{key:string, name:string, description:string}
     */
    private function worded(string $key, ?array $def): array
    {
        $model = $this->ruleset->turnModel()->value;
        $desc = match (true) {
            is_string($def['description'] ?? null) => $def['description'],
            $this->lang->has("round_modifier_desc.$key.$model") => $this->lang->t("round_modifier_desc.$key.$model"),
            $this->lang->has("round_modifier_desc.$key") => $this->lang->t("round_modifier_desc.$key"),
            default => '',
        };
        return ['key' => $key, 'name' => is_string($def['name'] ?? null) ? $def['name'] : $this->lang->name($key, 'round_modifier'),
            'description' => $desc];
    }

    // ------------------------------------------------------------------ limits

    /**
     * What is limited: attacks sent and received a day, the attack types, the score a target needs, ops a day and
     * which ops there are, the size of an alliance and the wars an empire may have. Each row only where the ruleset
     * sets it; no rows without any.
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function limits(): array
    {
        $rows = [];
        $types = array_keys($this->ruleset->attackTypes());
        if ($types !== []) {
            $combat = $this->ruleset->combat();
            if ($combat['max_attacks'] !== null) {
                $rows[] = $this->row('attacks_sent', $this->say('round.fmt.a_day', ['n' => $combat['max_attacks']]), $combat['max_attacks']);
            }
            if ($combat['max_hits'] !== null) {
                $rows[] = $this->row('attacks_received', $this->say('round.fmt.a_day', ['n' => $combat['max_hits']]), $combat['max_hits']);
            }
            $rows[] = $this->row('attack_types', $this->names($types, 'attack_type'), $types);
            if ($combat['min_score_ratio'] > 0) {
                $rows[] = $this->row('score_ratio', $this->say('round.fmt.score_ratio', ['pct' => round($combat['min_score_ratio'] * 100, 1)]), $combat['min_score_ratio']);
            }
        }
        $ops = array_keys($this->ruleset->ops());
        if ($ops !== []) {
            $rows[] = $this->row('op_types', $this->names($ops, 'op'), $ops);
            $limit = $this->ruleset->opLimits();
            if ($limit !== null) {
                $text = $this->say('round.fmt.a_day', ['n' => $limit['per_day']]);
                if ($limit['exempt'] !== []) {
                    $text .= ' ' . $this->say('round.fmt.exempt', ['names' => $this->names($limit['exempt'], 'op')]);
                }
                $rows[] = $this->row('ops_per_day', $text, ['per_day' => $limit['per_day'], 'exempt' => $limit['exempt']]);
            }
        }
        $diplomacy = $this->ruleset->diplomacy();
        if ($diplomacy['alliances'] && $diplomacy['alliance_size'] !== null) {
            $rows[] = $this->row('alliance_size', $this->say('round.fmt.empires', ['n' => $diplomacy['alliance_size']]), $diplomacy['alliance_size']);
        }
        if ($diplomacy['max_wars'] !== null) {
            $rows[] = $this->row('max_wars', $this->say('round.fmt.at_once', ['n' => $diplomacy['max_wars']]), $diplomacy['max_wars']);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ features

    /**
     * What is switched on and off, a row for each part of the game a ruleset may leave out: its value is on or off
     * (so a round's modifiers that switch parts off show here too). Always shown. Aid is on when the switch is on and
     * a treaty allows it; messages are on while players may write to each other (the game's own notices always come).
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function features(): array
    {
        $r = $this->ruleset;
        $switches = [
            'attacks' => $r->attackTypes() !== [],
            'ops' => $r->ops() !== [],
            'raiders' => $r->raiders() !== null,
            'orders' => $r->orders() !== [],
            'market' => $r->worldMarket() !== [],
            'trade' => $r->trade() !== null,
            'land_market' => $r->landMarket() !== null,
            'treaties' => $r->treaties() !== [],
            'alliances' => $r->diplomacy()['alliances'],
            'aid' => $r->diplomacy()['aid'] && array_filter($r->treaties(), static fn(array $t): bool => !empty($t['aid'])) !== [],
            'messages' => $r->messages()['players'],
            'bank' => $r->feature('bank') !== null,
            'daily_titles' => $r->feature('daily_titles') !== null,
            'offers' => $r->feature('offers') !== null,
            'events' => $r->feature('events') !== null,
            'debt' => $r->debtRules() !== null,
            'shared_tax' => $r->sharedTax() !== null,
        ];
        $rows = [];
        foreach ($switches as $key => $on) {
            $rows[] = ['key' => $key, 'label' => $this->lang->t("round.feature.$key"),
                'value' => $this->lang->t($on ? 'round.on' : 'round.off'), 'data' => $on];
        }
        return $rows;
    }

    // ------------------------------------------------------------------ events

    /**
     * The round-wide events: the length of a game year and how many events it draws, then the events that have struck
     * this round, newest first (the name and the round day they were due; how many empires they hit is in the data).
     * Shown only when the ruleset has events. The ones still to come are not shown.
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function eventRows(int $roundId): array
    {
        $events = $this->events;
        if ($events === null) {
            return [];
        }
        $game = $this->ruleset->turnModel() === TurnModel::WorldCalendar;
        $rows = [
            $this->row('year_days', $this->say($game ? 'round.fmt.year_game_days' : 'round.fmt.year_days', ['n' => $events->yearDays()]), $events->yearDays()),
            $this->row('per_year', $this->say('round.fmt.per_year', ['n' => $events->perYear()]), $events->perYear()),
        ];
        $past = $events->past($roundId);
        if ($past === []) {
            $rows[] = $this->row('struck_none', $this->say('round.fmt.struck_none'), []);
        }
        foreach ($past as $p) {
            $rows[] = ['key' => 'struck', 'label' => $this->lang->name($p['event'], 'event'),
                'value' => $this->say('round.fmt.struck', ['day' => $p['day']]), 'data' => $p];
        }
        return $rows;
    }

    // ------------------------------------------------------------------ joining

    /**
     * Who may join: whether joining is open now, the end of joining when few remain or the end is near, and how a late
     * empire starts (nobody starts late in a tournament, which takes empires only until it begins). Shown only when the
     * ruleset has a `round.join` rule or the round is a tournament.
     * @param array<string,mixed> $round RoundService::details()
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function join(array $round): array
    {
        $join = $this->ruleset->roundRules()['join'];
        $late = $join['late'];
        $tournament = $this->roundEnd->tournament((int)$round['round_id']);
        $lateOn = $late['after_day'] > 0 && $late['scale'] !== [] && !$tournament;
        if ($join['close_below'] === null && $join['close_days_left'] === null && !$lateOn && !$tournament) {
            return [];
        }
        $rows = [];
        $closed = $this->roundEnd->joinClosed((int)$round['round_id']);
        if ($round['status'] !== 'active' || $this->rounds->closed((int)$round['round_id'])) {
            $rows[] = $this->row('joining', $this->say('round.fmt.joining_over'), false);
        } elseif ($closed !== null) {
            $rows[] = $this->row('joining', $this->say('round.fmt.joining_closed', ['why' => $this->lang->t('why.' . $closed['why'], ['n' => $closed['n']])]), false);
        } else {
            $rows[] = $this->row('joining', $this->say('round.fmt.joining_open'), true);
        }
        if ($join['close_below'] !== null) {
            $rows[] = $this->row('close_below', $this->say('round.fmt.close_below', ['n' => $join['close_below']]), $join['close_below']);
        }
        if ($join['close_days_left'] !== null) {
            $rows[] = $this->row('close_days_left', $this->say('round.fmt.close_days_left', ['n' => $join['close_days_left']]), $join['close_days_left']);
        }
        if ($lateOn) {
            $items = [];
            foreach ($late['scale'] as $key => $factor) {
                $items[] = $this->say('round.fmt.late_item', ['name' => $this->lang->name($key), 'factor' => $factor]);
            }
            $rows[] = $this->row('late', $this->say('round.fmt.late', ['day' => $late['after_day'], 'items' => implode(', ', $items),
                'floor' => round($late['floor'] * 100, 1)]), $late);
            $rows[] = $this->row('round_day', $this->say('round.fmt.round_day', ['n' => $this->roster->day((int)$round['round_id'])]),
                $this->roster->day((int)$round['round_id']));
        }
        return $rows;
    }

    // ------------------------------------------------------------------ the end

    /**
     * How the round ends besides running out of time: a set end day, the number of empires left that ends it, the last
     * days in which the ruleset is asked whether it ends, and the goal the round is played for. Shown only when the
     * ruleset sets one or the round has a goal.
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function end(int $roundId): array
    {
        $rules = $this->ruleset->roundRules();
        $rows = [];
        if ($rules['ends_on_day'] !== null) {
            $rows[] = $this->row('ends_on_day', $this->say('round.fmt.ends_on_day', ['day' => $rules['ends_on_day'], 'min' => $rules['min_days']]),
                ['day' => $rules['ends_on_day'], 'min_days' => $rules['min_days']]);
        }
        if ($rules['end']['remaining'] !== null) {
            $rows[] = $this->row('remaining', $this->say('round.fmt.remaining', ['n' => $rules['end']['remaining'], 'min' => $rules['end']['min_started']]),
                ['remaining' => $rules['end']['remaining'], 'min_started' => $rules['end']['min_started']]);
        }
        if ($rules['end']['days_left'] !== null) {
            $rows[] = $this->row('days_left', $this->say('round.fmt.days_left', ['n' => $rules['end']['days_left']]), $rules['end']['days_left']);
        }
        $goal = $this->goalChosen($roundId);
        if ($goal !== null) {
            $data = ['key' => $goal['key'], 'kind' => $goal['kind'], 'measure' => $goal['measure'], 'target' => $goal['target']];
            $rows[] = $this->row('goal', $goal['description'] === '' ? $goal['name'] : $goal['name'] . ': ' . $goal['description'], $data);
            $measure = $this->measureName($goal['measure']);
            $rows[] = $goal['kind'] === 'first_to'
                ? $this->row('goal_rule', $this->say('round.fmt.goal_first', ['target' => (int)$goal['target'], 'measure' => mb_strtolower($measure)]), $data)
                : $this->row('goal_rule', $this->say('round.fmt.goal_best', ['measure' => mb_strtolower($measure)]), $data);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ the season

    /**
     * The season the round was started with: its name and, for a tournament, the sign-up window and the rules. Shown only
     * for a round that has a season.
     * @param array<string,mixed> $round RoundService::details()
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function season(array $round): array
    {
        $season = $this->seasonChosen((int)$round['round_id']);
        if ($season === null) {
            return [];
        }
        $rows = [$this->row('season', $season['description'] === '' ? $season['name'] : $season['name'] . ': ' . $season['description'],
            ['key' => $season['key'], 'name' => $season['name'], 'tournament' => $season['tournament'], 'signup_hours' => $season['signup_hours']])];
        if ($season['tournament']) {
            $now = $this->clock->now();
            $open = $round['status'] === 'active' && $round['end_reason'] === null && $round['starts_at'] > $now;
            $rows[] = $this->row('signup', $open
                ? $this->say('round.fmt.signup_open', ['when' => $this->when($round['starts_at']), 'left' => $this->lang->duration($round['starts_at'] - $now)])
                : $this->say('round.fmt.signup_over', ['when' => $this->when($round['starts_at'])]), ['open' => $open, 'starts_at' => $round['starts_at']]);
            $rows[] = $this->row('tournament', $this->say('round.fmt.tournament'), true);
        }
        return $rows;
    }

    /**
     * The words of a goal measure: score, net worth, land and population, a ranking column's own label, or the item an
     * honour counts (`resource.gold`: Gold).
     */
    private function measureName(string $measure): string
    {
        [, $item] = array_pad(explode('.', $measure, 2), 2, null);
        return match (true) {
            $item !== null => $this->lang->name($item),
            $this->lang->has("measure.$measure") => $this->lang->t("measure.$measure"),
            $this->lang->has("ranking.$measure") => $this->lang->t("ranking.$measure"),
            default => $this->kindName($measure),
        };
    }

    /**
     * The word of a measure such as `land` (score, population...), capitalised: the ruleset's own line for it, and for the
     * land, the ruleset's word for it (`term.land`).
     */
    private function kindName(string $kind): string
    {
        $own = $this->lang->has("measure.$kind") || $this->lang->has("name.$kind");
        return $kind === 'land' && !$own ? $this->lang->term('land', true) : $this->lang->name($kind, 'measure');
    }

    /**
     * The round goals an admin may start a round with, worded: the ruleset's own and the engine's that fit it. The
     * `target` is the default of a first-to goal (null for none).
     * @return list<array{key:string, name:string, description:string, kind:string, measure:string, target:?int}>
     */
    public function goalsOffered(): array
    {
        $out = [];
        foreach ($this->ruleset->roundGoals() as $key => $def) {
            $out[] = $this->goalWorded((string)$key, $def) + ['target' => $def['target']];
        }
        return $out;
    }

    /**
     * The goal a round was started with, worded, or null for none (a key the ruleset no longer has keeps its name alone).
     * @return array{key:string, name:string, description:string, kind:string, measure:string, target:?int}|null
     */
    public function goalChosen(int $roundId): ?array
    {
        $goal = $this->rounds->goal($roundId);
        if ($goal === null) {
            return null;
        }
        return array_replace($this->goalWorded($goal['key'], $this->ruleset->roundGoals()[$goal['key']] ?? null),
            ['kind' => $goal['kind'], 'measure' => $goal['measure'], 'target' => $goal['target']]);
    }

    /**
     * @param ?array{name:?string, description:?string, measure?:string, kind?:string} $def
     * @return array{key:string, name:string, description:string, kind:string, measure:string}
     */
    private function goalWorded(string $key, ?array $def): array
    {
        return ['key' => $key, 'name' => is_string($def['name'] ?? null) ? $def['name'] : $this->lang->name($key, 'round_goal'),
            'description' => match (true) {
                is_string($def['description'] ?? null) => $def['description'],
                $this->lang->has("round_goal_desc.$key") => $this->lang->t("round_goal_desc.$key"),
                default => '',
            }, 'kind' => (string)($def['kind'] ?? ''), 'measure' => (string)($def['measure'] ?? '')];
    }

    /**
     * The seasons an admin may start a round with: each one the ruleset, its own class included, accepts as a whole
     * (chooseSeason()), with its length, its modifiers' and goal's names and whether it is a tournament.
     * @return list<array{key:string, name:string, description:string, days:?int, modifiers:list<string>, goal:?string,
     *     tournament:bool, signup_hours:int}>
     */
    public function seasonsOffered(): array
    {
        $out = [];
        foreach ($this->ruleset->seasons() as $key => $def) {
            try {
                $plan = $this->ruleset->chooseSeason((string)$key);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $known = $this->ruleset->roundModifiers();
            $goal = $plan['goal'] === null ? null : $this->goalWorded($plan['goal']['key'], $this->ruleset->roundGoals()[$plan['goal']['key']] ?? null)['name']
                . ($plan['goal']['target'] === null ? '' : ' (' . $this->lang->number($plan['goal']['target']) . ')');
            $out[] = ['key' => (string)$key, 'name' => $plan['name'], 'description' => $plan['description'] ?? '', 'days' => $plan['days'],
                'modifiers' => array_map(fn(string $m): string => $this->worded($m, $known[$m] ?? null)['name'], $plan['modifiers']),
                'goal' => $goal, 'tournament' => $plan['tournament'], 'signup_hours' => $plan['signup_hours']];
        }
        return $out;
    }

    /**
     * The season a round was started with, worded from what the round stored (the name as it was then, the description
     * from the ruleset while it still has the season), or null for none.
     * @return array{key:string, name:string, description:string, tournament:bool, signup_hours:int}|null
     */
    public function seasonChosen(int $roundId): ?array
    {
        $season = $this->rounds->season($roundId);
        if ($season === null) {
            return null;
        }
        return ['key' => $season['key'], 'name' => $season['name'], 'description' => $this->ruleset->seasons()[$season['key']]['description'] ?? '',
            'tournament' => $season['tournament'], 'signup_hours' => $season['signup_hours']];
    }

    // ------------------------------------------------------------------ defeat

    /**
     * What brings an empire down and whether it may start again or be given up. Shown only when the ruleset has a
     * way to fall.
     * @return list<array{key:string, label:string, value:string, data:mixed}>
     */
    private function defeat(int $roundId): array
    {
        $d = $this->ruleset->defeat();
        $d['restart']['allowed'] = $d['restart']['allowed'] && $this->roundEnd->restartAllowed($roundId);
        if ($d['when'] === [] && $d['abdicate'] === null && $d['idle_days'] === null) {
            return [];
        }
        $rows = [];
        if ($d['when'] !== []) {
            $parts = [];
            // the state is named only when the conditions lead to different states
            $named = count(array_unique(array_column($d['when'], 'state'))) > 1;
            foreach ($d['when'] as $c) {
                [$kind, $item] = array_pad(explode('.', $c['measure'], 2), 2, '');
                $measure = $item === '' ? $this->kindName($kind) : $this->lang->name($item);
                $text = (int)$c['at_most'] === 0
                    ? $this->say('round.fmt.falls_out', ['measure' => mb_strtolower($measure)])
                    : $this->say('round.fmt.falls', ['measure' => $measure, 'n' => $c['at_most']]);
                $parts[] = $named
                    ? $this->say('round.fmt.falls_state', ['text' => $text, 'state' => $this->lang->name($c['state'], 'status')])
                    : $text . '.';
            }
            $rows[] = $this->row('falls', implode(' ', $parts), $d['when']);
        }
        $restart = $d['restart'];
        $rows[] = $this->row('restart', $restart['allowed']
            ? $this->say($restart['cooldown_hours'] > 0 ? 'round.fmt.restart_wait' : 'round.fmt.restart', [
                'times' => $this->say((int)$restart['max'] === 1 ? 'round.fmt.once' : 'round.fmt.times', ['n' => $restart['max']]),
                'span' => $this->lang->duration($restart['cooldown_hours'] * 3600)])
            : $this->say('round.fmt.restart_never'), $restart);
        if ($d['abdicate'] !== null) {
            $rows[] = $this->row('abdicate', $this->say('round.fmt.abdicate', ['state' => $this->lang->name($d['abdicate'], 'status')]), $d['abdicate']);
        }
        if ($d['idle_days'] !== null) {
            $rows[] = $this->row('idle', $this->say($d['idle_action'] === 'delete' ? 'round.fmt.idle_delete' : 'round.fmt.idle_out',
                ['n' => $d['idle_days']]), ['days' => $d['idle_days'], 'action' => $d['idle_action']]);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{key:string, label:string, value:string, data:mixed} */
    private function row(string $key, string $value, mixed $data = null): array
    {
        return ['key' => $key, 'label' => $this->lang->t("round.row.$key"), 'value' => $value, 'data' => $data];
    }

    /**
     * A wording with its parameters: numbers are formatted by Lang, text is put in as it is (Lang would take it for an
     * item key and capitalise it).
     * @param array<string,mixed> $params
     */
    private function say(string $key, array $params = []): string
    {
        $numbers = array_filter($params, static fn(mixed $v): bool => is_int($v) || is_float($v));
        $text = array_diff_key($params, $numbers);
        return strtr($this->lang->t($key, $numbers), array_combine(array_map(static fn(string $k): string => '{' . $k . '}', array_keys($text)),
            array_map('strval', array_values($text))) ?: []);
    }

    /** @param list<string> $keys @param string $kind the lang kind of the items */
    private function names(array $keys, string $kind): string
    {
        return implode(', ', array_map(fn(string $k): string => $this->lang->name($k, $kind), $keys));
    }

    private function when(int $time): string
    {
        return gmdate('j M Y H:i', $time) . ' UTC';
    }
}

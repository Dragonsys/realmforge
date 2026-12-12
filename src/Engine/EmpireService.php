<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Founding an empire, and the actions on it that are not turns: building and the tax rate. Every change runs in one
 * transaction with the empire's row locked, and saves the new score.
 */
final class EmpireService
{
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 \'.-]{1,30}[A-Za-z0-9.]$/';
    public const MAX_COUNT = 1000000;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private NewsService $news,
        private Clock $clock,
        private ?Hooks $hooks = null,
    ) {}

    /**
     * Found the player's empire in the round.
     * @param array<string,string> $choices answers to the ruleset's newEmpireChoices() (race, ...)
     * @throws GameError bad_empire_name, bad_choice, has_empire, name_taken
     */
    public function create(int $roundId, int $userId, string $name, array $choices): Empire
    {
        $name = trim($name);
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_contains($name, '  ')) {
            throw new GameError('bad_empire_name');
        }
        try {
            $state = $this->ruleset->newEmpire($choices);
        } catch (\InvalidArgumentException) {
            throw new GameError('bad_choice');
        }
        $pace = $this->ruleset->pace();
        $model = $this->ruleset->turnModel();
        $turns = match ($model) {
            TurnModel::DailyTurns => (int)$pace['start_turns'],
            TurnModel::ContinuousWithActions => (int)$pace['start_action_turns'],
            TurnModel::WorldCalendar => 0,
        };
        return $this->db->transaction(function (Database $db) use ($roundId, $userId, $name, $state, $turns, $pace, $model): Empire {
            if ($db->fetchValue('SELECT 1 FROM empires WHERE round_id = :r AND user_id = :u FOR UPDATE', ['r' => $roundId, 'u' => $userId]) !== null) {
                throw new GameError('has_empire');
            }
            if ($db->fetchValue('SELECT 1 FROM empires WHERE round_id = :r AND name = :n', ['r' => $roundId, 'n' => $name]) !== null) {
                throw new GameError('name_taken');
            }
            $now = $this->clock->now();
            $start = (int)$db->fetchValue('SELECT starts_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
            // Where the new empire's clock starts: its first economy tick, or today as its first in-game day.
            $tickedAt = $model === TurnModel::ContinuousWithActions ? max($now, $start) : null;
            $worldDay = $model === TurnModel::WorldCalendar
                ? CalendarService::startingDay($start, $now, (int)$pace['day_minutes'] * 60) : null;
            $empire = $this->store->insert($roundId, $userId, $name, $state, $turns, $this->ruleset->score($state), $now,
                $tickedAt, $worldDay, $this->ruleset->networth($state), $this->ruleset->rankingColumns($state));
            $this->news->post($roundId, $empire->id, 'founded', ['empire' => $name], true, $name);
            $this->hooks?->fire('empire.founded', ['round_id' => $roundId, 'empire_id' => $empire->id, 'user_id' => $userId,
                'name' => $name]);
            return $empire;
        });
    }

    /** Work out the empire's score, net worth and ranking columns from its state, before it is saved. */
    private function rescore(Empire $e): void
    {
        $e->score = $this->ruleset->score($e->state);
        $e->networth = $this->ruleset->networth($e->state);
        $e->columns = $this->ruleset->rankingColumns($e->state);
    }

    /** Run $change on the locked empire and save it with its new score. */
    public function change(int $empireId, callable $change): Empire
    {
        return $this->db->transaction(function () use ($empireId, $change): Empire {
            $e = $this->store->load($empireId, true) ?? throw new GameError('no_empire');
            $change($e);
            $this->rescore($e);
            $this->store->save($e);
            return $e;
        });
    }

    /**
     * Change two empires in one transaction (an attack, an op): both rows are locked, lower id first so two changes
     * on the same pair never wait on each other, and both are saved with new scores.
     * @param callable(Empire $first, Empire $second): void $change gets them in the order asked for
     * @return array{0: Empire, 1: Empire}
     */
    public function changeBoth(int $firstId, int $secondId, callable $change): array
    {
        if ($firstId === $secondId) {
            throw new GameError('self_target');
        }
        $all = $this->changeAll([$firstId, $secondId], static fn(array $e) => $change($e[$firstId], $e[$secondId]));
        return [$all[$firstId], $all[$secondId]];
    }

    /**
     * Change several empires in one transaction (an attack with allies defending): every row is locked, lowest id
     * first, and every one is saved with a new score.
     * @param list<int> $ids
     * @param callable(array<int,Empire>): void $change gets them by id
     * @return array<int,Empire>
     */
    public function changeAll(array $ids, callable $change): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $this->db->transaction(function () use ($ids, $change): array {
            $locked = [];
            foreach ($ids as $id) {
                $locked[$id] = $this->store->load($id, true) ?? throw new GameError('no_empire');
            }
            $change($locked);
            foreach ($locked as $e) {
                $this->rescore($e);
                $this->store->save($e);
            }
            return $locked;
        });
    }

    /**
     * Build $count of a building, paying its cost times the build_cost modifier.
     * @throws GameError unknown, bad_count, cannot_build (reason), not_enough
     */
    public function build(int $empireId, string $building, int $count): Empire
    {
        $def = $this->ruleset->buildings()[$building] ?? throw new GameError('unknown', ['item' => $building]);
        self::checkCount($count);
        return $this->change($empireId, function (Empire $e) use ($def, $building, $count): void {
            $s = $e->state;
            for ($i = 0; $i < $count; $i++) {
                $reason = $this->ruleset->cannotBuild($s, $building);
                if ($reason !== null) {
                    throw new GameError('cannot_build', ['building' => $building, 'reason' => $reason]);
                }
                $s = $s->with(['buildings' => [$building => ($s->buildings[$building] ?? 0) + 1] + $s->buildings]);
            }
            $price = Costs::times($def['cost'], $count, $this->ruleset->modifier($e->state, 'build_cost'));
            $e->state = Costs::pay($s, $price);
            $this->news->post($e->roundId, $e->id, 'built', ['building' => $building, 'count' => $count], false, $e->name);
        });
    }

    /** @throws GameError no_tax, bad_tax_rate */
    public function setTaxRate(int $empireId, int $rate): Empire
    {
        $range = $this->ruleset->population()['tax_rate'] ?? throw new GameError('no_tax');
        if ($rate < $range['min'] || $rate > $range['max']) {
            throw new GameError('bad_tax_rate', ['min' => $range['min'], 'max' => $range['max']]);
        }
        return $this->change($empireId, function (Empire $e) use ($rate): void {
            $e->state = $e->state->with(['taxRate' => $rate]);
        });
    }

    /**
     * Change one of the empire's settings (empire_settings), like the tax rate: shares as target => percent (each
     * 0-100, adding up to at most 100), a rate within its bounds, or a choice's option (once, for good). Then the
     * ruleset's validateSetting() may refuse it.
     * @throws GameError unknown, bad_shares, bad_rate, bad_choice, already_chosen, or the ruleset's own
     */
    public function setSetting(int $empireId, string $key, mixed $value): Empire
    {
        $def = $this->ruleset->empireSettings()[$key] ?? throw new GameError('unknown', ['item' => $key]);
        $value = match ($def['kind']) {
            'shares' => self::shares($def, $value),
            'rate' => self::rate($def, $value),
            default => is_string($value) && isset($def['options'][$value])
                ? $value : throw new GameError('bad_choice', ['setting' => $key]),
        };
        return $this->change($empireId, function (Empire $e) use ($key, $def, $value): void {
            if ($def['kind'] === 'choice' && $this->ruleset->setting($e->state, $key) !== null) {
                throw new GameError('already_chosen', ['setting' => $key]);
            }
            $refused = $this->ruleset->validateSetting($key, $value, $e->state);
            if ($refused !== null) {
                throw new GameError($refused, ['setting' => $key]);
            }
            $e->state = $e->state->with(['settings' => [$key => $value] + $e->state->settings]);
        });
    }

    /**
     * @param array<string,mixed> $def @return array<string,int> target => percent, zeros left out
     * @throws GameError bad_shares
     */
    private static function shares(array $def, mixed $value): array
    {
        if ($value === null) {
            return []; // every share 0: all to the rest
        }
        if (!is_array($value)) {
            throw new GameError('bad_shares');
        }
        $out = [];
        foreach ($value as $target => $n) {
            if (!in_array($target, $def['targets'], true) || !is_numeric($n) || (int)$n != $n || $n < 0 || $n > 100) {
                throw new GameError('bad_shares');
            }
            if ((int)$n > 0) {
                $out[(string)$target] = (int)$n;
            }
        }
        if (array_sum($out) > 100) {
            throw new GameError('bad_shares');
        }
        return $out;
    }

    /** @param array<string,mixed> $def @throws GameError bad_rate */
    private static function rate(array $def, mixed $value): int
    {
        if (!is_numeric($value) || (int)$value != $value || $value < $def['min'] || $value > $def['max']) {
            throw new GameError('bad_rate', ['min' => $def['min'], 'max' => $def['max']]);
        }
        return (int)$value;
    }

    /**
     * Give unsettled acres their land types: land type => acres, out of the empire's unsettled land. A land type with
     * `settle` false (waste) can't be chosen.
     * @param array<string,mixed> $acres
     * @throws GameError bad_land_type, bad_count, not_enough_unsettled
     */
    public function settle(int $empireId, array $acres): Empire
    {
        $types = $this->ruleset->landTypes();
        $total = 0;
        foreach ($acres as $type => $n) {
            if (!isset($types[$type]) || !($types[$type]['settle'] ?? true)) {
                throw new GameError('bad_land_type', ['land_type' => (string)$type]);
            }
            if (!is_numeric($n) || (int)$n != $n || $n < 0) {
                throw new GameError('bad_count');
            }
            $total += (int)$n;
        }
        self::checkCount($total);
        return $this->change($empireId, function (Empire $e) use ($acres, $total): void {
            $s = $e->state;
            if ($total > $s->unsettled) {
                throw new GameError('not_enough_unsettled', ['have' => $s->unsettled]);
            }
            $land = $s->land;
            foreach ($acres as $type => $n) {
                $land[(string)$type] = ($land[(string)$type] ?? 0) + (int)$n;
            }
            $e->state = $s->with(['land' => $land, 'unsettled' => $s->unsettled - $total]);
        });
    }

    /** @throws GameError bad_count */
    public static function checkCount(int $count): void
    {
        if ($count < 1 || $count > self::MAX_COUNT) {
            throw new GameError('bad_count');
        }
    }
}

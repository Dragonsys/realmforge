<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;
use RealmForge\Shared\Contracts\Roster;

/**
 * Founding an empire, and the actions on it that are not turns: building, demolishing, hiring and the tax rate. Every
 * change runs in one transaction with the empire's row locked, fits the empire to its people and land (Limits), and
 * saves the new score. An empire that falls (Defeat) falls in the same transaction, right after its score is worked
 * out, and every change refuses an empire that is out of play (`empire_out`), except the calls Defeat makes.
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

    private ?Management $management = null;

    private ?Defeat $defeat = null;

    private ?RoundEnd $roundEnd = null;

    private ?Roster $roster = null;

    private ?GameMap $map = null;

    /**
     * Found the player's empire in the round. A round may close joining (`round.join.close_below` and `close_days_left`),
     * and an empire founded late starts as the ruleset's lateStart() says (`round.join.late`). In a tournament round
     * everyone starts equal (no late start) and an empire founded in the sign-up window has its clocks, protection and
     * creation time start with the round (`created_at` is then the round's start).
     * @param array<string,string> $choices answers to the ruleset's newEmpireChoices() (race, ...)
     * @throws GameError bad_empire_name, bad_choice, has_empire, join_closed, name_taken, map_full
     */
    public function create(int $roundId, int $userId, string $name, array $choices): Empire
    {
        $name = self::cleanName($name);
        try {
            $state = $this->ruleset->newEmpire($choices);
        } catch (\InvalidArgumentException) {
            throw new GameError('bad_choice');
        }
        $turns = $this->startTurns();
        return $this->db->transaction(function (Database $db) use ($roundId, $userId, $name, $state, $turns): Empire {
            if ($db->fetchValue('SELECT 1 FROM empires WHERE round_id = :r AND user_id = :u FOR UPDATE', ['r' => $roundId, 'u' => $userId]) !== null) {
                throw new GameError('has_empire');
            }
            $closed = $this->roundEnd?->joinClosed($roundId);
            if ($closed !== null) {
                throw new GameError('join_closed', $closed);
            }
            if ($db->fetchValue('SELECT 1 FROM empires WHERE round_id = :r AND name = :n', ['r' => $roundId, 'n' => $name]) !== null) {
                throw new GameError('name_taken');
            }
            // a late joiner starts with less (or more), as the ruleset says; a restart is not a late join, and a
            // tournament has no late joiners
            if (!($this->roundEnd?->tournament($roundId) ?? false)) {
                $state = $this->ruleset->lateStart($state, $this->roster?->day($roundId) ?? 1);
            }
            [$tickedAt, $worldDay, $now] = $this->startClocks($roundId, $this->clock->now());
            $empire = $this->store->insert($roundId, $userId, $name, $state, $turns, $this->ruleset->score($state), $now,
                $tickedAt, $worldDay, $this->ruleset->networth($state), $this->ruleset->rankingColumns($state));
            $this->map?->place($roundId, 'empire', $empire->id);   // a full map refuses (map_full), and the empire is not founded
            $this->news->post($roundId, $empire->id, 'founded', ['empire' => $name], true, $name);
            $this->hooks?->fire('empire.founded', ['round_id' => $roundId, 'empire_id' => $empire->id, 'user_id' => $userId,
                'name' => $name]);
            return $empire;
        });
    }

    /** The turns a new empire starts with. */
    private function startTurns(): int
    {
        $pace = $this->ruleset->pace();
        return match ($this->ruleset->turnModel()) {
            TurnModel::DailyTurns => (int)$pace['start_turns'],
            TurnModel::ContinuousWithActions => (int)$pace['start_action_turns'],
            TurnModel::WorldCalendar => 0,
        };
    }

    /**
     * Where a new empire's clock starts: its first economy tick (ContinuousWithActions), or today as its first in-game
     * day (WorldCalendar), and the time its other clocks and its protection count from, which is now, or the round's
     * start for an empire founded in a tournament's sign-up window.
     * @return array{0:?int, 1:?int, 2:int} tickedAt, worldDay and the time the empire's clocks start
     */
    private function startClocks(int $roundId, int $now): array
    {
        $pace = $this->ruleset->pace();
        $model = $this->ruleset->turnModel();
        $start = (int)$this->db->fetchValue('SELECT starts_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
        return [$model === TurnModel::ContinuousWithActions ? max($now, $start) : null,
            $model === TurnModel::WorldCalendar ? CalendarService::startingDay($start, $now, (int)$pace['day_minutes'] * 60) : null,
            max($now, $start)];
    }

    /**
     * Inside the empire's change: begin it again with a new state, as a new empire of the round (a restart): its turns,
     * clocks and `created_at` start over, and it is protected again unless $protected is false. Its id, name and player
     * stay; the caller counts the restart and puts it back in play.
     */
    public function startOver(Empire $e, EmpireState $state, bool $protected): void
    {
        $now = $this->clock->now();
        [$tickedAt, $worldDay] = $this->startClocks($e->roundId, $now);
        $e->state = $state;
        $e->turns = $this->startTurns();
        $e->turnsUsed = 0;
        $e->marketTurn = -1;
        $e->marketBought = 0;
        $e->starterBought = 0;
        $e->createdAt = $now;
        $e->lastTurnAt = null;
        $e->tickedAt = $tickedAt;
        $e->worldDay = $worldDay;
        $e->nightlyAt = $now;
        $e->protectionEndedAt = $protected ? null : $now;
        $clockDay = (DayClock::of($this->ruleset))?->day($now) ?? DayClock::utcDay($now);
        $this->db->execute('UPDATE empires SET created_at = :now, clock_day = :d, turns_warned = 0 WHERE empire_id = :id',
            ['now' => $now, 'd' => $clockDay, 'id' => $e->id]);
        $this->map?->place($e->roundId, 'empire', $e->id);   // a new place, anew
        foreach (['empire_effects', 'tribute_due', 'empire_reports'] as $table) {
            $this->db->execute("DELETE FROM $table WHERE empire_id = :id", ['id' => $e->id]);
        }
    }

    /** Defeat is set by Game once the services it needs exist. */
    public function useDefeat(Defeat $defeat): void
    {
        $this->defeat = $defeat;
    }

    /** The round's map, which an empire is placed on when it is founded or starts again (null: the ruleset has none). */
    public function useMap(?GameMap $map): void
    {
        $this->map = $map;
    }

    /** The round's end (RoundEnd) and the roster that gives the round's day, set by Game once they exist. */
    public function useRoundEnd(RoundEnd $roundEnd, Roster $roster): void
    {
        $this->roundEnd = $roundEnd;
        $this->roster = $roster;
    }

    /** Fit the empire to its people and land, then work out its score, net worth and ranking columns, before saving. */
    private function rescore(Empire $e): void
    {
        $e->state = Limits::fit($this->ruleset, $e->state);
        $e->score = $this->ruleset->score($e->state);
        $e->networth = $this->ruleset->networth($e->state);
        $e->columns = $this->ruleset->rankingColumns($e->state);
    }

    /**
     * The empire's partners in active treaties (EmpireStore::partners()).
     * @return list<array{treaty_id:int, type:string, role:string, empire_id:int, land:int, score:int, networth:int, hours:int,
     *     terms:array<string,int|float>|null}>
     */
    public function partners(int $empireId): array
    {
        return $this->store->partners($empireId);
    }

    /**
     * With the empire locked: the treaty tribute and shares of their work partners have sent it since its last change. Read without a lock and
     * deleted by id, so a partner paying more at the same time never waits; what it adds now comes next time.
     */
    private function collectTribute(Empire $e): void
    {
        if (!Treaties::delivers($this->ruleset->treaties())) {
            return;
        }
        $got = [];
        foreach ($this->db->fetchAll('SELECT due_id, resource, amount FROM tribute_due WHERE empire_id = :id ORDER BY due_id',
            ['id' => $e->id]) as $r) {
            if ($this->db->execute('DELETE FROM tribute_due WHERE due_id = :id', ['id' => $r['due_id']]) === 1
                && isset($this->ruleset->resources()[$r['resource']])) {
                $got[(string)$r['resource']] = ($got[(string)$r['resource']] ?? 0) + (int)$r['amount'];
            }
        }
        if ($got !== []) {
            $e->state = Costs::receive($e->state, $got);
        }
    }

    /**
     * Run $change on the locked empire and save it with its new score. When that score leaves it fallen (Defeat), it
     * falls in the same transaction.
     * @param bool $allowOut change an empire that is out of play too (a restart, a return); otherwise it is refused
     * @throws GameError no_empire, empire_out
     */
    public function change(int $empireId, callable $change, bool $allowOut = false): Empire
    {
        $empire = $this->db->transaction(function () use ($empireId, $change, $allowOut): Empire {
            $e = $this->store->load($empireId, true) ?? throw new GameError('no_empire');
            if (!$allowOut && !$e->inPlay()) {
                throw new GameError('empire_out', ['name' => $e->name]);
            }
            $this->collectTribute($e);
            $change($e);
            $this->rescore($e);
            $this->defeat?->check($e);
            $this->store->save($e);
            $this->roundEnd?->settle([$e]);
            return $e;
        });
        $this->roundEnd?->flush();
        return $empire;
    }

    /**
     * The empire's timed effects now (EmpireStore::effects()), for code that sets one inside a change and must fold it
     * into the state it holds.
     * @return array<string,float>
     */
    public function effectsOf(int $empireId): array
    {
        return $this->store->effects($empireId);
    }

    /**
     * change() for a run that listed its empires first: null when the empire has fallen meanwhile, so one fall never
     * stops the run.
     */
    public function changeInPlay(int $empireId, callable $change): ?Empire
    {
        try {
            return $this->change($empireId, $change);
        } catch (GameError $e) {
            if ($e->key === 'empire_out') {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Change two empires in one transaction (an attack, an op): both rows are locked, lower id first so two changes
     * on the same pair never wait on each other, and both are saved with new scores.
     * @param callable(Empire $first, Empire $second): void $change gets them in the order asked for
     * @param array{actor?:int, out?:list<int>} $options see changeAll()
     * @return array{0: Empire, 1: Empire}
     */
    public function changeBoth(int $firstId, int $secondId, callable $change, array $options = []): array
    {
        if ($firstId === $secondId) {
            throw new GameError('self_target');
        }
        $all = $this->changeAll([$firstId, $secondId], static fn(array $e) => $change($e[$firstId], $e[$secondId]), $options);
        return [$all[$firstId], $all[$secondId]];
    }

    /**
     * Change several empires in one transaction (an attack with allies defending): every row is locked, lowest id
     * first, and every one is saved with a new score; one that falls with it falls in the same transaction. An empire
     * that is out of play is refused: `empire_out` when it is the actor (the first id given, or options `actor`), and
     * `target_out` for any other, unless options `out` lists it (an action that brings an empire back).
     * @param list<int> $ids
     * @param callable(array<int,Empire>): void $change gets them by id
     * @param array{actor?:int, out?:list<int>} $options
     * @return array<int,Empire>
     * @throws GameError no_empire, empire_out, target_out
     */
    public function changeAll(array $ids, callable $change, array $options = []): array
    {
        $ids = array_values(array_unique($ids));
        $actor = $options['actor'] ?? $ids[0] ?? 0;
        sort($ids);
        $empires = $this->db->transaction(function () use ($ids, $change, $actor, $options): array {
            $locked = [];
            foreach ($ids as $id) {
                $locked[$id] = $this->store->load($id, true) ?? throw new GameError('no_empire');
                if (!$locked[$id]->inPlay() && !in_array($id, $options['out'] ?? [], true)) {
                    throw new GameError($id === $actor ? 'empire_out' : 'target_out', ['name' => $locked[$id]->name]);
                }
                $this->collectTribute($locked[$id]);
            }
            $change($locked);
            foreach ($locked as $e) {
                $this->rescore($e);
            }
            foreach ($locked as $e) {
                $this->defeat?->check($e);
                $this->store->save($e);
            }
            $this->roundEnd?->settle(array_values($locked));
            return $locked;
        });
        $this->roundEnd?->flush();
        return $empires;
    }

    /**
     * Build $count of a building, paying its cost times the build_cost modifier. A building with `build_turns` goes
     * into the queue and joins the buildings when its turns have passed; buildings under way count toward `max`,
     * `excludes` and `requires`, and their number is capped by construction.slots. A building with `acres` needs that
     * much free land (of its `land` type, when it names one). The order costs `management.build` turns.
     * @throws GameError unknown, bad_count, cannot_build (reason), slots_full, no_room, not_enough, no_turns, plan_it
     */
    public function build(int $empireId, string $building, int $count): Empire
    {
        isset($this->ruleset->buildings()[$building]) || throw new GameError('unknown', ['item' => $building]);
        self::checkCount($count);
        return $this->change($empireId, function (Empire $e) use ($building, $count): void {
            $this->management?->charge($e, 'build');
            $this->buildIn($e, $building, $count);
        });
    }

    /**
     * build() on an empire already locked for change, without the turns (a planned build in WorldCalendar).
     * @throws GameError unknown, bad_count, cannot_build (reason), slots_full, no_room, not_enough
     */
    public function buildIn(Empire $e, string $building, int $count): void
    {
        $def = $this->ruleset->buildings()[$building] ?? throw new GameError('unknown', ['item' => $building]);
        self::checkCount($count);
        $s = $e->state;
        // the checks see buildings under way as built
        $check = $s->with(['buildings' => self::plus($s->buildings, $s->queued())]);
        for ($i = 0; $i < $count; $i++) {
            $reason = $this->ruleset->cannotBuild($check, $building);
            if ($reason !== null) {
                throw new GameError('cannot_build', ['building' => $building, 'reason' => $reason]);
            }
            $check = $check->with(['buildings' => [$building => ($check->buildings[$building] ?? 0) + 1] + $check->buildings]);
        }
        $acres = (int)($def['acres'] ?? 0) * $count;
        if ($acres > 0) {
            $free = Limits::free($this->ruleset, $s);
            $room = isset($def['land']) ? ($free['types'][$def['land']] ?? 0) : $free['total'];
            if ($acres > $room) {
                throw new GameError('no_room', ['building' => $building, 'acres' => $acres, 'free' => $room]);
            }
        }
        $price = Costs::times($def['cost'], $count, $this->ruleset->modifier($s, 'build_cost'));
        $s = Costs::pay($s, $price);
        $turns = (int)($def['build_turns'] ?? 0);
        if ($turns < 1) {
            $e->state = $s->with(['buildings' => [$building => ($s->buildings[$building] ?? 0) + $count] + $s->buildings]);
            $this->news->post($e->roundId, $e->id, 'built', ['building' => $building, 'count' => $count], false, $e->name);
            return;
        }
        $slots = $this->ruleset->construction()['slots'];
        if ($slots !== null && array_sum($s->queued()) + $count > $slots) {
            throw new GameError('slots_full', ['slots' => $slots, 'busy' => array_sum($s->queued())]);
        }
        $id = max([0, ...array_column($s->queue, 'id')]) + 1;
        $queue = [...$s->queue, ['id' => $id, 'building' => $building, 'count' => $count, 'left' => (float)$turns, 'cost' => $price]];
        $e->state = $s->with(['queue' => $queue]);
        $this->news->post($e->roundId, $e->id, 'build_queued', ['building' => $building, 'count' => $count, 'turns' => $turns],
            false, $e->name);
    }

    /** The turn costs of management steps; set by Game once the turn service exists. */
    public function useManagement(Management $management): void
    {
        $this->management = $management;
    }

    /**
     * Stop a building under way and get back all it cost.
     * @throws GameError not_queued
     */
    public function cancelBuild(int $empireId, int $queueId): Empire
    {
        return $this->change($empireId, function (Empire $e) use ($queueId): void {
            $s = $e->state;
            foreach ($s->queue as $i => $q) {
                if ($q['id'] === $queueId) {
                    $queue = $s->queue;
                    unset($queue[$i]);
                    $e->state = Costs::receive($s->with(['queue' => array_values($queue)]), $q['cost']);
                    return;
                }
            }
            throw new GameError('not_queued');
        });
    }

    /**
     * Pull down $count finished buildings, freeing their acres and paying back the building's `refund` share of its
     * cost (or construction.refund; 0 by default), rounded down.
     * @throws GameError unknown, bad_count, too_few_buildings
     */
    /**
     * Pay up to $amount of the empire's $resource debt from its stores.
     * @throws GameError unknown, bad_count, no_debt, not_enough
     */
    public function payDebt(int $empireId, string $resource, int $amount): Empire
    {
        isset($this->ruleset->resources()[$resource]) || throw new GameError('unknown', ['item' => $resource]);
        self::checkCount($amount);
        return $this->change($empireId, function (Empire $e) use ($resource, $amount): void {
            $s = $e->state;
            $owed = $s->debt[$resource] ?? 0;
            if ($owed <= 0) {
                throw new GameError('no_debt', ['resource' => $resource]);
            }
            $pay = min($amount, $owed);
            $have = $s->resource($resource);
            if ($have < $pay) {
                throw new GameError('not_enough', ['resource' => $resource, 'need' => $pay, 'have' => $have]);
            }
            $debt = $s->debt;
            $debt[$resource] = $owed - $pay;
            $e->state = $s->with(['resources' => [$resource => $have - $pay] + $s->resources,
                'debt' => array_filter($debt)]);
        });
    }

    /** Turn auto-pay of debt on or off: each tick then pays all upkeep due and as much debt as it can. */
    public function setAutoPay(int $empireId, bool $on): Empire
    {
        $this->ruleset->debtRules() !== null || throw new GameError('no_debt_rules');
        return $this->change($empireId, function (Empire $e) use ($on): void {
            $e->state = $e->state->with(['autoPayDebt' => $on]);
        });
    }

    public function demolish(int $empireId, string $building, int $count): Empire
    {
        $def = $this->ruleset->buildings()[$building] ?? throw new GameError('unknown', ['item' => $building]);
        self::checkCount($count);
        $share = (float)($def['refund'] ?? $this->ruleset->construction()['refund']);
        return $this->change($empireId, function (Empire $e) use ($def, $building, $count, $share): void {
            $have = $e->state->buildings[$building] ?? 0;
            if ($have < $count) {
                throw new GameError('too_few_buildings', ['building' => $building, 'have' => $have]);
            }
            $refund = [];
            foreach ($def['cost'] as $resource => $amount) {
                $back = (int)floor($amount * $count * $share + 1e-9);
                if ($back > 0) {
                    $refund[$resource] = $back;
                }
            }
            $buildings = $e->state->buildings;
            $buildings[$building] = $have - $count;
            $e->state = Costs::receive($e->state->with(['buildings' => array_filter($buildings)]), $refund);
        });
    }

    /**
     * Put $count idle people to work in a job: no more than the people not working yet. In a job with `skill`, the
     * new workers start at onHire()'s skill and pull the job's average toward it.
     * @throws GameError unknown, bad_count, no_idle
     */
    public function hire(int $empireId, string $job, int $count): Empire
    {
        $def = $this->ruleset->jobs()[$job] ?? throw new GameError('unknown', ['item' => $job]);
        self::checkCount($count);
        return $this->change($empireId, function (Empire $e) use ($def, $job, $count): void {
            $s = $e->state;
            $idle = max(0, $s->population - $s->totalWorkers());
            if ($count > $idle) {
                throw new GameError('no_idle', ['idle' => $idle]);
            }
            $had = $s->workers[$job] ?? 0;
            $skills = $s->skills;
            if (isset($def['skill'])) {
                $old = $skills[$job] ?? (float)$def['skill']['start'];
                $new = min((float)$def['skill']['max'], $this->ruleset->onHire($s, $job, $count));
                $skills[$job] = round(($old * $had + $new * $count) / ($had + $count), 4);
            }
            $e->state = $s->with(['workers' => [$job => $had + $count] + $s->workers, 'skills' => $skills]);
        });
    }

    /**
     * Send $count workers in a job back to the idle people; the rest keep their skill.
     * @throws GameError unknown, bad_count, too_few_workers
     */
    public function fire(int $empireId, string $job, int $count): Empire
    {
        isset($this->ruleset->jobs()[$job]) || throw new GameError('unknown', ['item' => $job]);
        self::checkCount($count);
        return $this->change($empireId, function (Empire $e) use ($job, $count): void {
            $s = $e->state;
            $have = $s->workers[$job] ?? 0;
            if ($have < $count) {
                throw new GameError('too_few_workers', ['job' => $job, 'have' => $have]);
            }
            $workers = $s->workers;
            $workers[$job] = $have - $count;
            $workers = array_filter($workers);
            $e->state = $s->with(['workers' => $workers, 'skills' => array_intersect_key($s->skills, $workers)]);
        });
    }

    /** @param array<string,int> $a @param array<string,int> $b @return array<string,int> */
    private static function plus(array $a, array $b): array
    {
        foreach ($b as $k => $n) {
            $a[$k] = ($a[$k] ?? 0) + $n;
        }
        return $a;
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

    /**
     * An empire name as founding takes it: trimmed, 3 to 32 letters, digits, spaces, dots, dashes or apostrophes, and no
     * two spaces in a row. The admin's rename uses it too.
     * @throws GameError bad_empire_name
     */
    public static function cleanName(string $name): string
    {
        $name = trim($name);
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_contains($name, '  ')) {
            throw new GameError('bad_empire_name');
        }
        return $name;
    }

    /** @throws GameError bad_count */
    public static function checkCount(int $count): void
    {
        if ($count < 1 || $count > self::MAX_COUNT) {
            throw new GameError('bad_count');
        }
    }
}

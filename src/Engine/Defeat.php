<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Shared\Offers\OffersService;

/**
 * How an empire leaves play and comes back (the ruleset's `defeat` section, docs/RULESETS.md#defeat-and-starting-over).
 *
 * An empire is `active`, or out of play: `dead` (it can only start again), or `out` (a state the ruleset words, such as
 * banished: it keeps its state and may be brought back by an action's `restore`). A fall is decided in one place,
 * EmpireService::change() and changeAll(), right after the empire's score is worked out: check() asks the ruleset's
 * defeated() (by default `defeat.when`), or takes what a service marked on the empire (`fall`, from an action's, a
 * battle's or an op's `defeat`), and fall() does everything a fall means, in the same transaction:
 *
 * - the status, reason and time are set, and the empire's state and row stay for the standings;
 * - public news `empire_fell`, and the private notice `you_fell`: who brought it down (if one empire did), why, and
 *   whether and from when it may start again;
 * - it leaves its alliance, its treaties and wars end, its market listings and the trade deals it offered are withdrawn
 *   (the goods come back to it), its open offers (shared feature `offers`) close, the deals offered to it are let
 *   run out so their senders get the goods back, its day plans, queued actions, orders and unresolved ops are
 *   dropped, attacks it sent come home, and the group attack it is in (`combat.group`) lets it go with its units;
 * - attacks of other empires on their way to it come home too, each in its sender's own transaction at the next
 *   `attacks` run (CombatService::recall()), because the fall holds no lock on the senders;
 * - it leaves the round's map, if the ruleset has one, so its place is free; a return (restore()) puts it on a place again;
 * - the module hook `empire.defeated` fires;
 * - the round's "N or fewer remain" check follows, once the change that caused the fall is saved (RoundEnd).
 *
 * Starting again (restart()), giving up (abdicate()), a return (restore()) and the idle sweep (sweepIdle()) are here too.
 */
final class Defeat
{
    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private NewsService $news,
        private Clock $clock,
        private AllianceService $alliances,
        private MarketService $market,
        private TradeService $trade,
        private CombatService $combat,
        private ?Hooks $hooks = null,
    ) {}

    private ?RoundEnd $roundEnd = null;
    private ?OffersService $offers = null;
    private ?GroupAttackService $groups = null;
    private ?GameMap $map = null;

    /** The round's map, which a fallen empire leaves and a returning one is placed on again (null: the ruleset has none). */
    public function useMap(?GameMap $map): void
    {
        $this->map = $map;
    }

    /** The offers are set by Game when the ruleset has them. */
    public function useOffers(OffersService $offers): void
    {
        $this->offers = $offers;
    }

    /** The group attacks are set by Game: a fallen empire leaves the one it is in, its units home. */
    public function useGroups(GroupAttackService $groups): void
    {
        $this->groups = $groups;
    }

    /** The round's end is set by Game once it exists. */
    public function useRoundEnd(RoundEnd $roundEnd): void
    {
        $this->roundEnd = $roundEnd;
    }

    /** What a measure of `defeat.when` is for the state: land (settled or not), population, score, resource.<key>, unit.<key> or building.<key>. */
    public static function measure(RulesetInterface $ruleset, EmpireState $s, string $measure): int
    {
        [$kind, $item] = array_pad(explode('.', $measure, 2), 2, '');
        return match ($kind) {
            'land' => $s->totalLand() + $s->unsettled,
            'population' => $s->population,
            'score' => $ruleset->score($s),
            'resource' => $s->resources[$item] ?? 0,
            'unit' => $s->units[$item] ?? 0,
            'building' => $s->buildings[$item] ?? 0,
            default => throw new \LogicException("Unknown defeat measure '$measure'"),
        };
    }

    // ------------------------------------------------------------------ falling

    /**
     * Mark the empires an attack, op or action brought down, from what the ruleset returned as `defeat`: one entry
     * `['side' => ..., 'state' => 'dead'|'out', 'reason' => key]`, or a list of them. The empire on the other side is
     * named as the one that did it. The fall happens when the change ends (check()).
     * @param array<string,Empire> $sides side name => the empire on it (attacker/defender, caster/target, self/target)
     * @throws \LogicException for an entry that does not say a known side, a state and a reason
     */
    public static function mark(mixed $entries, array $sides): void
    {
        if ($entries === null || $entries === []) {
            return;
        }
        if (!is_array($entries)) {
            throw new \LogicException('A defeat must be a list of side, state and reason');
        }
        foreach (isset($entries['side']) ? [$entries] : $entries as $x) {
            if (!is_array($x) || !isset($sides[$x['side'] ?? ''])
                || !in_array($x['state'] ?? null, [Empire::DEAD, Empire::OUT], true)
                || !is_string($x['reason'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $x['reason']) !== 1) {
                throw new \LogicException('A defeat needs a side (' . implode(', ', array_keys($sides))
                    . '), a state (dead or out) and a reason key');
            }
            $who = $sides[$x['side']];
            $other = null;
            foreach ($sides as $e) {
                $other ??= $e->id !== $who->id ? $e->id : null;
            }
            $who->fall ??= ['state' => $x['state'], 'reason' => $x['reason'], 'by' => $other];
        }
    }

    /**
     * Inside the empire's change, once its score is worked out: bring it down when it has fallen, by what a service
     * marked on it or by the ruleset's defeated(). Nothing happens to an empire that is out of play already.
     * @throws \LogicException when the ruleset's defeated() answers with something that is not a state and a reason
     */
    public function check(Empire $e): void
    {
        $fall = $e->fall;
        $by = $e->hitBy;
        $e->fall = null;
        $e->hitBy = null;
        if (!$e->inPlay()) {
            return;
        }
        if ($fall === null) {
            $found = $this->ruleset->defeated($e->state);
            if ($found === null) {
                return;
            }
            // checked as plain data: a ruleset class may return anything
            /** @var array<string,mixed> $found */
            if (!in_array($found['state'] ?? null, [Empire::DEAD, Empire::OUT], true)
                || !is_string($found['reason'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $found['reason']) !== 1) {
                throw new \LogicException("defeated() must return null, or a state (dead or out) and a reason key");
            }
            $fall = ['state' => $found['state'], 'reason' => $found['reason'], 'by' => $by];
        }
        $this->fall($e, $fall['state'], $fall['reason'], $fall['by'] ?? $by);
    }

    /**
     * Bring the empire down, with everything that goes with it (see the class comment). It saves the empire.
     * @param ?int $byId the empire that did it, when one did
     */
    public function fall(Empire $e, string $state, string $reason, ?int $byId = null): void
    {
        $now = $this->clock->now();
        $e->status = $state;
        $e->outAt = $now;
        $e->outReason = $reason;
        $by = $byId === null || $byId === $e->id ? null
            : $this->db->fetchValue('SELECT name FROM empires WHERE empire_id = :id', ['id' => $byId]);

        if ($this->alliances->of($e->id) !== null) {
            $this->alliances->dropOut($e->id);
        }
        $this->db->execute('DELETE FROM alliance_invites WHERE empire_id = :e', ['e' => $e->id]);
        $this->endTreaties($e, $now);
        $this->market->withdrawAll($e);
        $this->trade->withdrawAll($e);
        $this->closeOffers($e);
        $this->dropWork($e);
        $this->combat->bringHome($e);
        $this->groups?->dropOut($e);
        $this->db->execute('DELETE FROM tribute_due WHERE empire_id = :e', ['e' => $e->id]);
        $this->map?->vacate($e->roundId, 'empire', $e->id);
        $this->store->save($e);

        $this->news->post($e->roundId, null, 'empire_fell', ['empire' => $e->name, 'status' => $state, 'reason' => $reason], true, $e->name);
        $again = $this->restartInfo($e);
        $this->news->post($e->roundId, $e->id, 'you_fell', [
            'status' => $state, 'reason' => $reason,
            'fell_by' => $by === null ? 'none' : 'empire', 'by' => (string)($by ?? ''),
            'restart' => $again['allowed'] ? ($again['at'] > $now ? 'later' : 'now') : 'never',
            'until' => (int)$again['at'],
        ], false, $e->name);
        $this->hooks?->fire('empire.defeated', ['empire_id' => $e->id, 'round_id' => $e->roundId, 'state' => $state,
            'reason' => $reason, 'by' => $byId === $e->id ? null : $byId]);
        $this->roundEnd?->noteFall($e->roundId); // the round's "N or fewer remain" check follows the change
    }

    /** The empire's open offers (shared feature `offers`) close, as expired; a ruleset with no offers has none. */
    private function closeOffers(Empire $e): void
    {
        $this->offers?->closeAll(EmpirePurse::owner($e));
    }

    /** The empire's active and pending treaties end, and its wars; each partner of an active one is told. */
    private function endTreaties(Empire $e, int $now): void
    {
        $rows = $this->db->fetchAll(
            "SELECT treaty_id, treaty_type, empire_a, empire_b, status FROM treaties
             WHERE status IN ('pending', 'active') AND (empire_a = :a OR empire_b = :b) ORDER BY treaty_id FOR UPDATE",
            ['a' => $e->id, 'b' => $e->id]
        );
        foreach ($rows as $t) {
            $status = $t['status'] === 'active' ? 'ended' : ((int)$t['empire_a'] === $e->id ? 'withdrawn' : 'declined');
            $this->db->execute('UPDATE treaties SET status = :s, ended_at = :now, ended_by = :e WHERE treaty_id = :id',
                ['s' => $status, 'now' => $now, 'e' => $e->id, 'id' => $t['treaty_id']]);
            if ($t['status'] === 'active') {
                $partner = (int)$t['empire_a'] === $e->id ? (int)$t['empire_b'] : (int)$t['empire_a'];
                $this->news->post($e->roundId, $partner, 'treaty_lapsed', ['empire' => $e->name, 'type' => (string)$t['treaty_type']], false,
                    (string)$this->db->fetchValue('SELECT name FROM empires WHERE empire_id = :id', ['id' => $partner]));
            }
        }
        $this->db->execute('UPDATE wars SET ended_at = :now WHERE ended_at IS NULL AND (declarer_id = :a OR target_id = :b)',
            ['now' => $now, 'a' => $e->id, 'b' => $e->id]);
    }

    /**
     * The empire's planned and queued actions and unresolved ops are dropped, and its orders on their way come home
     * (the units go back to its state, which stays).
     */
    private function dropWork(Empire $e): void
    {
        foreach (['empire_plans', 'empire_queued_actions'] as $table) {
            $this->db->execute("DELETE FROM $table WHERE empire_id = :e", ['e' => $e->id]);
        }
        $this->db->execute('DELETE FROM spy_ops WHERE caster_id = :e AND resolved_at IS NULL', ['e' => $e->id]);
        $units = $e->state->units;
        foreach ($this->db->fetchAll('SELECT order_id, units FROM empire_orders WHERE empire_id = :e ORDER BY order_id FOR UPDATE',
            ['e' => $e->id]) as $o) {
            foreach ((array)json_decode((string)$o['units'], true) as $unit => $n) {
                $units[(string)$unit] = ($units[(string)$unit] ?? 0) + (int)$n;
            }
            $this->db->execute('DELETE FROM empire_orders WHERE order_id = :id', ['id' => $o['order_id']]);
        }
        $e->state = $e->state->with(['units' => $units]);
    }

    // ------------------------------------------------------------------ starting again

    /**
     * Whether an empire out of play may start again, and from when: `allowed` (now, or once `at` has passed), `at` (the
     * time the cooldown ends), `left` (restarts still to come in this round) and, when it may not, the `reason` as the
     * refusal's key: not_out, restart_off, restart_limit or restart_wait. Once the empire is out, the ruleset's
     * mayRestart() is asked first, and a no from it is restart_off like the settings' own.
     * @return array{allowed:bool, reason:?string, at:int, left:int}
     */
    public function restartInfo(Empire $e): array
    {
        $r = $this->ruleset->defeat()['restart'];
        $at = (int)$e->outAt + $r['cooldown_hours'] * 3600;
        $left = max(0, $r['max'] - $e->restarts);
        $reason = match (true) {
            $e->inPlay() => 'not_out',
            !$this->ruleset->mayRestart($e->state) => 'restart_off', // the ruleset has closed the door on this empire
            !$r['allowed'] || !($this->roundEnd?->restartAllowed($e->roundId) ?? true) => 'restart_off', // no restart in a tournament
            $left < 1 => 'restart_limit',
            default => null,
        };
        // a cooldown that has not run out is not a refusal for the notice, which names the time; restart() refuses it
        return ['allowed' => $reason === null, 'reason' => $reason ?? ($this->clock->now() < $at ? 'restart_wait' : null),
            'at' => $at, 'left' => $left];
    }

    /**
     * Start again: the empire out of play begins anew as a new empire of the round, with the state the ruleset's
     * restartState() builds from the old one and the player's choices. The row is reused (the id, name and player stay);
     * its restarts go up, its turns, clocks and creation time start over, and its alliances and treaties are not
     * restored. It is protected again unless `restart.protection` is false. News: `empire_returned`.
     * @param array<string,string> $choices answers to newEmpireChoices() (race, ...)
     * @throws GameError no_empire, not_out, restart_off, restart_limit, restart_wait, bad_choice
     */
    public function restart(int $empireId, array $choices): Empire
    {
        return $this->empires->change($empireId, function (Empire $e) use ($choices): void {
            $info = $this->restartInfo($e);
            if ($info['allowed'] !== true || $info['reason'] !== null) {
                throw new GameError((string)$info['reason'], ['until' => $info['at'], 'max' => $this->ruleset->defeat()['restart']['max']]);
            }
            try {
                $state = $this->ruleset->restartState($e->state, $choices, $e->restarts + 1);
            } catch (\InvalidArgumentException) {
                throw new GameError('bad_choice');
            }
            $e->restarts++;
            $e->status = Empire::ACTIVE;
            $e->outAt = null;
            $e->outReason = null;
            $this->empires->startOver($e, $state, $this->ruleset->defeat()['restart']['protection']);
            $this->news->post($e->roundId, null, 'empire_returned', ['empire' => $e->name], true, $e->name);
        }, true);
    }

    /**
     * Inside an action's transaction, with the empire locked: bring an empire that is `out` (not `dead`) back into play
     * with the state it kept (an action result's `restore`). Its alliances and treaties are not restored.
     * @throws GameError not_restorable
     */
    public function restore(Empire $e): void
    {
        if ($e->status !== Empire::OUT) {
            throw new GameError('not_restorable', ['name' => $e->name]);
        }
        $this->backIntoPlay($e);
    }

    /**
     * Inside the empire's change, with the empire locked: bring an empire that is out of play back, `dead` or `out`, with the
     * state it has now (the admin's player editor). Its alliances and treaties are not restored. The change's own defeat
     * check follows: an empire that still meets the ruleset's defeat conditions falls again at once.
     * @throws GameError not_out, map_full
     */
    public function reinstate(Empire $e): void
    {
        if ($e->inPlay()) {
            throw new GameError('not_out', ['name' => $e->name]);
        }
        $this->backIntoPlay($e);
    }

    private function backIntoPlay(Empire $e): void
    {
        $e->status = Empire::ACTIVE;
        $e->outAt = null;
        $e->outReason = null;
        $this->map?->place($e->roundId, 'empire', $e->id);
        $this->news->post($e->roundId, null, 'empire_returned', ['empire' => $e->name], true, $e->name);
    }

    // ------------------------------------------------------------------ giving up

    /**
     * The player gives their empire up, to the state `defeat.abdicate` names, with the reason `abdicated`.
     * @throws GameError confirm_needed, abdicate_off, empire_out, no_empire
     */
    public function abdicate(int $empireId, bool $confirmed): Empire
    {
        if (!$confirmed) {
            throw new GameError('confirm_needed');
        }
        $state = $this->ruleset->defeat()['abdicate'] ?? throw new GameError('abdicate_off');
        return $this->empires->change($empireId, function (Empire $e) use ($state): void {
            $e->fall = ['state' => $state, 'reason' => 'abdicated', 'by' => null];
        });
    }

    // ------------------------------------------------------------------ idle empires

    /**
     * The time the empire's player last showed up: the later of its last turn (or its founding) and their last sign-in.
     */
    public function lastSeen(Empire $e): int
    {
        $login = $this->db->fetchValue('SELECT last_login FROM users WHERE user_id = :u', ['u' => $e->userId]);
        return max($e->lastTurnAt ?? $e->createdAt, $login === null ? 0 : (int)$login);
    }

    /**
     * The daily run: an empire whose player has neither spent a turn nor signed in for `defeat.idle_days` days goes
     * out of play (`dead`, reason `idle`), or with `idle_action` delete is removed (its rows cascade; news
     * `empire_removed`). Each empire is changed in its own transaction; one failing does not stop the others.
     * @return int empires taken out of play or removed
     */
    public function sweepIdle(int $roundId): int
    {
        $days = $this->ruleset->defeat()['idle_days'];
        if ($days === null) {
            return 0;
        }
        $delete = $this->ruleset->defeat()['idle_action'] === 'delete';
        $done = 0;
        $failed = [];
        foreach ($this->store->inRound($roundId, true) as $e) {
            try {
                if ($e->inPlay()) {
                    if ($this->clock->now() - $this->lastSeen($e) < $days * 86400) {
                        continue;
                    }
                    $fell = $this->empires->changeInPlay($e->id, function (Empire $x) use ($days): void {
                        if ($this->clock->now() - $this->lastSeen($x) >= $days * 86400) {
                            $x->fall = ['state' => Empire::DEAD, 'reason' => 'idle', 'by' => null];
                        }
                    });
                    if ($fell === null || $fell->inPlay()) {
                        continue;
                    }
                } elseif (!($delete && $e->status === Empire::DEAD && $e->outReason === 'idle')) {
                    continue; // fallen another way
                }
                if ($delete) {
                    $this->remove($e->id);
                }
                $done++;
            } catch (\Throwable $ex) {
                $failed[] = "empire {$e->id}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('swept ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    /**
     * Remove an empire that fell as idle for good: attacks on their way to it come home first (a deleted empire takes
     * its attacks with it), then its rows go.
     */
    private function remove(int $empireId): void
    {
        $this->combat->recall($empireId);
        $this->db->transaction(function (Database $db) use ($empireId): void {
            $e = $this->store->load($empireId, true);
            if ($e === null || $e->status !== Empire::DEAD || $e->outReason !== 'idle') {
                return;
            }
            $this->news->post($e->roundId, null, 'empire_removed', ['empire' => $e->name,
                'days' => (int)($this->ruleset->defeat()['idle_days'] ?? 0)], true, $e->name);
            $db->execute("DELETE FROM empires WHERE empire_id = :id AND status = 'dead'", ['id' => $empireId]);
        });
    }
}

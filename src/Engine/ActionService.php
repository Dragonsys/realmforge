<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\Messages;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Shared\Offers\OffersService;

/**
 * A ruleset's own actions (RulesetInterface::rulesetActions()): set up a stand, show respect, settle land.
 *
 * The engine checks the parameters (a target empire in the same round, an item from the action's list, an amount up
 * to max_amount), refuses a target under protection (and an actor under protection, unless the action allows it),
 * pays the turns (a range is rolled) and the cost (times the amount), and runs RulesetInterface::perform() with both
 * empires locked, in one transaction. It saves both states, stores the timed effects and posts the notices and news.
 *
 * A queued action (`queue`) is checked and paid for at once and performed later: at the acting empire's next nightly
 * run, or after `queue` minutes by the timed task `actions`. Then it is checked again (a target that has since come
 * under protection, or gone, makes it fail with a notice; what was paid is not given back).
 *
 * An action with `requires: war` needs a war between the actor and its target (either side's declaration), or with
 * no target, some war the actor is in.
 *
 * An action with a `kind` shares its gains: a partner whose side of a treaty with the actor has `shares` for that kind
 * gets that share of each resource the actor gained, on top (not taken from the actor). It waits in tribute_due until
 * the partner's next change, and the partner hears of it (news treaty_share).
 */
final class ActionService
{
    /** Most queued actions one run resolves; the rest wait for the next run. */
    public const BATCH = 200;

    private ?Defeat $defeat = null;
    private ?OffersService $offers = null;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private TurnService $turns,
        private Protection $protection,
        private NewsService $news,
        private Clock $clock,
        private Random $random,
        private WorldService $world,
        private Messages $messages,
        private Lang $lang,
        private ?DiplomacyService $diplomacy = null,
    ) {}

    /** Defeat is set by Game once it exists. */
    public function useDefeat(Defeat $defeat): void
    {
        $this->defeat = $defeat;
    }

    /** The offers (shared feature `offers`) are set by Game when the ruleset has them: an action may post one. */
    public function useOffers(OffersService $offers): void
    {
        $this->offers = $offers;
    }

    public function enabled(): bool
    {
        return $this->ruleset->rulesetActions() !== [];
    }

    /**
     * The ruleset's actions, or those offered on one page.
     * @return array<string,array<string,mixed>>
     */
    public function list(?string $page = null): array
    {
        $all = $this->ruleset->rulesetActions();
        return $page === null ? $all : array_filter($all, static fn(array $a): bool => $a['page'] === $page);
    }

    /**
     * Perform (or queue) one of the ruleset's actions. Returns the action's result, or for a queued one when it is
     * due ('queued' => true, 'due_at' => a time, or null for the nightly run).
     * @param array<string,mixed> $params item and amount, as the player gave them
     * @param ?int $charged set to the turns the action cost (a range is rolled once, when it is paid)
     * @return array<string,mixed>
     * @throws GameError unknown, no_target, self_target, target_out, not_out, you_protected, protected_target, bad_item,
     *     bad_count, no_turns, not_enough, and whatever the ruleset's perform() refuses with
     */
    public function perform(int $empireId, string $key, ?int $targetId, array $params, ?int &$charged = null): array
    {
        $def = $this->def($key);
        $params = $this->params($def, $params);
        $wantsTarget = in_array('target', $def['params'], true);
        if ($wantsTarget && $targetId === null) {
            throw new GameError('no_target');
        }
        $targetId = $wantsTarget ? $targetId : null;
        $result = [];
        $run = function (Empire $e, ?Empire $t) use ($key, $def, $params, &$result, &$charged): void {
            $this->check($e, $t, $def);
            $charged = $this->pay($e, $def, $params);
            if ($def['queue'] !== null) {
                $result = $this->queue($e, $t, $key, $def, $params);
                return;
            }
            $result = $this->run($e, $t, $key, $params, false);
        };
        if ($targetId === null) {
            $this->empires->change($empireId, static fn(Empire $e) => $run($e, null));
        } else {
            $this->empires->changeBoth($empireId, $targetId, static fn(Empire $e, Empire $t) => $run($e, $t),
                $def['on_out'] ? ['out' => [$targetId]] : []);
        }
        return $result;
    }

    /**
     * Run one of the ruleset's actions for an empire as a gift, the way an accepted offer does (shared feature `offers`):
     * no turns, no cost, no protection check and never queued, with the action's item and amount checked as for a
     * player. An action that aims at a target cannot be run this way. Call it inside the transaction it belongs to.
     * @param array<string,mixed> $params item and amount
     * @return array<string,mixed> the action's result
     * @throws GameError unknown, no_target, bad_item, bad_count, and whatever the ruleset's perform() refuses with
     */
    public function performFree(int $empireId, string $key, array $params): array
    {
        $def = $this->def($key);
        if (in_array('target', $def['params'], true)) {
            throw new GameError('no_target');
        }
        $params = $this->params($def, $params);
        $result = [];
        $this->empires->change($empireId, function (Empire $e) use ($key, $params, &$result): void {
            $result = $this->run($e, null, $key, $params, false);
        });
        return $result;
    }

    /**
     * The timed task: perform every queued action whose time has come (not the nightly ones), oldest first, each in
     * its own transaction.
     * @return int actions resolved
     */
    public function resolve(int $limit = self::BATCH): int
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM empire_queued_actions WHERE due_at IS NOT NULL AND due_at <= :now ORDER BY due_at, queued_id
             LIMIT ' . max(1, $limit),
            ['now' => $this->clock->now()]
        );
        $done = 0;
        foreach ($rows as $q) {
            $ids = [(int)$q['empire_id']];
            if ($q['target_id'] !== null) {
                $ids[] = (int)$q['target_id'];
            }
            try {
                $this->empires->changeAll($ids, function (array $locked) use ($q, &$done): void {
                    $t = $q['target_id'] === null ? null : $locked[(int)$q['target_id']];
                    $done += $this->resolveOne($q, $locked[(int)$q['empire_id']], $t);
                });
            } catch (GameError $err) {
                // an empire is gone, or fell: the actor's own queued actions went with it. One aimed at an empire that fell
                // meanwhile is dropped, and its actor told.
                if ($err->key === 'target_out' && $this->db->execute('DELETE FROM empire_queued_actions WHERE queued_id = :q',
                    ['q' => (int)$q['queued_id']]) > 0) {
                    $actor = $this->db->fetchOne('SELECT round_id, name FROM empires WHERE empire_id = :e', ['e' => (int)$q['empire_id']]);
                    $this->news->post((int)$actor['round_id'], (int)$q['empire_id'], 'action_failed',
                        ['action' => (string)$q['action_key'], 'reason' => 'target_out'], false, (string)$actor['name']);
                }
            }
        }
        return $done;
    }

    /**
     * The empires an empire's actions queued for the night are aimed at, so the nightly run can lock them all
     * (lowest id first) before it starts.
     * @return list<int>
     */
    public function nightlyTargets(int $empireId): array
    {
        return array_map('intval', array_column($this->db->fetchAll(
            "SELECT DISTINCT q.target_id FROM empire_queued_actions q JOIN empires t ON t.empire_id = q.target_id
             WHERE q.empire_id = :e AND q.due_at IS NULL AND t.status = 'active'",
            ['e' => $empireId]
        ), 'target_id'));
    }

    /**
     * Inside the empire's nightly run, with it and its targets locked: perform its actions queued for the night.
     * @param array<int,Empire> $locked every empire the run locked, by id
     * @return int actions resolved
     */
    public function resolveNightly(Empire $e, array $locked): int
    {
        $done = 0;
        foreach ($this->db->fetchAll(
            'SELECT * FROM empire_queued_actions WHERE empire_id = :e AND due_at IS NULL ORDER BY queued_id', ['e' => $e->id]
        ) as $q) {
            $done += $this->resolveOne($q, $e, $q['target_id'] === null ? null : ($locked[(int)$q['target_id']] ?? null));
        }
        return $done;
    }

    /**
     * The actions an empire has waiting.
     * @return list<array{queued_id:int, action:string, target_id:?int, params:array<string,mixed>, due_at:?int}>
     */
    public function queued(int $empireId): array
    {
        return array_map(static fn(array $r): array => [
            'queued_id' => (int)$r['queued_id'], 'action' => (string)$r['action_key'],
            'target_id' => $r['target_id'] === null ? null : (int)$r['target_id'],
            'params' => (array)json_decode((string)$r['params'], true), 'due_at' => $r['due_at'] === null ? null : (int)$r['due_at'],
        ], $this->db->fetchAll('SELECT * FROM empire_queued_actions WHERE empire_id = :e ORDER BY queued_id', ['e' => $empireId]));
    }

    /** @return array<string,mixed> the action's settings @throws GameError unknown */
    public function def(string $key): array
    {
        return $this->ruleset->rulesetActions()[$key] ?? throw new GameError('unknown', ['item' => $key]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The action's item and amount, checked.
     * @param array<string,mixed> $def @param array<string,mixed> $given @return array{item?:string, amount?:int}
     * @throws GameError bad_item, bad_count
     */
    private function params(array $def, array $given): array
    {
        $out = [];
        if (in_array('item', $def['params'], true)) {
            $item = is_scalar($given['item'] ?? null) ? (string)$given['item'] : '';
            if (!in_array($item, $def['items'], true)) {
                throw new GameError('bad_item', ['item' => $item]);
            }
            $out['item'] = $item;
        }
        if (in_array('amount', $def['params'], true)) {
            $amount = $given['amount'] ?? null;
            if (!is_int($amount) && !(is_string($amount) && preg_match('/^\d{1,9}$/', $amount) === 1)) {
                throw new GameError('bad_count');
            }
            $amount = (int)$amount;
            if ($amount < 1 || $amount > $def['max_amount']) {
                throw new GameError('bad_count');
            }
            $out['amount'] = $amount;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $def
     * @throws GameError self_target, no_target, you_protected, protected_target, needs_war, no_enemy
     */
    private function check(Empire $e, ?Empire $t, array $def): void
    {
        if ($t !== null) {
            if ($t->id === $e->id) {
                throw new GameError('self_target');
            }
            if ($t->roundId !== $e->roundId) {
                throw new GameError('no_target');
            }
            if ($def['on_out'] ? $t->inPlay() : !$t->inPlay()) {
                throw new GameError($def['on_out'] ? 'not_out' : 'target_out', ['name' => $t->name]);
            }
        }
        if (($def['requires'] ?? null) === 'war') {
            if ($t !== null && !($this->diplomacy?->atWar($e->id, $t->id) ?? false)) {
                throw new GameError('needs_war', ['name' => $t->name]);
            }
            if ($t === null && ($this->diplomacy?->wars($e->id) ?? []) === []) {
                throw new GameError('no_enemy');
            }
        }
        if ($def['in_protection']) {
            return;
        }
        if ($this->protection->active($e)) {
            throw new GameError('you_protected');
        }
        if ($t !== null && $t->inPlay() && $this->protection->active($t)) {
            throw new GameError('protected_target', ['name' => $t->name]);
        }
    }

    /**
     * Pay the turns (a range is rolled) and the cost (times the amount).
     * @param array<string,mixed> $def @param array{item?:string, amount?:int} $params
     * @return int the turns charged
     * @throws GameError not_enough, no_turns
     */
    private function pay(Empire $e, array $def, array $params): int
    {
        $times = $params['amount'] ?? 1;
        $resources = $e->state->resources;
        foreach ($def['cost'] as $resource => $each) {
            $need = (int)ceil($each * $times - 1e-9);
            $have = $resources[$resource] ?? 0;
            if ($have < $need) {
                throw new GameError('not_enough', ['resource' => $resource, 'need' => $need, 'have' => $have]);
            }
            $resources[$resource] = $have - $need;
        }
        $e->state = $e->state->with(['resources' => $resources]);
        // pools that collect a share of actions' costs
        $moves = [];
        $pools = $this->turns->pools;
        foreach ($pools?->pools() ?? [] as $pool => $p) {
            $share = $pools->collects($pool, 'actions');
            $paid = (int)ceil(($def['cost'][$p['resource']] ?? 0) * $times - 1e-9);
            $moves[$pool] = (int)floor($paid * $share + 1e-9);
        }
        $this->turns->settlePools($e, array_filter($moves));
        return $this->turns->charge($e, $def['turns']);
    }

    /**
     * @param array<string,mixed> $def @param array{item?:string, amount?:int} $params
     * @return array{queued:true, due_at:?int}
     */
    private function queue(Empire $e, ?Empire $t, string $key, array $def, array $params): array
    {
        $now = $this->clock->now();
        $due = $def['queue'] === 'nightly' ? null : $now + (int)$def['queue'] * 60;
        $this->db->execute(
            'INSERT INTO empire_queued_actions (empire_id, target_id, action_key, params, queued_at, due_at)
             VALUES (:e, :t, :k, :p, :now, :due)',
            ['e' => $e->id, 't' => $t?->id, 'k' => $key, 'p' => (string)json_encode($params, JSON_THROW_ON_ERROR),
                'now' => $now, 'due' => $due]
        );
        $this->news->post($e->roundId, $e->id, 'action_queued', ['action' => $key], false, $e->name);
        return ['queued' => true, 'due_at' => $due];
    }

    /**
     * Perform a queued action now (both empires locked) and drop it from the queue. A check that fails now (the
     * target is protected or gone, or perform() refuses) is told to the acting player and the action is dropped.
     * @param array<string,mixed> $q the empire_queued_actions row
     * @return int 1, or 0 when another run already took it
     */
    private function resolveOne(array $q, Empire $e, ?Empire $t): int
    {
        if ($this->db->execute('DELETE FROM empire_queued_actions WHERE queued_id = :q', ['q' => (int)$q['queued_id']]) === 0) {
            return 0;
        }
        $key = (string)$q['action_key'];
        try {
            $def = $this->def($key);
            if ($q['target_id'] !== null && $t === null) {
                throw new GameError('no_target');
            }
            $this->check($e, $t, $def);
            $this->run($e, $t, $key, (array)json_decode((string)$q['params'], true), true);
        } catch (GameError $err) {
            $this->news->post($e->roundId, $e->id, 'action_failed', ['action' => $key, 'reason' => $err->key], false, $e->name);
        }
        return 1;
    }

    /**
     * Partners' shares of what an action of a kind gained the actor (see the class notes).
     * @param array<string,int> $before the actor's resources before the action
     */
    private function shareGains(Empire $e, string $key, array $before): void
    {
        $kind = $this->ruleset->rulesetActions()[$key]['kind'];
        $treaties = $this->ruleset->treaties();
        if (!is_string($kind) || !Treaties::delivers($treaties)) {
            return;
        }
        foreach ($this->empires->partners($e->id) as $p) {
            $share = Treaties::share(Treaties::apply($treaties[$p['type']] ?? [], $p['terms']), $p['role'] === 'proposer' ? 'acceptor' : 'proposer', $kind);
            $gains = [];
            foreach ($e->state->resources as $res => $amount) {
                $n = (int)floor(max(0, $amount - ($before[$res] ?? 0)) * $share);
                if ($n > 0) {
                    $gains[$res] = $n;
                    $this->db->execute('INSERT INTO tribute_due (empire_id, resource, amount) VALUES (:e, :r, :n)',
                        ['e' => $p['empire_id'], 'r' => $res, 'n' => $n]);
                }
            }
            if ($gains !== []) {
                $this->news->post($e->roundId, $p['empire_id'], 'treaty_share', ['empire' => $e->name, 'kind' => $kind,
                    'gains' => $gains], false);
            }
        }
    }

    /**
     * Run the ruleset's perform() and keep what it returns.
     * @param array<string,mixed> $params
     * @return array<string,mixed> the action's result
     */
    private function run(Empire $e, ?Empire $t, string $key, array $params, bool $queued): array
    {
        $now = $this->clock->now();
        $context = new ActionContext($now, $this->random, $this->world->of($e->roundId), $this->protection->active($e), $queued);
        $before = $e->state->resources;
        $out = $this->ruleset->perform($key, $e->state, $t?->state, $params, $context);
        $e->state = $out->self;
        $this->shareGains($e, $key, $before);
        if ($t !== null && $out->target !== null) {
            $t->state = $out->target;
        }
        $this->turns->settlePools($e, $out->pools);
        foreach ($out->effects as $fx) {
            $who = $fx['side'] === 'target' ? $t : $e;
            if ($who === null) {
                continue;
            }
            $this->db->execute(
                'INSERT INTO empire_effects (empire_id, modifier, value, source, hostile, expires_at) VALUES (:e, :m, :v, :s, :h, :until)',
                ['e' => $who->id, 'm' => $fx['modifier'], 'v' => $fx['value'], 's' => "action:$key", 'h' => $who === $t ? 1 : 0,
                    'until' => $now + $fx['minutes'] * 60]
            );
            $effects = $who->state->effects;
            EmpireStore::combine($effects, $fx['modifier'], $fx['value']);
            $who->state = $who->state->with(['effects' => $effects]);
        }
        if ($t !== null && $out->target !== null) {
            $t->hitBy = $e->id;
        }
        if ($out->restore) {
            if ($t === null || $this->defeat === null) {
                throw new \LogicException('restore() needs an action with a target');
            }
            $this->defeat->restore($t);
        }
        Defeat::mark($out->defeats, ['self' => $e] + ($t === null ? [] : ['target' => $t]));
        RoundEnd::mark($out->endRound, ['self' => $e] + ($t === null ? [] : ['target' => $t]), $e);
        foreach ($out->notices as $n) {
            $who = $n['side'] === 'target' ? $t : $e;
            if ($who === null) {
                continue;
            }
            $params = $n['params'] + ($n['side'] === 'target' && $n['named'] ? ['empire' => $e->name] : []);
            $this->news->post($who->roundId, $who->id, $n['event'], $params, false, $who->name);
            if ($n['mail']) {
                $this->messages->notify($who->userId, $this->lang->t('news.' . $n['event'], $params));
            }
        }
        foreach ($out->news as $item) {
            $this->news->post($e->roundId, $e->id, $item['event'], $item['params'] + ['empire' => $e->name], true, $e->name);
        }
        foreach ($out->offers as $o) {
            ($this->offers ?? throw new \LogicException('The action posted an offer, and the ruleset has no offers section'))
                ->post(EmpirePurse::owner($e), $o['kind'], $o['params'], $o['price'], $o['hours']);
        }
        return $out->result;
    }
}

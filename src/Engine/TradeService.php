<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Trade deals (the ruleset's `trade`): one empire offers another some resources for others. What the proposer gives
 * leaves it at once; the other side accepts (paying what is asked and receiving the goods), declines, or lets it run
 * out after deal_hours, and the proposer may withdraw it. Declined, withdrawn and expired deals give the goods back.
 * An empire may have max_deals offers open. Deals cost no turns and no fee.
 *
 * With `requires_treaty`, deals are only offered and taken between empires with a treaty in force (of one of the listed
 * types). With `transport`, the goods each side sends must fit in its own carrying units (unit => how much one
 * carries): the proposer's when it offers, the other side's when it accepts. The units are not used up.
 *
 * Units with `trade: true` may be offered and asked for like resources, and a resource with `trade: false` may not
 * (`not_tradable`). Each side's goods reach the other through the
 * ruleset's onTransfer hook (kind deal). Where `protection.blocks` has trade, an empire under protection neither offers
 * nor takes deals, nor is offered them.
 */
final class TradeService
{
    /** Most expired deals one run closes; the rest wait for the next run. */
    public const BATCH = 200;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private NewsService $news,
        private Clock $clock,
        private ?Protection $protection = null,
        private ?Management $management = null,
    ) {}

    /**
     * Offer goods for goods.
     * @param array<string,mixed> $gives
     * @param array<string,mixed> $wants
     * @return int the deal's id
     * @throws GameError no_trade, self_target, no_target, bad_deal, unknown, bad_count, deal_limit, not_enough,
     *     deal_needs_treaty, no_transport
     */
    public function offer(int $fromId, int $toId, array $gives, array $wants): int
    {
        $this->trade();
        $id = 0;
        $this->empires->change($fromId, function (Empire $from) use ($toId, $gives, $wants, &$id): void {
            $this->management?->charge($from, 'trade');
            $id = $this->offerFrom($from, $toId, $gives, $wants);
        });
        return $id;
    }

    /**
     * offer() from an empire already locked for change, without the turns (a planned deal in WorldCalendar).
     * @param array<string,mixed> $gives
     * @param array<string,mixed> $wants
     * @throws GameError no_trade, self_target, no_target, bad_deal, unknown, bad_count, deal_limit, not_enough,
     *     deal_needs_treaty, no_transport
     */
    public function offerFrom(Empire $from, int $toId, array $gives, array $wants): int
    {
        $trade = $this->trade();
        if ($from->id === $toId) {
            throw new GameError('self_target');
        }
        $gives = $this->goods($gives);
        $wants = $this->goods($wants);
        if ($gives === [] || $wants === []) {
            throw new GameError('bad_deal');
        }
        $to = $this->store->load($toId);
        if ($to === null || $to->roundId !== $from->roundId) {
            throw new GameError('no_target');
        }
        $this->protection?->check('trade', $from, $to);
        $this->checkPartners($from, $to, $trade);
        $this->checkTransport($from, $gives, $trade);
        $open = (int)$this->db->fetchValue("SELECT COUNT(*) FROM trade_deals WHERE from_id = :f AND status = 'pending'",
            ['f' => $from->id]);
        if ($open >= $trade['max_deals']) {
            throw new GameError('deal_limit', ['max' => $trade['max_deals']]);
        }
        $from->state = Costs::payGoods($from->state, $gives, $this->ruleset->units());
        $now = $this->clock->now();
        $this->db->execute(
            "INSERT INTO trade_deals (round_id, from_id, to_id, gives, wants, status, created_at, expires_at)
             VALUES (:r, :f, :t, :gives, :wants, 'pending', :now, :until)",
            ['r' => $from->roundId, 'f' => $from->id, 't' => $to->id, 'now' => $now,
                'until' => $now + $trade['deal_hours'] * 3600,
                'gives' => (string)json_encode($gives, JSON_THROW_ON_ERROR),
                'wants' => (string)json_encode($wants, JSON_THROW_ON_ERROR)]
        );
        $id = $this->db->lastInsertId();
        $this->news->post($to->roundId, $to->id, 'deal_offered', ['empire' => $from->name], false, $to->name);
        return $id;
    }

    /** The other side takes the deal. @throws GameError no_deal, not_enough, deal_needs_treaty, no_transport */
    public function accept(int $empireId, int $dealId): void
    {
        $fromId = $this->proposer($dealId);
        if ($fromId === $empireId) {
            throw new GameError('no_deal');
        }
        $this->empires->changeBoth($fromId, $empireId, function (Empire $from, Empire $to) use ($dealId): void {
            $d = $this->lockPending($dealId);
            if ((int)$d['to_id'] !== $to->id || (int)$d['expires_at'] <= $this->clock->now()) {
                throw new GameError('no_deal');
            }
            $gives = self::decode((string)$d['gives']);
            $wants = self::decode((string)$d['wants']);
            $trade = $this->trade();
            $this->management?->charge($to, 'trade', false);
            $this->protection?->check('trade', $to, $from);
            $this->checkPartners($from, $to, $trade);
            $this->checkTransport($to, $wants, $trade);
            $units = $this->ruleset->units();
            $paid = Costs::payGoods($to->state, $wants, $units);
            $to->state = Costs::arrive($this->ruleset, $gives, $from->state, $paid, 'deal');
            $from->state = Costs::arrive($this->ruleset, $wants, $paid, $from->state, 'deal');
            $this->closeDeal($dealId, 'accepted');
            $this->news->post($from->roundId, $from->id, 'deal_accepted', ['empire' => $to->name], false, $from->name);
        }, ['actor' => $empireId]);
    }

    /** The other side turns the deal down; the goods go back. @throws GameError no_deal */
    public function decline(int $empireId, int $dealId): void
    {
        $this->giveBack($dealId, 'declined', $empireId, 'to_id');
    }

    /** The proposer takes the deal back. @throws GameError no_deal */
    public function withdraw(int $empireId, int $dealId): void
    {
        $this->giveBack($dealId, 'withdrawn', $empireId, 'from_id');
    }

    /**
     * The empire's open deals, both ways, newest first.
     * @return list<array{deal_id:int, from_id:int, to_id:int, other:string, mine:bool, gives:array<string,int>,
     *     wants:array<string,int>, expires_at:int}>
     */
    public function deals(int $empireId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT d.*, e.name AS other FROM trade_deals d
             JOIN empires e ON e.empire_id = IF(d.from_id = :me, d.to_id, d.from_id)
             WHERE (d.from_id = :me2 OR d.to_id = :me3) AND d.status = 'pending' ORDER BY d.deal_id DESC",
            ['me' => $empireId, 'me2' => $empireId, 'me3' => $empireId]
        );
        return array_map(static fn(array $r): array => ['deal_id' => (int)$r['deal_id'], 'from_id' => (int)$r['from_id'],
            'to_id' => (int)$r['to_id'], 'other' => (string)$r['other'], 'mine' => (int)$r['from_id'] === $empireId,
            'gives' => self::decode((string)$r['gives']), 'wants' => self::decode((string)$r['wants']),
            'expires_at' => (int)$r['expires_at']], $rows);
    }

    /**
     * Inside the fall of a proposer (Defeat): withdraw every deal it offered, the goods back to it. Deals offered to the
     * fallen are closed by expire(), which gives their senders the goods back in their own transactions.
     * @return int deals withdrawn
     */
    public function withdrawAll(Empire $from): int
    {
        $rows = $this->db->fetchAll("SELECT * FROM trade_deals WHERE from_id = :f AND status = 'pending' ORDER BY deal_id FOR UPDATE",
            ['f' => $from->id]);
        foreach ($rows as $d) {
            $from->state = Costs::receiveGoods($from->state, self::decode((string)$d['gives']), $this->ruleset->units());
            $this->closeDeal((int)$d['deal_id'], 'withdrawn');
        }
        return count($rows);
    }

    /**
     * Close deals that ran out of time, or were offered to an empire that has fallen since, giving the goods back, each
     * in its own transaction. One failing doesn't stop the others; the run then reports the failures.
     * @return int deals closed
     */
    public function expire(int $limit = self::BATCH): int
    {
        $due = $this->db->fetchAll(
            "SELECT d.deal_id FROM trade_deals d JOIN empires t ON t.empire_id = d.to_id
             WHERE d.status = 'pending' AND (d.expires_at <= :now OR t.status <> 'active')
             ORDER BY d.expires_at, d.deal_id LIMIT " . max(1, min(1000, $limit)),
            ['now' => $this->clock->now()]
        );
        $done = 0;
        $failed = [];
        foreach ($due as $row) {
            try {
                $this->giveBack((int)$row['deal_id'], 'expired');
                $done++;
            } catch (GameError) {
                $done++; // closed by someone else meanwhile
            } catch (\Throwable $ex) {
                $failed[] = "deal {$row['deal_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('closed ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    /**
     * Close a pending deal and give the proposer its goods back. With $side, only that party may do it.
     * @throws GameError no_deal
     */
    private function giveBack(int $dealId, string $status, ?int $empireId = null, ?string $side = null): void
    {
        $this->empires->change($this->proposer($dealId), function (Empire $from) use ($dealId, $status, $empireId, $side): void {
            $d = $this->lockPending($dealId);
            if ($side !== null && (int)$d[$side] !== $empireId) {
                throw new GameError('no_deal');
            }
            $from->state = Costs::receiveGoods($from->state, self::decode((string)$d['gives']), $this->ruleset->units());
            $this->closeDeal($dealId, $status);
            if ($status !== 'withdrawn') {
                $to = $this->store->load((int)$d['to_id']);
                $this->news->post($from->roundId, $from->id, 'deal_' . $status, ['empire' => $to->name ?? ''], false, $from->name);
            }
        });
    }

    /** @throws GameError no_deal */
    private function proposer(int $dealId): int
    {
        $from = (int)$this->db->fetchValue('SELECT from_id FROM trade_deals WHERE deal_id = :id', ['id' => $dealId]);
        return $from === 0 ? throw new GameError('no_deal') : $from;
    }

    /**
     * @return array<string,mixed>
     * @throws GameError no_deal
     */
    private function lockPending(int $dealId): array
    {
        $d = $this->db->fetchOne('SELECT * FROM trade_deals WHERE deal_id = :id FOR UPDATE', ['id' => $dealId]);
        if ($d === null || $d['status'] !== 'pending') {
            throw new GameError('no_deal');
        }
        return $d;
    }

    private function closeDeal(int $dealId, string $status): void
    {
        $this->db->execute('UPDATE trade_deals SET status = :s, closed_at = :now WHERE deal_id = :id',
            ['s' => $status, 'now' => $this->clock->now(), 'id' => $dealId]);
    }

    /**
     * @param array<string,mixed> $items
     * @return array<string,int> without the empty ones
     * @throws GameError unknown, not_tradable, bad_count
     */
    private function goods(array $items): array
    {
        $out = [];
        foreach ($items as $key => $count) {
            $count = is_int($count) ? $count : (is_string($count) && ctype_digit($count) ? (int)$count : -1);
            if ($count === 0) {
                continue;
            }
            if (!isset($this->ruleset->resources()[$key]) && ($this->ruleset->units()[$key]['trade'] ?? false) !== true) {
                throw new GameError('unknown', ['item' => (string)$key]);
            }
            if (isset($this->ruleset->resources()[$key]) && !MarketService::tradable($this->ruleset, (string)$key)) {
                throw new GameError('not_tradable', ['item' => (string)$key]);
            }
            EmpireService::checkCount($count);
            $out[(string)$key] = $count;
        }
        return $out;
    }

    /** @return array<string,int> */
    private static function decode(string $json): array
    {
        $out = [];
        foreach ((array)json_decode($json, true, 4, JSON_THROW_ON_ERROR) as $k => $v) {
            $out[(string)$k] = (int)$v;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $trade
     * @throws GameError deal_needs_treaty
     */
    private function checkPartners(Empire $a, Empire $b, array $trade): void
    {
        $needs = $trade['requires_treaty'];
        if ($needs === false) {
            return;
        }
        $type = $this->db->fetchValue(
            "SELECT treaty_type FROM treaties WHERE status = 'active'
               AND ((empire_a = :a AND empire_b = :b) OR (empire_a = :b2 AND empire_b = :a2))",
            ['a' => $a->id, 'b' => $b->id, 'a2' => $a->id, 'b2' => $b->id]
        );
        if ($type === null || (is_array($needs) && !in_array((string)$type, $needs, true))) {
            throw new GameError('deal_needs_treaty', ['name' => $b->name]);
        }
    }

    /**
     * @param array<string,int> $goods what the empire sends
     * @param array<string,mixed> $trade
     * @throws GameError no_transport
     */
    private function checkTransport(Empire $e, array $goods, array $trade): void
    {
        if ($trade['transport'] === []) {
            return;
        }
        $room = 0;
        foreach ($trade['transport'] as $unit => $carries) {
            $room += (int)floor(($e->state->units[$unit] ?? 0) * $carries);
        }
        $load = array_sum($goods);
        if ($load > $room) {
            throw new GameError('no_transport', ['need' => $load, 'have' => $room]);
        }
    }

    /**
     * @return array{fee:float, listing_hours:int, max_listings:int, deal_hours:int, max_deals:int,
     *     requires_treaty:bool|list<string>, transport:array<string,float>, withdraw:bool}
     * @throws GameError no_trade
     */
    private function trade(): array
    {
        return $this->ruleset->trade() ?? throw new GameError('no_trade');
    }
}

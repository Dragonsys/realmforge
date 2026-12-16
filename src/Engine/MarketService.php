<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The world market and the player market. Trades cost no turns.
 *
 * **World market** (the ruleset's `market`): the game sells and buys goods from a stock per round, refilled every
 * hour by refill_per_day / 24 up to max_stock. A unit costs
 *
 *     price x (1 + scarcity x (1 - stock / max_stock)) x (1 + holdings x held / max_stock)
 *
 * where held is what the buyer already has, so goods get dearer as the stock runs down, and (with holdings) for a
 * buyer who already holds a lot, which stops buying cheap to sell dear. A purchase of n units is priced at the
 * middle of the purchase (stock - n/2, held + n/2), rounded up, so buying in one go costs about what buying one at a
 * time would. Selling pays sell_share of the scarcity price at stock + n/2, rounded down, and can't fill the stock
 * past max_stock.
 *
 * **Player market** (the ruleset's `trade`): a seller lists an amount of a resource (not money) at a price per
 * unit; the goods leave the seller at once and come back if cancelled or unsold after listing_hours. A buyer takes
 * any part of a listing; the seller gets the money less the fee. An empire may hold max_listings open listings.
 *
 * A resource may say `trade: false`: it is then not for sale on either market, not listed and not in a deal
 * (`not_tradable`), though offers and events may still give or take it. Units follow their own flag, `trade: true`
 * to be traded (the default is not); aid between treaty partners does not look at either flag.
 */
final class MarketService
{
    /** Most expired listings one run closes; the rest wait for the next run. */
    public const BATCH = 200;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private NewsService $news,
        private Clock $clock,
        private ?Protection $protection = null,
        private ?Management $management = null,
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->worldMarket() !== [] || $this->ruleset->trade() !== null;
    }

    /** Whether a resource may be bought, sold, listed or put in a deal: it does not say `trade: false`. */
    public static function tradable(RulesetInterface $ruleset, string $resource): bool
    {
        return ($ruleset->resources()[$resource]['trade'] ?? true) !== false;
    }

    /** A new round starts with each good's opening stock. */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        foreach ($this->ruleset->worldMarket() as $resource => $g) {
            $db->execute('INSERT INTO world_market (round_id, resource, stock, updated_at) VALUES (:r, :res, :stock, :now)',
                ['r' => $roundId, 'res' => $resource, 'stock' => $g['stock'], 'now' => $now]);
        }
    }

    // ------------------------------------------------------------------ world market

    /**
     * Each good's stock and what one unit costs this empire or pays it now.
     * @return array<string,array{stock:int, max_stock:int, buy:int, sell:int}>
     */
    public function prices(Empire $e): array
    {
        $stocks = [];
        foreach ($this->db->fetchAll('SELECT resource, stock FROM world_market WHERE round_id = :r', ['r' => $e->roundId]) as $row) {
            $stocks[(string)$row['resource']] = (int)$row['stock'];
        }
        $out = [];
        foreach ($this->ruleset->worldMarket() as $resource => $g) {
            if (!self::tradable($this->ruleset, (string)$resource)) {
                continue; // a resource kept off the market is not listed
            }
            $stock = $stocks[$resource] ?? 0;
            $out[$resource] = ['stock' => $stock, 'max_stock' => $g['max_stock'],
                'buy' => $this->buyCost($g, $stock, $e->state->resources[$resource] ?? 0, 1,
                    $this->ruleset->modifier($e->state, "price.$resource")),
                'sell' => $this->sellPay($g, $stock, 1)];
        }
        return $out;
    }

    /**
     * What n units cost from a stock, for a buyer holding $held (see the class comment), times the buyer's
     * price.<resource> modifier.
     * @param array{price:float, max_stock:int, scarcity:float, holdings:float} $g
     */
    public function buyCost(array $g, int $stock, int $held, int $n, float $modifier = 1.0): int
    {
        $mid = $stock - $n / 2;
        $unit = $g['price'] * (1 + $g['scarcity'] * (1 - max(0.0, min(1.0, $mid / $g['max_stock']))))
            * (1 + $g['holdings'] * ($held + $n / 2) / $g['max_stock']) * $modifier;
        return (int)ceil($unit * $n - 1e-9);
    }

    /**
     * What selling n units to a stock pays (see the class comment).
     * @param array{price:float, max_stock:int, scarcity:float, sell_share:float} $g
     */
    public function sellPay(array $g, int $stock, int $n): int
    {
        $mid = $stock + $n / 2;
        $unit = $g['price'] * (1 + $g['scarcity'] * (1 - max(0.0, min(1.0, $mid / $g['max_stock'])))) * $g['sell_share'];
        return (int)floor($unit * $n + 1e-9);
    }

    /**
     * Buy goods from the world market.
     * @return int what it cost
     * @throws GameError not_for_sale, not_tradable, bad_count, stock_short, not_enough
     */
    public function buy(int $empireId, string $resource, int $n): int
    {
        $g = $this->good($resource);
        EmpireService::checkCount($n);
        $cost = 0;
        $this->empires->change($empireId, function (Empire $e) use ($resource, $n, $g, &$cost): void {
            $this->protection?->check('market', $e);
            $stock = $this->lockStock($e->roundId, $resource);
            if ($n > $stock) {
                throw new GameError('stock_short', ['item' => $resource, 'have' => $stock]);
            }
            $cost = $this->buyCost($g, $stock, $e->state->resources[$resource] ?? 0, $n,
                $this->ruleset->modifier($e->state, "price.$resource"));
            $e->state = Costs::receive(Costs::pay($e->state, [$this->money() => $cost]), [$resource => $n]);
            $this->db->execute('UPDATE world_market SET stock = stock - :n WHERE round_id = :r AND resource = :res',
                ['n' => $n, 'r' => $e->roundId, 'res' => $resource]);
        });
        return $cost;
    }

    /**
     * Sell goods to the world market.
     * @return int what it paid
     * @throws GameError not_for_sale, not_tradable, bad_count, market_full, not_enough
     */
    public function sell(int $empireId, string $resource, int $n): int
    {
        $g = $this->good($resource);
        if ($g['sell_share'] <= 0) {
            throw new GameError('not_for_sale', ['item' => $resource]);
        }
        EmpireService::checkCount($n);
        $pay = 0;
        $this->empires->change($empireId, function (Empire $e) use ($resource, $n, $g, &$pay): void {
            $stock = $this->lockStock($e->roundId, $resource);
            if ($stock + $n > $g['max_stock']) {
                throw new GameError('market_full', ['item' => $resource, 'max' => max(0, $g['max_stock'] - $stock)]);
            }
            $pay = $this->sellPay($g, $stock, $n);
            $e->state = Costs::receive(Costs::pay($e->state, [$resource => $n]), [$this->money() => $pay]);
            $this->db->execute('UPDATE world_market SET stock = stock + :n WHERE round_id = :r AND resource = :res',
                ['n' => $n, 'r' => $e->roundId, 'res' => $resource]);
        });
        return $pay;
    }

    /**
     * The hourly refill for every active round of this ruleset.
     * @return int goods refilled
     */
    public function refill(int $hours, int $now): int
    {
        $done = 0;
        foreach ($this->ruleset->worldMarket() as $resource => $g) {
            $add = (int)round($g['refill_per_day'] * $hours / 24);
            if ($add <= 0) {
                continue;
            }
            $done += $this->db->execute(
                "UPDATE world_market wm JOIN rounds r ON r.round_id = wm.round_id
                 SET wm.stock = LEAST(:max, wm.stock + :add), wm.updated_at = :now
                 WHERE wm.resource = :res AND r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :at AND wm.stock < :max2",
                ['max' => $g['max_stock'], 'add' => $add, 'now' => $now, 'res' => $resource,
                    'ruleset' => $this->ruleset->key(), 'max2' => $g['max_stock'], 'at' => $now]
            );
        }
        return $done;
    }

    // ------------------------------------------------------------------ player market

    /**
     * List goods for sale; they leave the seller now.
     * @return int the listing's id
     * @throws GameError no_trade, not_for_sale, not_tradable, bad_count, bad_price, listing_limit, not_enough
     */
    public function list(int $sellerId, string $resource, int $amount, int $price): int
    {
        $trade = $this->trade();
        $tradable = ($this->ruleset->units()[$resource]['trade'] ?? false) === true;
        if ((!isset($this->ruleset->resources()[$resource]) && !$tradable) || $resource === $this->money()) {
            throw new GameError('not_for_sale', ['item' => $resource]);
        }
        if (isset($this->ruleset->resources()[$resource]) && !self::tradable($this->ruleset, $resource)) {
            throw new GameError('not_tradable', ['item' => $resource]);
        }
        EmpireService::checkCount($amount);
        if ($price < 1 || $price > EmpireService::MAX_COUNT) {
            throw new GameError('bad_price');
        }
        $id = 0;
        $this->empires->change($sellerId, function (Empire $e) use ($resource, $amount, $price, $trade, &$id): void {
            $open = (int)$this->db->fetchValue('SELECT COUNT(*) FROM market_orders WHERE seller_id = :s AND closed_at IS NULL',
                ['s' => $e->id]);
            if ($open >= $trade['max_listings']) {
                throw new GameError('listing_limit', ['max' => $trade['max_listings']]);
            }
            $this->protection?->check('market', $e);
            $this->management?->charge($e, 'trade', false);
            $e->state = Costs::payGoods($e->state, [$resource => $amount], $this->ruleset->units());
            $now = $this->clock->now();
            $this->db->execute(
                'INSERT INTO market_orders (round_id, seller_id, resource, amount, price, listed_at, expires_at)
                 VALUES (:r, :s, :res, :amount, :price, :now, :until)',
                ['r' => $e->roundId, 's' => $e->id, 'res' => $resource, 'amount' => $amount, 'price' => $price,
                    'now' => $now, 'until' => $now + $trade['listing_hours'] * 3600]
            );
            $id = $this->db->lastInsertId();
        });
        return $id;
    }

    /**
     * Open listings in a round, cheapest first (of one resource, or all).
     * @return list<array{order_id:int, seller_id:int, seller:string, resource:string, amount:int, price:int, expires_at:int}>
     */
    public function listings(int $roundId, ?string $resource = null, int $limit = 100): array
    {
        $rows = $this->db->fetchAll(
            'SELECT o.*, e.name AS seller FROM market_orders o JOIN empires e ON e.empire_id = o.seller_id
             WHERE o.round_id = :r AND o.closed_at IS NULL AND o.expires_at > :now AND (:res1 IS NULL OR o.resource = :res2)
             ORDER BY o.resource, o.price, o.order_id LIMIT ' . max(1, min(500, $limit)),
            ['r' => $roundId, 'now' => $this->clock->now(), 'res1' => $resource, 'res2' => $resource]
        );
        return array_map(self::listing(...), $rows);
    }

    /**
     * The empire's own open listings, newest first.
     * @return list<array{order_id:int, seller_id:int, seller:string, resource:string, amount:int, price:int, expires_at:int}>
     */
    public function myListings(int $empireId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT o.*, e.name AS seller FROM market_orders o JOIN empires e ON e.empire_id = o.seller_id
             WHERE o.seller_id = :s AND o.closed_at IS NULL ORDER BY o.order_id DESC',
            ['s' => $empireId]
        );
        return array_map(self::listing(...), $rows);
    }

    /**
     * Buy all or part of a listing.
     * @return int what it cost
     * @throws GameError no_listing, own_listing, bad_count, listing_short, not_enough
     */
    public function buyListing(int $buyerId, int $orderId, int $amount): int
    {
        EmpireService::checkCount($amount);
        $sellerId = (int)$this->db->fetchValue('SELECT seller_id FROM market_orders WHERE order_id = :id', ['id' => $orderId]);
        if ($sellerId === 0) {
            throw new GameError('no_listing');
        }
        if ($sellerId === $buyerId) {
            throw new GameError('own_listing');
        }
        $fee = $this->trade()['fee'];
        $cost = 0;
        $this->empires->changeBoth($buyerId, $sellerId, function (Empire $b, Empire $s) use ($orderId, $amount, $fee, &$cost): void {
            $o = $this->db->fetchOne('SELECT * FROM market_orders WHERE order_id = :id FOR UPDATE', ['id' => $orderId]);
            if ($o === null || $o['closed_at'] !== null || (int)$o['expires_at'] <= $this->clock->now()
                || (int)$o['round_id'] !== $b->roundId) {
                throw new GameError('no_listing');
            }
            $left = (int)$o['amount'];
            if ($amount > $left) {
                throw new GameError('listing_short', ['amount' => $left]);
            }
            $resource = (string)$o['resource'];
            $cost = $amount * (int)$o['price'];
            $money = $this->money();
            $this->protection?->check('market', $b);
            $this->management?->charge($b, 'trade', false);
            $b->state = Costs::receiveGoods(Costs::pay($b->state, [$money => $cost]), [$resource => $amount], $this->ruleset->units());
            $earned = (int)floor($cost * (1 - $fee) + 1e-9);
            $s->state = Costs::receive($s->state, [$money => $earned]);
            $this->db->execute(
                'UPDATE market_orders SET amount = amount - :n, closed_at = IF(amount = 0, :now, NULL) WHERE order_id = :id',
                ['n' => $amount, 'now' => $this->clock->now(), 'id' => $orderId]
            );
            $this->news->post($s->roundId, $s->id, 'listing_sold',
                ['buyer' => $b->name, 'amount' => $amount, 'item' => $resource, 'money' => $earned], false, $s->name);
        });
        return $cost;
    }

    /**
     * Take a listing down; what is left goes back to the seller. Not with `trade.withdraw: false`.
     * @throws GameError no_listing, listing_fixed
     */
    public function cancel(int $sellerId, int $orderId): void
    {
        if (!$this->trade()['withdraw']) {
            throw new GameError('listing_fixed');
        }
        $this->empires->change($sellerId, function (Empire $s) use ($orderId): void {
            $o = $this->db->fetchOne('SELECT * FROM market_orders WHERE order_id = :id FOR UPDATE', ['id' => $orderId]);
            if ($o === null || $o['closed_at'] !== null || (int)$o['seller_id'] !== $s->id) {
                throw new GameError('no_listing');
            }
            $this->close($s, $o);
        });
    }

    /**
     * Close listings that ran out of time, giving the goods back, each in its own transaction. One failing doesn't
     * stop the others; the run then reports the failures.
     * @return int listings closed
     */
    public function expire(int $limit = self::BATCH): int
    {
        $due = $this->db->fetchAll(
            'SELECT order_id, seller_id FROM market_orders WHERE closed_at IS NULL AND expires_at <= :now
             ORDER BY expires_at, order_id LIMIT ' . max(1, min(1000, $limit)),
            ['now' => $this->clock->now()]
        );
        $done = 0;
        $failed = [];
        foreach ($due as $row) {
            try {
                $this->empires->change((int)$row['seller_id'], function (Empire $s) use ($row): void {
                    $o = $this->db->fetchOne('SELECT * FROM market_orders WHERE order_id = :id FOR UPDATE', ['id' => $row['order_id']]);
                    if ($o !== null && $o['closed_at'] === null) {
                        $this->close($s, $o);
                        $this->news->post($s->roundId, $s->id, 'listing_expired',
                            ['amount' => (int)$o['amount'], 'item' => (string)$o['resource']], false, $s->name);
                    }
                });
                $done++;
            } catch (\Throwable $ex) {
                $failed[] = "listing {$row['order_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('closed ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    /**
     * Inside the fall of a seller (Defeat): take all its open listings down, the goods back to it.
     * @return int listings closed
     */
    public function withdrawAll(Empire $s): int
    {
        $rows = $this->db->fetchAll('SELECT * FROM market_orders WHERE seller_id = :s AND closed_at IS NULL ORDER BY order_id FOR UPDATE',
            ['s' => $s->id]);
        foreach ($rows as $o) {
            $this->close($s, $o);
        }
        return count($rows);
    }

    /** @param array<string,mixed> $o a locked open listing of $s */
    private function close(Empire $s, array $o): void
    {
        $s->state = Costs::receiveGoods($s->state, [(string)$o['resource'] => (int)$o['amount']], $this->ruleset->units());
        $this->db->execute('UPDATE market_orders SET closed_at = :now WHERE order_id = :id',
            ['now' => $this->clock->now(), 'id' => $o['order_id']]);
    }

    /**
     * @param array<string,mixed> $r
     * @return array{order_id:int, seller_id:int, seller:string, resource:string, amount:int, price:int, expires_at:int}
     */
    private static function listing(array $r): array
    {
        return ['order_id' => (int)$r['order_id'], 'seller_id' => (int)$r['seller_id'], 'seller' => (string)$r['seller'],
            'resource' => (string)$r['resource'], 'amount' => (int)$r['amount'], 'price' => (int)$r['price'],
            'expires_at' => (int)$r['expires_at']];
    }

    private function lockStock(int $roundId, string $resource): int
    {
        return (int)$this->db->fetchValue('SELECT stock FROM world_market WHERE round_id = :r AND resource = :res FOR UPDATE',
            ['r' => $roundId, 'res' => $resource]);
    }

    /**
     * @return array{price:float, stock:int, max_stock:int, refill_per_day:int, scarcity:float, holdings:float, sell_share:float}
     * @throws GameError not_for_sale, not_tradable
     */
    private function good(string $resource): array
    {
        $good = $this->ruleset->worldMarket()[$resource] ?? throw new GameError('not_for_sale', ['item' => $resource]);
        if (!self::tradable($this->ruleset, $resource)) {
            throw new GameError('not_tradable', ['item' => $resource]);
        }
        return $good;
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

    private function money(): string
    {
        return (string)$this->ruleset->resourceWithRole('money');
    }
}

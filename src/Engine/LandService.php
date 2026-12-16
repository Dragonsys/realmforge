<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The shared land market (ruleset section land.market). One stock per round, refilled every hour by a timed task.
 *
 * - An acre costs price + price_per_acre x the acres the buyer already owns, so land gets dearer as an empire grows.
 * - An empire may buy at most max_per_turn acres for each turn it spends: the count starts again after its next turn.
 *   With window_minutes, the count starts again with each window of that many minutes instead (for turn models where
 *   turns are not the clock, such as ContinuousWithActions); Empire::$marketTurn then holds the window's number.
 * - A protected newcomer may buy up to starter_acres in all even when the stock is empty; those acres do not come
 *   out of the stock.
 *
 * Exploring, the other way to gain land, is a focus action that the ruleset's tick handles. Land of a type with
 * `release: true` may be given up for nothing (release()).
 */
final class LandService
{
    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private Protection $protection,
        private ?Clock $clock = null,
    ) {}

    /** A new round starts with the market's opening stock (called from Game::roundStarted()). */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $market = $this->ruleset->landMarket();
        if ($market !== null) {
            $db->execute('INSERT INTO land_market (round_id, stock, updated_at) VALUES (:id, :stock, :now)',
                ['id' => $roundId, 'stock' => (int)$market['stock'], 'now' => $now]);
        }
    }

    public function enabled(): bool
    {
        return $this->ruleset->landMarket() !== null;
    }

    /** Price of one acre for this empire, in the money resource. */
    public function price(Empire $e): int
    {
        $m = $this->market();
        return (int)ceil($m['price'] + $m['price_per_acre'] * $e->state->totalLand() - 1e-9);
    }

    /** Acres for sale in the round now. */
    public function stock(int $roundId): int
    {
        return (int)$this->db->fetchValue('SELECT stock FROM land_market WHERE round_id = :r', ['r' => $roundId]);
    }

    /** Acres this empire may still buy before its next turn (or before the window ends). */
    public function allowance(Empire $e): int
    {
        $bought = $e->marketTurn === $this->period($e) ? $e->marketBought : 0;
        return max(0, (int)$this->market()['max_per_turn'] - $bought);
    }

    /** When the allowance starts again, for a market with window_minutes; null when it follows turns. */
    public function resetsAt(): ?int
    {
        $window = $this->window();
        return $window === null ? null : (intdiv($this->now(), $window) + 1) * $window;
    }

    /** The span the allowance counts in: the window's number, or the empire's turns used. */
    private function period(Empire $e): int
    {
        $window = $this->window();
        return $window === null ? $e->turnsUsed : intdiv($this->now(), $window);
    }

    /** The window in seconds, or null. */
    private function window(): ?int
    {
        $minutes = $this->ruleset->landMarket()['window_minutes'] ?? null;
        return $minutes === null ? null : (int)$minutes * 60;
    }

    private function now(): int
    {
        return $this->clock?->now() ?? time();
    }

    /** Starter acres this empire may still buy outside the stock (0 once its protection is over). */
    public function starterLeft(Empire $e): int
    {
        return $this->protection->active($e) ? max(0, (int)$this->market()['starter_acres'] - $e->starterBought) : 0;
    }

    /**
     * Buy acres of one land type.
     * @throws GameError no_market, unknown, bad_count, market_limit, market_limit_window, market_empty, not_enough
     */
    public function buy(int $empireId, string $landType, int $acres): Empire
    {
        $this->market();
        if (!isset($this->ruleset->landTypes()[$landType])) {
            throw new GameError('unknown', ['item' => $landType]);
        }
        EmpireService::checkCount($acres);
        return $this->empires->change($empireId, function (Empire $e) use ($landType, $acres): void {
            $allowance = $this->allowance($e);
            if ($acres > $allowance) {
                $until = $this->resetsAt();
                throw $until === null ? new GameError('market_limit', ['acres' => $allowance])
                    : new GameError('market_limit_window', ['acres' => $allowance, 'until' => $until]);
            }
            $stock = (int)$this->db->fetchValue('SELECT stock FROM land_market WHERE round_id = :r FOR UPDATE', ['r' => $e->roundId]);
            $fromStock = min($acres, $stock);
            $starter = min($acres - $fromStock, $this->starterLeft($e));
            if ($fromStock + $starter < $acres) {
                throw new GameError('market_empty', ['acres' => $fromStock + $this->starterLeft($e)]);
            }
            $money = (string)$this->ruleset->resourceWithRole('money');
            $s = Costs::pay($e->state, [$money => $this->price($e) * $acres]);
            $e->state = $s->with(['land' => [$landType => ($s->land[$landType] ?? 0) + $acres] + $s->land]);
            $period = $this->period($e);
            $e->marketBought = ($e->marketTurn === $period ? $e->marketBought : 0) + $acres;
            $e->marketTurn = $period;
            $e->starterBought += $starter;
            if ($fromStock > 0) {
                $this->db->execute('UPDATE land_market SET stock = stock - :n WHERE round_id = :r', ['n' => $fromStock, 'r' => $e->roundId]);
            }
        });
    }

    /**
     * Give up acres of a land type that may be released, for nothing back.
     * @throws GameError unknown, not_releasable, bad_count, too_little_land
     */
    public function release(int $empireId, string $landType, int $acres): Empire
    {
        $def = $this->ruleset->landTypes()[$landType] ?? throw new GameError('unknown', ['item' => $landType]);
        if (!($def['release'] ?? false)) {
            throw new GameError('not_releasable', ['land_type' => $landType]);
        }
        EmpireService::checkCount($acres);
        return $this->empires->change($empireId, function (Empire $e) use ($landType, $acres): void {
            $have = $e->state->land[$landType] ?? 0;
            if ($have < $acres) {
                throw new GameError('too_little_land', ['land_type' => $landType, 'have' => $have]);
            }
            $land = $e->state->land;
            $land[$landType] = $have - $acres;
            $e->state = $e->state->with(['land' => array_filter($land)]);
        });
    }

    /** True when some land type may be released. */
    public function releasable(): bool
    {
        return array_filter($this->ruleset->landTypes(), static fn(array $t): bool => (bool)($t['release'] ?? false)) !== [];
    }

    /**
     * The hourly refill for every active round: refill_per_day / 24 acres an hour, up to max_stock.
     * @return int rounds refilled
     */
    public function refill(int $hours, int $now): int
    {
        $m = $this->ruleset->landMarket();
        if ($m === null) {
            return 0;
        }
        $acres = (int)round($m['refill_per_day'] * $hours / 24);
        return $this->db->execute(
            "UPDATE land_market lm JOIN rounds r ON r.round_id = lm.round_id
             SET lm.stock = LEAST(:max, lm.stock + :acres), lm.updated_at = :now
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :at",
            ['max' => (int)$m['max_stock'], 'acres' => $acres, 'now' => $now, 'ruleset' => $this->ruleset->key(), 'at' => $now]
        );
    }

    /** @return array<string,int|float> */
    private function market(): array
    {
        return $this->ruleset->landMarket() ?? throw new GameError('no_market');
    }
}

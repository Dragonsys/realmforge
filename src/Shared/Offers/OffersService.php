<?php

declare(strict_types=1);

namespace RealmForge\Shared\Offers;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Contracts\Wallet;
use RealmForge\Shared\Grant;

/**
 * The offers of a ruleset's `offers` section (OffersFeature), for any family through its Purse, Boons and Roster.
 *
 * **Posting.** An offer is posted by the daily run (each owner in play rolls each kind's `chance` once a UTC day,
 * recorded in offer_runs), by the family's own code through post() (the empire family's `ActionResult::offer()`), or
 * by the family's chooser (the ruleset hook `offersFor()`). post() keeps to the kind's `max_open`: an owner with that
 * many unexpired open offers of the kind is not offered another (it returns null). It snapshots the kind's price and
 * what it gives, so a later change to the ruleset never changes an offer already made. The check and the insert are
 * not locked against a second post for the same owner at the same moment, so two posts racing (the daily run and an
 * action) may leave one more open than `max_open`; each is still a whole offer of its own.
 *
 * **Taking.** accept() is one transaction: the owner is locked through Purse::change(), the offer must be the owner's,
 * still open and not past its time, the price is taken from its wallet, what it gives is granted (Grant: resources
 * into the wallet, an effect through Boons with the source `offer:<kind>`) and the offer is closed `taken`. A kind
 * with an `action` then has the family run it, with the offer's params, in the same transaction (no turns, no cost
 * but the price); anything that goes wrong, the action's refusal too, undoes the whole acceptance. decline() closes
 * an open offer `declined`.
 *
 * **Closing.** expire() closes the round's open offers that have run out, `expired`, and tells their owners; closeAll()
 * closes an owner's open offers (it fell), `expired` too, with no news.
 *
 * Rows: owner_offers and offer_runs. Lock order: the owner first (Purse::change), then the offer's row.
 * Hooks (core points): `offer.posted` and `offer.accepted`, fired inside the transaction.
 */
final class OffersService
{
    public const SOURCE = 'offer:';
    private const DAY = 86400;

    /**
     * @param array<string,array<string,mixed>> $kinds the ruleset's `offers` section
     * @param ?\Closure(Owner, string, array<string,mixed>):array<string,mixed> $action runs a ruleset action for an owner
     *     (key, params) inside the acceptance; null when the family has none
     * @param ?\Closure(int, list<Owner>, Random):list<array{owner:Owner, kind:string, params?:array<string,mixed>,
     *     price?:?array<string,int>, hours?:?int}> $chooser offers the family's own code wants made, once a day
     */
    public function __construct(
        private Database $db,
        private array $kinds,
        private Purse $purse,
        private Boons $boons,
        private Roster $roster,
        private NewsService $news,
        private Clock $clock,
        private Random $random,
        private ?Hooks $hooks = null,
        private ?\Closure $action = null,
        private ?\Closure $chooser = null,
    ) {}

    /** @return array<string,array<string,mixed>> */
    public function kinds(): array
    {
        return $this->kinds;
    }

    // ------------------------------------------------------------------ posting

    /**
     * Make an owner an offer of a kind.
     * @param array<string,mixed> $params for the kind's action (over the kind's own `params`)
     * @param ?array<string,int> $price instead of the kind's price
     * @param ?int $hours instead of the kind's `hours`
     * @return ?int the offer's id, or null when the owner is out of play or already has `max_open` of the kind open
     * @throws \LogicException for a kind the ruleset does not have, or a price with a resource the owners do not hold
     */
    public function post(Owner $owner, string $kind, array $params = [], ?array $price = null, ?int $hours = null): ?int
    {
        $def = $this->kinds[$kind] ?? throw new \LogicException("The ruleset has no offer kind '$kind'");
        $price ??= (array)($def['price'] ?? []);
        $problems = Grant::checkAmounts($price, 'price', $this->purse->resources());
        if ($problems !== [] || ($hours !== null && ($hours < 1 || $hours > OffersFeature::MAX_HOURS))) {
            throw new \LogicException("A bad offer of '$kind': " . ($problems[0] ?? 'hours must be 1 to ' . OffersFeature::MAX_HOURS));
        }
        if ($this->roster->state($owner) !== Roster::ACTIVE) {
            return null;
        }
        $now = $this->clock->now();
        $open = (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM owner_offers WHERE round_id = :r AND owner_key = :o AND kind = :k AND status = 'open' AND expires_at > :now",
            ['r' => $owner->roundId, 'o' => $owner->key(), 'k' => $kind, 'now' => $now]
        );
        if ($open >= (int)($def['max_open'] ?? 1)) {
            return null;
        }
        $until = $now + ($hours ?? (int)($def['hours'] ?? OffersFeature::DEFAULT_HOURS)) * 3600;
        $this->db->execute(
            "INSERT INTO owner_offers (round_id, owner_key, kind, params, price, gives, status, posted_at, expires_at)
             VALUES (:r, :o, :k, :params, :price, :gives, 'open', :now, :until)",
            ['r' => $owner->roundId, 'o' => $owner->key(), 'k' => $kind,
                'params' => self::json(array_replace((array)($def['params'] ?? []), $params)),
                'price' => self::json(array_map('intval', $price)),
                'gives' => self::json(Grant::clean(is_array($def['gives'] ?? null) ? $def['gives'] : [])),
                'now' => $now, 'until' => $until]
        );
        $id = $this->db->lastInsertId();
        $this->news->post($owner->roundId, $owner->id, 'offer_posted', ['offer' => $kind, 'until' => $until], false, $owner->name);
        $this->hooks?->fire('offer.posted', ['round_id' => $owner->roundId, 'owner' => $owner->key(), 'owner_kind' => $owner->kind,
            'owner_id' => $owner->id, 'offer_id' => $id, 'kind' => $kind, 'expires_at' => $until]);
        return $id;
    }

    /**
     * The round's daily run: every owner in play rolls each kind's `chance` (owners oldest first, kinds in the
     * ruleset's order, one roll of the engine's dice each unless the chance is 1), then the family's chooser adds
     * its own offers. It runs once a UTC day per round, however often it is called.
     * @return int offers posted (0 when today's run is already done)
     */
    public function run(int $roundId): int
    {
        $now = $this->clock->now();
        return $this->db->transaction(function () use ($roundId, $now): int {
            if ($this->db->execute('INSERT IGNORE INTO offer_runs (round_id, day) VALUES (:r, :d)',
                    ['r' => $roundId, 'd' => intdiv($now, self::DAY)]) === 0) {
                return 0;
            }
            $owners = $this->roster->inPlay($roundId);
            $posted = 0;
            foreach ($owners as $owner) {
                foreach ($this->kinds as $kind => $def) {
                    $chance = (float)($def['chance'] ?? 0);
                    if ($chance <= 0 || ($chance < 1 && $this->random->between(0, 1) >= $chance)) {
                        continue;
                    }
                    $posted += $this->post($owner, (string)$kind) === null ? 0 : 1;
                }
            }
            $inPlay = [];
            foreach ($owners as $o) {
                $inPlay[$o->key()] = true;
            }
            foreach ($this->chooser === null ? [] : ($this->chooser)($roundId, $owners, $this->random) as $item) {
                if (isset($inPlay[$item['owner']->key()])) {
                    $posted += $this->post($item['owner'], $item['kind'], $item['params'] ?? [], $item['price'] ?? null,
                        $item['hours'] ?? null) === null ? 0 : 1;
                }
            }
            return $posted;
        });
    }

    // ------------------------------------------------------------------ answering

    /**
     * Take an offer: pay its price, get what it gives, and run its action.
     * @return array{kind:string, paid:array<string,int>, gave:array<string,int>, effects:?array{modifiers:array<string,float>, hours:int},
     *     result:array<string,mixed>}
     * @throws GameError no_offer, offer_closed, offer_expired, not_enough (and what the offer's action refuses with)
     */
    public function accept(Owner $owner, int $offerId): array
    {
        return $this->db->transaction(function () use ($owner, $offerId): array {
            $row = null;
            $price = [];
            $gives = [];
            $this->purse->change($owner, function (Wallet $wallet) use ($owner, $offerId, &$row, &$price, &$gives): void {
                $row = $this->lock($owner, $offerId);
                if ($row['status'] !== 'open') {
                    throw new GameError('offer_closed');
                }
                $now = $this->clock->now();
                if ((int)$row['expires_at'] <= $now) {
                    throw new GameError('offer_expired');
                }
                $price = self::amounts((string)$row['price']);
                foreach ($price as $resource => $n) {
                    $wallet->take($resource, $n);
                }
                $gives = (array)json_decode((string)$row['gives'], true, 8, JSON_THROW_ON_ERROR);
                Grant::apply($owner, $wallet, $this->boons, self::SOURCE . $row['kind'], $gives, $now);
                $this->close($offerId, 'taken', $now);
            });
            $kind = (string)$row['kind'];
            $params = (array)json_decode((string)$row['params'], true, 8, JSON_THROW_ON_ERROR);
            $action = $this->kinds[$kind]['action'] ?? null;
            $result = [];
            if (is_string($action)) {
                $result = $this->action === null
                    ? throw new \LogicException("The offer kind '$kind' names an action, and the family cannot run one")
                    : ($this->action)($owner, $action, $params);
            }
            $out = ['kind' => $kind, 'paid' => $price, 'gave' => $gives['resources'] ?? [], 'effects' => $gives['effects'] ?? null,
                'result' => $result];
            $this->hooks?->fire('offer.accepted', ['round_id' => $owner->roundId, 'owner' => $owner->key(), 'owner_kind' => $owner->kind,
                'owner_id' => $owner->id, 'offer_id' => $offerId, 'kind' => $kind, 'paid' => $price,
                'gave' => $out['gave'], 'effects' => $out['effects']]);
            return $out;
        });
    }

    /**
     * Turn an offer down.
     * @throws GameError no_offer, offer_closed, offer_expired
     */
    public function decline(Owner $owner, int $offerId): void
    {
        $this->db->transaction(function () use ($owner, $offerId): void {
            $row = $this->lock($owner, $offerId);
            if ($row['status'] !== 'open') {
                throw new GameError('offer_closed');
            }
            $now = $this->clock->now();
            if ((int)$row['expires_at'] <= $now) {
                throw new GameError('offer_expired');
            }
            $this->close($offerId, 'declined', $now);
        });
    }

    /**
     * The owner's open offers that have not run out, soonest to close first.
     * @return list<array{offer_id:int, kind:string, params:array<string,mixed>, price:array<string,int>, gives:array<string,mixed>,
     *     posted_at:int, expires_at:int}>
     */
    public function open(Owner $owner): array
    {
        return array_map(static fn(array $r): array => ['offer_id' => (int)$r['offer_id'], 'kind' => (string)$r['kind'],
            'params' => (array)json_decode((string)$r['params'], true), 'price' => self::amounts((string)$r['price']),
            'gives' => (array)json_decode((string)$r['gives'], true),
            'posted_at' => (int)$r['posted_at'], 'expires_at' => (int)$r['expires_at']],
            $this->db->fetchAll(
                "SELECT offer_id, kind, params, price, gives, posted_at, expires_at FROM owner_offers
                 WHERE round_id = :r AND owner_key = :o AND status = 'open' AND expires_at > :now ORDER BY expires_at, offer_id",
                ['r' => $owner->roundId, 'o' => $owner->key(), 'now' => $this->clock->now()]
            ));
    }

    /** How many offers wait for the owner's answer (the tab's count). */
    public function waiting(Owner $owner): int
    {
        return (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM owner_offers WHERE round_id = :r AND owner_key = :o AND status = 'open' AND expires_at > :now",
            ['r' => $owner->roundId, 'o' => $owner->key(), 'now' => $this->clock->now()]
        );
    }

    // ------------------------------------------------------------------ closing

    /**
     * The hourly task: close the round's open offers that have run out and tell their owners, each in its own transaction.
     * @return int offers closed
     */
    public function expire(int $roundId, int $limit = 500): int
    {
        $due = $this->db->fetchAll(
            "SELECT offer_id, owner_key, kind FROM owner_offers WHERE round_id = :r AND status = 'open' AND expires_at <= :now
             ORDER BY expires_at, offer_id LIMIT " . max(1, min(1000, $limit)),
            ['r' => $roundId, 'now' => $this->clock->now()]
        );
        $done = 0;
        foreach ($due as $row) {
            $done += $this->db->transaction(function () use ($roundId, $row): int {
                if ($this->db->execute("UPDATE owner_offers SET status = 'expired', closed_at = :now WHERE offer_id = :id AND status = 'open'",
                        ['now' => $this->clock->now(), 'id' => $row['offer_id']]) === 0) {
                    return 0;
                }
                $this->news->post($roundId, (int)explode(':', (string)$row['owner_key'])[1], 'offer_expired',
                    ['offer' => (string)$row['kind']], false);
                return 1;
            });
        }
        return $done;
    }

    /**
     * Close all of an owner's open offers, as expired, without news: the owner fell (the empire family's Defeat).
     * @return int offers closed
     */
    public function closeAll(Owner $owner): int
    {
        return $this->db->execute(
            "UPDATE owner_offers SET status = 'expired', closed_at = :now WHERE round_id = :r AND owner_key = :o AND status = 'open'",
            ['now' => $this->clock->now(), 'r' => $owner->roundId, 'o' => $owner->key()]
        );
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The owner's offer, its row locked.
     * @return array<string,mixed>
     * @throws GameError no_offer
     */
    private function lock(Owner $owner, int $offerId): array
    {
        return $this->db->fetchOne(
            'SELECT * FROM owner_offers WHERE offer_id = :id AND round_id = :r AND owner_key = :o FOR UPDATE',
            ['id' => $offerId, 'r' => $owner->roundId, 'o' => $owner->key()]
        ) ?? throw new GameError('no_offer');
    }

    private function close(int $offerId, string $status, int $now): void
    {
        $this->db->execute('UPDATE owner_offers SET status = :s, closed_at = :now WHERE offer_id = :id',
            ['s' => $status, 'now' => $now, 'id' => $offerId]);
    }

    /** @return array<string,int> */
    private static function amounts(string $json): array
    {
        return array_map('intval', (array)json_decode($json, true, 4, JSON_THROW_ON_ERROR));
    }

    /** @param array<mixed> $data */
    private static function json(array $data): string
    {
        return (string)json_encode($data === [] ? new \stdClass() : $data, JSON_THROW_ON_ERROR);
    }
}

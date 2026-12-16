<?php

declare(strict_types=1);

namespace RealmForge\Shared\Events;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Ranked;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Contracts\Strike;
use RealmForge\Shared\Contracts\Wallet;
use RealmForge\Shared\Grant;
use RealmForge\Shared\Offers\OffersService;

/**
 * The round-wide events of a ruleset's `events` section (EventsFeature), for any family through its Purse, Boons,
 * Roster, Ranked and Strike.
 *
 * **The year.** The round's day number comes from Roster::day() (UTC days, or in-game days in a game with a calendar).
 * A game year is `year_days` days long: year 1 is days 1 to `year_days`, year 2 the next `year_days`, and so on.
 *
 * **The draw.** The first run in a year draws that year's events, `per_year` of them (slots 1, 2, ...), once: each
 * slot takes one event by weight and a due day anywhere in the year, two rolls of the engine's dice each, the event
 * first. An event is not drawn twice in a year while the list has others (when every event has been drawn the list
 * starts over). The rows are the record, so a second run, or a second process, draws nothing. A year nobody ran in
 * is not drawn afterwards.
 *
 * **The strike.** A run strikes the events that are due (their day has come) and have not struck yet, oldest due day
 * first, each once: the row is claimed first (`struck_at`), so a repeat or a crash never strikes it twice. The owners it
 * hits are the ones in scope. Each owner is changed in a transaction of its own (the owner is locked through
 * Purse::change(), so an action is never half-applied): a number or a percent of a resource is given or taken (a take
 * stops at what the owner holds; a resource kept off the market may be given or taken), the timed effect is granted
 * through Boons with the source `event:<key>`, an offer is posted if the event names one, and the owner gets a private
 * news item `round_event_hit` (a notice in the empire family). An event with `hook: true` is then handed to the family's
 * Strike for its ruleset to apply. A public news item `round_event` tells the round, and the row keeps how many owners
 * were hit. An owner that cannot be changed is skipped and the rest are still hit; the first failure is thrown after.
 *
 * **Scopes.** `all` is every owner in play. `share` draws that share of them at random (rounded, at least one; one
 * roll each). `top` and `bottom` take the first or last N through Ranked::standings() by the scope's `by` (default
 * `score`), owners in play only.
 *
 * Table: round_events. Nothing here runs more than once a day for anyone: the task may be called as often as you like.
 */
final class EventsService
{
    public const SOURCE = 'event:';

    private int $yearDays;
    private int $perYear;
    /** @var array<string,array<string,mixed>> */
    private array $events;

    /**
     * @param array<string,mixed> $section the ruleset's `events` section
     */
    public function __construct(
        private Database $db,
        array $section,
        private Purse $purse,
        private Boons $boons,
        private Roster $roster,
        private Ranked $ranked,
        private Strike $strike,
        private NewsService $news,
        private Clock $clock,
        private Random $random,
        private ?OffersService $offers = null,
    ) {
        $this->yearDays = (int)($section['year_days'] ?? EventsFeature::DEFAULT_YEAR_DAYS);
        $this->perYear = (int)($section['per_year'] ?? 1);
        $this->events = (array)($section['list'] ?? []);
    }

    public function yearDays(): int
    {
        return $this->yearDays;
    }

    public function perYear(): int
    {
        return $this->perYear;
    }

    /** @return list<string> the keys of the events the ruleset lists */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->events));
    }

    /** The game year a round day falls in (1 on the first). */
    public function yearOf(int $day): int
    {
        return intdiv(max(1, $day) - 1, $this->yearDays) + 1;
    }

    // ------------------------------------------------------------------ the run

    /**
     * Draw the current year's events if they are not drawn, and strike the ones that are due.
     * @return array{drawn:int, struck:int} events drawn, and events struck
     */
    public function run(int $roundId): array
    {
        $day = $this->roster->day($roundId);
        return ['drawn' => $this->draw($roundId, $this->yearOf($day)), 'struck' => $this->strikeDue($roundId, $day)];
    }

    /**
     * Draw a game year's events, once.
     * @return int events drawn (0 when the year was drawn before)
     */
    public function draw(int $roundId, int $year): int
    {
        if ($this->events === []) {
            return 0;
        }
        return $this->db->transaction(function () use ($roundId, $year): int {
            // one draw at a time per round: lock the round's row, then look again
            $this->db->fetchValue('SELECT round_id FROM rounds WHERE round_id = :r FOR UPDATE', ['r' => $roundId]);
            if ((int)$this->db->fetchValue('SELECT COUNT(*) FROM round_events WHERE round_id = :r AND year = :y',
                    ['r' => $roundId, 'y' => $year]) > 0) {
                return 0;
            }
            $first = ($year - 1) * $this->yearDays + 1;
            $pool = [];
            $drawn = 0;
            for ($slot = 1; $slot <= $this->perYear; $slot++) {
                $pool = $pool === [] ? $this->events : $pool;
                $key = $this->pick($pool);
                unset($pool[$key]);
                $due = $first + min($this->yearDays - 1, (int)floor($this->random->between(0, $this->yearDays)));
                $drawn += $this->db->execute(
                    'INSERT IGNORE INTO round_events (round_id, year, slot, event_key, due_day) VALUES (:r, :y, :s, :k, :d)',
                    ['r' => $roundId, 'y' => $year, 's' => $slot, 'k' => $key, 'd' => $due]
                );
            }
            return $drawn;
        });
    }

    /**
     * One event of a pool by weight.
     * @param array<string,array<string,mixed>> $pool
     */
    private function pick(array $pool): string
    {
        $total = 0;
        foreach ($pool as $def) {
            $total += max(1, (int)($def['weight'] ?? 1));
        }
        $roll = $this->random->between(0, $total);
        $key = (string)array_key_first($pool);
        $at = 0;
        foreach ($pool as $k => $def) {
            $at += max(1, (int)($def['weight'] ?? 1));
            $key = (string)$k;
            if ($roll < $at) {
                break;
            }
        }
        return $key;
    }

    /**
     * Strike the events that are due on a round day and have not struck.
     * @return int events struck
     */
    public function strikeDue(int $roundId, int $day, int $limit = 20): int
    {
        $due = $this->db->fetchAll(
            'SELECT year, slot, event_key FROM round_events WHERE round_id = :r AND struck_at IS NULL AND due_day <= :d
             ORDER BY due_day, year, slot LIMIT ' . max(1, min(100, $limit)),
            ['r' => $roundId, 'd' => $day]
        );
        $struck = 0;
        $failed = null;
        foreach ($due as $row) {
            try {
                $struck += $this->strikeOne($roundId, (int)$row['year'], (int)$row['slot'], (string)$row['event_key']) ? 1 : 0;
            } catch (\Throwable $ex) {
                $failed ??= $ex;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
        return $struck;
    }

    /** @return bool whether this call struck it (false when it had struck, or the ruleset no longer has the event) */
    private function strikeOne(int $roundId, int $year, int $slot, string $key): bool
    {
        $claimed = $this->db->execute(
            'UPDATE round_events SET struck_at = :now WHERE round_id = :r AND year = :y AND slot = :s AND struck_at IS NULL',
            ['now' => $this->clock->now(), 'r' => $roundId, 'y' => $year, 's' => $slot]
        );
        $def = $this->events[$key] ?? null;
        if ($claimed === 0 || !is_array($def)) {
            return false;
        }
        $owners = $this->inScope($roundId, EventsFeature::scope($def['scope'] ?? 'all'));
        $builtIn = ($def['resources'] ?? []) !== [] || isset($def['effects']) || isset($def['offer']);
        $failed = null;
        $hit = 0;
        foreach ($builtIn ? $owners : [] as $owner) {
            try {
                $this->db->transaction(fn() => $this->hit($owner, $key, $def));
                $hit++;
            } catch (\Throwable $ex) {
                $failed ??= $ex;
            }
        }
        if (($def['hook'] ?? false) === true && $owners !== []) {
            try {
                $changed = $this->strike->strike($roundId, $key, $owners, $this->random);
                $hit = $builtIn ? $hit : $changed;
            } catch (\Throwable $ex) {
                $failed ??= $ex;
            }
        }
        $this->db->transaction(function () use ($roundId, $year, $slot, $key, $hit): void {
            $this->db->execute('UPDATE round_events SET hit = :n WHERE round_id = :r AND year = :y AND slot = :s',
                ['n' => $hit, 'r' => $roundId, 'y' => $year, 's' => $slot]);
            $this->news->post($roundId, null, 'round_event', ['event' => $key, 'headline' => $key, 'hit' => $hit], true);
        });
        if ($failed !== null) {
            throw $failed;
        }
        return true;
    }

    /**
     * What one owner gets, in the owner's own transaction.
     * @param array<string,mixed> $def
     */
    private function hit(Owner $owner, string $key, array $def): void
    {
        $now = $this->clock->now();
        $effects = Grant::clean(['effects' => $def['effects'] ?? null])['effects'] ?? null;
        $moved = $this->purse->change($owner, function (Wallet $wallet) use ($owner, $key, $def, $effects, $now): array {
            $gave = [];
            $took = [];
            foreach ((array)($def['resources'] ?? []) as $resource => $amount) {
                $have = $wallet->amount((string)$resource);
                $delta = is_array($amount)
                    ? (int)(($amount['percent'] <=> 0) * floor($have * abs((float)$amount['percent']) / 100 + 1e-9))
                    : (int)$amount;
                if ($delta > 0) {
                    $wallet->add((string)$resource, $delta);
                    $gave[(string)$resource] = $delta;
                } elseif ($delta < 0 && $have > 0) {
                    $wallet->take((string)$resource, min($have, -$delta));
                    $took[(string)$resource] = min($have, -$delta);
                }
            }
            if ($effects !== null) {
                Grant::apply($owner, $wallet, $this->boons, self::SOURCE . $key, ['effects' => $effects], $now);
            }
            return ['gave' => $gave, 'took' => $took];
        });
        $offered = isset($def['offer']) && $this->offers !== null ? $this->offers->post($owner, (string)$def['offer']) !== null : false;
        $params = ['event' => $key, 'outcome' => $key, 'gave' => $moved['gave'], 'took' => $moved['took']];
        if ($effects !== null) {
            $params['effects'] = array_keys($effects['modifiers']);
            $params['hours'] = $effects['hours'];
        }
        if ($offered) {
            $params['offer'] = (string)$def['offer'];
        }
        $this->news->post($owner->roundId, $owner->id, 'round_event_hit', $params, false, $owner->name);
    }

    // ------------------------------------------------------------------ scopes

    /**
     * The owners an event hits.
     * @param array{kind:string, share:float, count:int, by:string} $scope
     * @return list<Owner>
     */
    private function inScope(int $roundId, array $scope): array
    {
        $inPlay = $this->roster->inPlay($roundId);
        if ($scope['kind'] === 'all' || $inPlay === []) {
            return $inPlay;
        }
        if ($scope['kind'] === 'share') {
            $want = max(1, min(count($inPlay), (int)round(count($inPlay) * $scope['share'])));
            $chosen = [];
            $left = $inPlay;
            while (count($chosen) < $want) {
                $i = min(count($left) - 1, (int)floor($this->random->between(0, 1) * count($left)));
                $chosen[] = $left[$i];
                array_splice($left, $i, 1);
            }
            return $chosen;
        }
        $allowed = [];
        foreach ($inPlay as $o) {
            $allowed[$o->key()] = true;
        }
        return array_values(array_filter($this->ranked->standings($roundId, $scope['by'], $scope['count'], $scope['kind'] === 'bottom'),
            static fn(Owner $o): bool => isset($allowed[$o->key()])));
    }

    // ------------------------------------------------------------------ reading

    /**
     * The events that have struck in a round, newest first.
     * @return list<array{year:int, slot:int, event:string, day:int, struck_at:int, hit:int}>
     */
    public function past(int $roundId, int $limit = 20): array
    {
        return array_map(static fn(array $r): array => ['year' => (int)$r['year'], 'slot' => (int)$r['slot'], 'event' => (string)$r['event_key'],
            'day' => (int)$r['due_day'], 'struck_at' => (int)$r['struck_at'], 'hit' => (int)$r['hit']],
            $this->db->fetchAll(
                'SELECT year, slot, event_key, due_day, struck_at, hit FROM round_events WHERE round_id = :r AND struck_at IS NOT NULL
                 ORDER BY struck_at DESC, year DESC, slot DESC LIMIT ' . max(1, min(200, $limit)),
                ['r' => $roundId]
            ));
    }
}

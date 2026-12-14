<?php

declare(strict_types=1);

namespace RealmForge\Shared\Titles;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\NewsService;
use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Ranked;

/**
 * The daily titles of a ruleset's `daily_titles` section (TitlesFeature). The daily run gives each title to the
 * leader of its category when it has at least `min` (1 by default), or to nobody; moves the title's modifiers
 * (source `title:<key>`) from the last holder; and adds a day and the title's `points` (1 by default) to the holder's
 * tally. It runs once a UTC day per round, however often it is called. Holders are in title_holders, tallies in
 * title_tally and the days run in title_runs.
 */
final class TitlesService
{
    public const SOURCE = 'title:';

    /** How long a holder's modifiers last: two days, so a late run never leaves a gap, and they lapse if runs stop. */
    private const HOLD = 2 * 86400;

    /** @param array<string,array{category:string, min?:int, points?:int, modifiers?:array<string,int|float>}> $titles */
    public function __construct(
        private Database $db,
        private array $titles,
        private Ranked $ranked,
        private Boons $boons,
        private NewsService $news,
        private Clock $clock,
    ) {}

    /** @return array<string,array{category:string, min?:int, points?:int, modifiers?:array<string,int|float>}> */
    public function titles(): array
    {
        return $this->titles;
    }

    /**
     * The day's run for a round: hand out every title. Returns the titles that changed hands (0 when today's run is
     * already done).
     */
    public function run(int $roundId): int
    {
        $now = $this->clock->now();
        return $this->db->transaction(function (Database $db) use ($roundId, $now): int {
            if ($db->execute('INSERT IGNORE INTO title_runs (round_id, day) VALUES (:r, :d)',
                    ['r' => $roundId, 'd' => intdiv($now, 86400)]) === 0) {
                return 0;
            }
            $changed = 0;
            foreach ($this->titles as $key => $def) {
                $changed += $this->award($roundId, (string)$key, $def, $now) ? 1 : 0;
            }
            return $changed;
        });
    }

    /**
     * The round's titles in the ruleset's order, each with its holder (null when nobody holds it), the Unix time it
     * took the title, and the days and points the holder has from it this round.
     * @return list<array{title:string, owner:?string, name:?string, id:?int, since:?int, days:int, points:int}>
     */
    public function holders(int $roundId): array
    {
        $held = [];
        foreach ($this->db->fetchAll(
            'SELECT h.title_key, h.owner_key, h.owner_name, h.since, t.days, t.points FROM title_holders h
             LEFT JOIN title_tally t ON t.round_id = h.round_id AND t.title_key = h.title_key AND t.owner_key = h.owner_key
             WHERE h.round_id = :r', ['r' => $roundId]) as $row) {
            $held[(string)$row['title_key']] = $row;
        }
        $out = [];
        foreach (array_keys($this->titles) as $key) {
            $row = $held[$key] ?? null;
            $owner = $row === null || $row['owner_key'] === null ? null : (string)$row['owner_key'];
            $out[] = ['title' => (string)$key, 'owner' => $owner, 'name' => $owner === null ? null : (string)$row['owner_name'],
                'id' => $owner === null ? null : (int)explode(':', $owner)[1],
                'since' => $owner === null ? null : (int)$row['since'],
                'days' => (int)($row['days'] ?? 0), 'points' => (int)($row['points'] ?? 0)];
        }
        return $out;
    }

    /**
     * Everyone who held a title this round, most days first (then most points, then the owner key), up to $limit.
     * @return list<array{owner:string, name:string, id:int, days:int, points:int}>
     */
    public function tally(int $roundId, string $title, int $limit = 10): array
    {
        return array_map(static fn(array $r): array => ['owner' => (string)$r['owner_key'], 'name' => (string)$r['owner_name'],
            'id' => (int)explode(':', (string)$r['owner_key'])[1], 'days' => (int)$r['days'], 'points' => (int)$r['points']],
            $this->db->fetchAll(
                'SELECT owner_key, owner_name, days, points FROM title_tally WHERE round_id = :r AND title_key = :t
                 ORDER BY days DESC, points DESC, owner_key LIMIT ' . max(1, min(1000, $limit)),
                ['r' => $roundId, 't' => $title]
            ));
    }

    /** @return array<string,int> owner key => title points this round, most first */
    public function points(int $roundId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT owner_key, SUM(points) AS points FROM title_tally WHERE round_id = :r GROUP BY owner_key
             ORDER BY points DESC, owner_key', ['r' => $roundId]) as $row) {
            $out[(string)$row['owner_key']] = (int)$row['points'];
        }
        return $out;
    }

    /**
     * Hand out one title.
     * @param array{category:string, min?:int, points?:int, modifiers?:array<string,int|float>} $def
     * @return bool whether it changed hands
     */
    private function award(int $roundId, string $key, array $def, int $now): bool
    {
        $lead = $this->ranked->leader($roundId, $def['category']);
        $winner = $lead !== null && $lead['value'] >= ($def['min'] ?? 1) ? $lead['owner'] : null;
        $row = $this->db->fetchOne('SELECT owner_key, since FROM title_holders WHERE round_id = :r AND title_key = :t FOR UPDATE',
            ['r' => $roundId, 't' => $key]);
        $was = $row === null || $row['owner_key'] === null ? null : (string)$row['owner_key'];
        $source = self::SOURCE . $key;
        if ($was !== null && $was !== $winner?->key()) {
            $this->boons->revoke(self::ownerOf($was, $roundId), $source);
        }
        $modifiers = array_map('floatval', $def['modifiers'] ?? []);
        if ($winner !== null && $modifiers !== []) {
            $this->boons->grant($winner, $source, $modifiers, $now + self::HOLD);
        }
        $changed = $was !== $winner?->key();
        $since = $changed ? ($winner === null ? null : $now) : ($row === null || $row['since'] === null ? null : (int)$row['since']);
        $this->db->execute(
            'INSERT INTO title_holders (round_id, title_key, owner_key, owner_name, since) VALUES (:r, :t, :o, :n, :s)
             ON DUPLICATE KEY UPDATE owner_key = :o2, owner_name = :n2, since = :s2',
            ['r' => $roundId, 't' => $key, 'o' => $winner?->key(), 'n' => $winner?->name, 's' => $since,
                'o2' => $winner?->key(), 'n2' => $winner?->name, 's2' => $since]
        );
        if ($winner !== null) {
            $points = (int)($def['points'] ?? 1);
            $this->db->execute(
                'INSERT INTO title_tally (round_id, title_key, owner_key, owner_name, days, points) VALUES (:r, :t, :o, :n, 1, :p)
                 ON DUPLICATE KEY UPDATE days = days + 1, points = points + :p2, owner_name = :n2',
                ['r' => $roundId, 't' => $key, 'o' => $winner->key(), 'n' => $winner->name, 'p' => $points, 'p2' => $points,
                    'n2' => $winner->name]
            );
        }
        if ($changed) {
            if ($winner !== null) {
                $this->news->post($roundId, $winner->id, 'title_won', ['empire' => $winner->name, 'title' => $key], true, $winner->name);
            } else {
                $this->news->post($roundId, null, 'title_vacant', ['title' => $key], true);
            }
        }
        return $changed;
    }

    /** The owner an owner key names ("empire:12"). */
    private static function ownerOf(string $key, int $roundId): Owner
    {
        [$kind, $id] = explode(':', $key, 2);
        return new Owner($kind, (int)$id, $roundId);
    }
}

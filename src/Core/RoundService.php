<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Rounds: a game from start to end, the same for every family. At most one is active.
 *
 * - **Start:** the admin panel starts a round, or startDue() starts the next one on its own (rounds.auto_start) once
 *   rounds.pause_hours have passed since the last one ended. The family sets up its own tables in its RoundHooks.
 * - **End:** endDue() ends rounds whose time is up, and the admin can end one early. Ending stores the final
 *   standings (the archive) and the Hall of Fame from the family's hooks, clears the round's play data, and posts
 *   the news, all in one transaction. The round's row, results, Hall of Fame and news stay.
 */
final class RoundService
{
    /**
     * @param array<string,mixed> $settings the server's rounds section: auto_start, pause_hours, days, name ({n} is the
     *     round's number)
     */
    public function __construct(
        private Database $db,
        private string $ruleset,
        private Clock $clock,
        private ?RoundHooks $hooks = null,
        private ?NewsService $news = null,
        private array $settings = [],
        private ?Hooks $moduleHooks = null,
    ) {}

    /** @return array{round_id:int, name:string, ruleset:string, starts_at:int, ends_at:int}|null the active round */
    public function current(): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT round_id, name, ruleset, starts_at, ends_at FROM rounds
             WHERE status = 'active' AND ruleset = :ruleset ORDER BY round_id DESC LIMIT 1",
            ['ruleset' => $this->ruleset]
        );
        if ($row === null) {
            return null;
        }
        return ['round_id' => (int)$row['round_id'], 'name' => (string)$row['name'], 'ruleset' => (string)$row['ruleset'],
            'starts_at' => (int)$row['starts_at'], 'ends_at' => (int)$row['ends_at']];
    }

    /** True while the round is open for play: started and not yet over. */
    public function isOpen(array $round): bool
    {
        $now = $this->clock->now();
        return $round['starts_at'] <= $now && $now < $round['ends_at'];
    }

    /**
     * Start a round now, lasting $days days, and let the family set it up.
     * @throws GameError round_active, bad_round_name, bad_round_length
     */
    public function start(string $name, int $days): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new GameError('bad_round_name');
        }
        if ($days < 1 || $days > 365) {
            throw new GameError('bad_round_length');
        }
        return $this->db->transaction(function (Database $db) use ($name, $days): int {
            if ($db->fetchValue("SELECT round_id FROM rounds WHERE status = 'active' FOR UPDATE") !== null) {
                throw new GameError('round_active');
            }
            $now = $this->clock->now();
            $db->execute(
                "INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES (:name, :ruleset, 'active', :now, :ends, '{}')",
                ['name' => $name, 'ruleset' => $this->ruleset, 'now' => $now, 'ends' => $now + $days * 86400]
            );
            $id = $db->lastInsertId();
            $this->hooks?->roundStarted($db, $id, $now);
            return $id;
        });
    }

    /**
     * End an active round now: store its standings and Hall of Fame, clear its play data and post the news.
     * @return bool false when the round is not active (already ended, or unknown)
     */
    public function end(int $roundId): bool
    {
        return $this->db->transaction(function (Database $db) use ($roundId): bool {
            $round = $db->fetchOne("SELECT name FROM rounds WHERE round_id = :id AND status = 'active' FOR UPDATE", ['id' => $roundId]);
            if ($round === null) {
                return false;
            }
            $standings = $this->hooks?->finalStandings($db, $roundId) ?? [];
            foreach ($standings as $i => $s) {
                $db->execute(
                    'INSERT INTO round_results (round_id, `rank`, subject_id, name, player, score, details)
                     VALUES (:r, :rank, :subject, :name, :player, :score, :details)',
                    ['r' => $roundId, 'rank' => $i + 1, 'subject' => $s['subject_id'], 'name' => $s['name'],
                        'player' => $s['player'], 'score' => $s['score'], 'details' => self::json($s['details'])]
                );
            }
            $ranks = [];
            foreach ($this->hooks?->hallOfFame($db, $roundId) ?? [] as $h) {
                $ranks[$h['category']] = ($ranks[$h['category']] ?? 0) + 1;
                $db->execute(
                    'INSERT INTO hall_of_fame (round_id, category, `rank`, name, player, value, details)
                     VALUES (:r, :category, :rank, :name, :player, :value, :details)',
                    ['r' => $roundId, 'category' => $h['category'], 'rank' => $ranks[$h['category']], 'name' => $h['name'],
                        'player' => $h['player'], 'value' => $h['value'], 'details' => self::json($h['details'])]
                );
            }
            $this->hooks?->roundPurge($db, $roundId);
            $now = $this->clock->now();
            $db->execute("UPDATE rounds SET status = 'ended', ended_at = :now WHERE round_id = :id", ['now' => $now, 'id' => $roundId]);
            $this->news?->post($roundId, null, 'round_ended',
                ['round' => (string)$round['name'], 'winner' => $standings[0]['name'] ?? ''], true);
            $this->moduleHooks?->fire('round.ended', ['round_id' => $roundId, 'name' => (string)$round['name'],
                'winner' => $standings[0]['name'] ?? null]);
            return true;
        });
    }

    /** End this ruleset's active rounds whose time is up. @return int rounds ended */
    public function endDue(): int
    {
        $ended = 0;
        foreach ($this->db->fetchAll(
            "SELECT round_id FROM rounds WHERE status = 'active' AND ruleset = :ruleset AND ends_at <= :now",
            ['ruleset' => $this->ruleset, 'now' => $this->clock->now()]
        ) as $row) {
            $ended += $this->end((int)$row['round_id']) ? 1 : 0;
        }
        return $ended;
    }

    /**
     * With rounds.auto_start, start the next round once rounds.pause_hours have passed since the last one of this
     * ruleset ended. The first round is always started by hand.
     * @return int|null the new round's id
     */
    public function startDue(): ?int
    {
        if (!($this->settings['auto_start'] ?? false)) {
            return null;
        }
        $last = $this->db->fetchOne(
            "SELECT ended_at, (SELECT COUNT(*) FROM rounds WHERE ruleset = :r2) AS played FROM rounds
             WHERE ruleset = :ruleset AND status = 'ended' ORDER BY ended_at DESC LIMIT 1",
            ['ruleset' => $this->ruleset, 'r2' => $this->ruleset]
        );
        if ($last === null || $this->db->fetchValue("SELECT 1 FROM rounds WHERE status = 'active'") !== null
            || (int)$last['ended_at'] + (int)($this->settings['pause_hours'] ?? 24) * 3600 > $this->clock->now()) {
            return null;
        }
        $name = str_replace('{n}', (string)((int)$last['played'] + 1), (string)($this->settings['name'] ?? 'Round {n}'));
        return $this->start($name, (int)($this->settings['days'] ?? 42));
    }

    /** The ruleset this server's rounds are started with. */
    public function ruleset(): string
    {
        return $this->ruleset;
    }

    /**
     * The ended rounds, latest first, of this ruleset and of any the server ran before a switch (each names its own).
     * @return list<array{round_id:int, name:string, ruleset:string, starts_at:int, ended_at:int}>
     */
    public function past(int $limit = 50): array
    {
        return array_map(static fn(array $r): array => ['round_id' => (int)$r['round_id'], 'name' => (string)$r['name'],
            'ruleset' => (string)$r['ruleset'], 'starts_at' => (int)$r['starts_at'], 'ended_at' => (int)$r['ended_at']],
            $this->db->fetchAll(
                "SELECT round_id, name, ruleset, starts_at, ended_at FROM rounds WHERE status = 'ended'
                 ORDER BY ended_at DESC, round_id DESC LIMIT " . max(1, min(500, $limit))
            ));
    }

    /**
     * An ended round's final standings, best first.
     * @return list<array{rank:int, subject_id:int, name:string, player:?string, score:int, details:array<string,mixed>}>
     */
    public function results(int $roundId, int $limit = 100): array
    {
        return array_map(static fn(array $r): array => ['rank' => (int)$r['rank'], 'subject_id' => (int)$r['subject_id'],
            'name' => (string)$r['name'], 'player' => $r['player'] === null ? null : (string)$r['player'],
            'score' => (int)$r['score'], 'details' => (array)json_decode((string)$r['details'], true)],
            $this->db->fetchAll(
                'SELECT * FROM round_results WHERE round_id = :r ORDER BY `rank` LIMIT ' . max(1, min(1000, $limit)),
                ['r' => $roundId]
            ));
    }

    /**
     * An ended round's Hall of Fame by category, each best first.
     * @return array<string,list<array{rank:int, name:string, player:?string, value:int, details:array<string,mixed>}>>
     */
    public function hallOfFame(int $roundId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT * FROM hall_of_fame WHERE round_id = :r ORDER BY category, `rank`', ['r' => $roundId]) as $r) {
            $out[(string)$r['category']][] = ['rank' => (int)$r['rank'], 'name' => (string)$r['name'],
                'player' => $r['player'] === null ? null : (string)$r['player'], 'value' => (int)$r['value'],
                'details' => (array)json_decode((string)$r['details'], true)];
        }
        return $out;
    }

    /** @param array<string,mixed> $value */
    private static function json(array $value): string
    {
        return (string)json_encode((object)$value, JSON_THROW_ON_ERROR);
    }
}

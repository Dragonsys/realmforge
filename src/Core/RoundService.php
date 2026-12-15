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
 * - **Ended from play:** a player's action, a fall that leaves too few, or a goal closes a round at once with close():
 *   it sets ends_at to now inside the transaction that did it, with the reason and the declared winner, and the caller
 *   runs endDue() after the commit (ending clears the play data, so it cannot run inside an action's transaction). The
 *   first close wins; the scheduler's `rounds` task is the backstop. end() puts a declared winner first in the
 *   standings, records the reason, adds a Hall of Fame entry in the category `winner` and posts the news, which the
 *   family turns into a notice for every player (the news.posted hook, while the round's players still exist).
 * - **A set end day:** a ruleset's round.ends_on_day gives the round's end as a date instead of a number of days
 *   (plannedEnd()).
 * - **Modifiers:** a round starts with a choice of the ruleset's round modifiers, from the admin or from the
 *   rounds.modifiers setting for rounds that start on their own; they are stored in `rounds.settings` and fixed for the
 *   round's length. The family reads them (activeSettings()) before it builds the game.
 */
final class RoundService
{
    /** The reason a round that ran out of time ends with, and the one the admin's End button gives. */
    public const REASON_TIME = 'time';
    public const REASON_ADMIN = 'admin';

    /**
     * @param array<string,mixed> $settings the server's rounds section: auto_start, pause_hours, days, name ({n} is the
     *     round's number), modifiers (the round modifiers of rounds that start on their own: keys, in a list or split by
     *     commas)
     * @param ?\Closure $endsAt the ruleset's set end day: a start time in, the end time out (null: the length is given)
     */
    public function __construct(
        private Database $db,
        private string $ruleset,
        private Clock $clock,
        private ?RoundHooks $hooks = null,
        private ?NewsService $news = null,
        private array $settings = [],
        private ?Hooks $moduleHooks = null,
        private ?\Closure $endsAt = null,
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

    /**
     * One round's row, active or ended, or null when there is none: what the Round settings page shows of it.
     * `ended_at` is null while it is active, `end_reason` null until something ends it (the admin, the date, the game).
     * @return array{round_id:int, name:string, ruleset:string, status:string, starts_at:int, ends_at:int, ended_at:?int,
     *     end_reason:?string, winner_id:?int}|null
     */
    public function details(int $roundId): ?array
    {
        $r = $this->db->fetchOne(
            'SELECT round_id, name, ruleset, status, starts_at, ends_at, ended_at, end_reason, winner_id FROM rounds WHERE round_id = :id',
            ['id' => $roundId]
        );
        return $r === null ? null : ['round_id' => (int)$r['round_id'], 'name' => (string)$r['name'],
            'ruleset' => (string)$r['ruleset'], 'status' => (string)$r['status'], 'starts_at' => (int)$r['starts_at'],
            'ends_at' => (int)$r['ends_at'], 'ended_at' => $r['ended_at'] === null ? null : (int)$r['ended_at'],
            'end_reason' => $r['end_reason'] === null ? null : (string)$r['end_reason'],
            'winner_id' => $r['winner_id'] === null ? null : (int)$r['winner_id']];
    }

    /**
     * The round's own choices (`rounds.settings`, JSON: `modifiers`, a list of keys, and later `goal` and `season`),
     * or an empty list when there is no such round, the column is empty or what it holds is not a JSON object.
     * @return array<string,mixed>
     */
    public function settings(int $roundId): array
    {
        return self::decode($this->db->fetchValue('SELECT settings FROM rounds WHERE round_id = :id', ['id' => $roundId]));
    }

    /** The keys of the round modifiers a round was started with (settings `modifiers`), in the order they apply in. @return list<string> */
    public function modifiers(int $roundId): array
    {
        return self::keys($this->settings($roundId)['modifiers'] ?? []);
    }

    /**
     * Whether a round could start with these modifiers, without starting one.
     * @param list<string> $keys
     * @return list<string> the keys in the order they apply in
     * @throws GameError bad_round_modifiers
     */
    public function checkModifiers(array $keys): array
    {
        return $keys === [] ? [] : ($this->hooks?->chooseModifiers($keys) ?? $keys);
    }

    /**
     * The choices of the active round of a ruleset (settings(), without a round object): what a family reads before it
     * builds the game, since a round's modifiers change the ruleset itself. Empty without an active round.
     * @return array<string,mixed>
     */
    public static function activeSettings(Database $db, string $ruleset): array
    {
        return self::decode($db->fetchValue(
            "SELECT settings FROM rounds WHERE status = 'active' AND ruleset = :ruleset ORDER BY round_id DESC LIMIT 1",
            ['ruleset' => $ruleset]
        ));
    }

    /** @return array<string,mixed> */
    private static function decode(mixed $json): array
    {
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        return is_array($data) && !array_is_list($data) ? $data : [];
    }

    /**
     * A list of modifier keys from a stored list, or from the text of the rounds.modifiers setting (keys split by commas
     * or spaces).
     * @return list<string>
     */
    public static function keys(mixed $value): array
    {
        $items = is_string($value) ? (preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []) : (is_array($value) ? $value : []);
        return array_values(array_unique(array_map('strval', array_filter($items, 'is_string'))));
    }

    /** True while the round is open for play: started and not yet over. */
    public function isOpen(array $round): bool
    {
        $now = $this->clock->now();
        return $round['starts_at'] <= $now && $now < $round['ends_at'];
    }

    /**
     * When a round starting at $from ends by the ruleset's set end day (round.ends_on_day), or null when the
     * ruleset gives the length in days.
     */
    public function plannedEnd(?int $from = null): ?int
    {
        return $this->endsAt === null ? null : ($this->endsAt)($from ?? $this->clock->now());
    }

    /**
     * Start a round now and let the family set it up. It lasts $days days, unless the ruleset names a set end day
     * (plannedEnd()), which decides the length and leaves $days unused. $modifiers are the round modifiers it plays
     * with: the family checks them as a whole (RoundHooks::chooseModifiers()) before the round exists, and they are
     * stored in the round's settings and hold until it ends.
     * @param list<string> $modifiers
     * @throws GameError round_active, bad_round_name, bad_round_length, bad_round_modifiers
     */
    public function start(string $name, ?int $days = null, array $modifiers = []): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new GameError('bad_round_name');
        }
        if ($this->plannedEnd() === null && ($days === null || $days < 1 || $days > 365)) {
            throw new GameError('bad_round_length');
        }
        return $this->db->transaction(function (Database $db) use ($name, $days, $modifiers): int {
            if ($db->fetchValue("SELECT round_id FROM rounds WHERE status = 'active' FOR UPDATE") !== null) {
                throw new GameError('round_active');
            }
            $modifiers = $this->checkModifiers($modifiers);
            $now = $this->clock->now();
            $db->execute(
                "INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES (:name, :ruleset, 'active', :now, :ends, :settings)",
                ['name' => $name, 'ruleset' => $this->ruleset, 'now' => $now,
                    'ends' => $this->plannedEnd($now) ?? $now + (int)$days * 86400,
                    'settings' => self::json($modifiers === [] ? [] : ['modifiers' => $modifiers])]
            );
            $id = $db->lastInsertId();
            $this->hooks?->roundStarted($db, $id, $now);
            return $id;
        });
    }

    /**
     * Close an active round at once: its end moves to now and the reason and the declared winner (an empire or other
     * subject of the round, or null) are stored, so isOpen() turns false. Call it inside the transaction of what ended
     * the round, and run endDue() after the commit. The first close of a round wins.
     * @param string $reason a key, worded in the ruleset's lang file as `reason.<key>`
     * @return bool false when the round is not active or was closed already
     * @throws \InvalidArgumentException for a reason that is not a short lowercase key
     */
    public function close(int $roundId, ?int $winnerId, string $reason): bool
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason) !== 1) {
            throw new \InvalidArgumentException('A round ends for a reason that is a short lowercase key');
        }
        return $this->db->execute(
            "UPDATE rounds SET ends_at = LEAST(ends_at, :now), end_reason = :reason, winner_id = :winner
             WHERE round_id = :id AND status = 'active' AND end_reason IS NULL",
            ['now' => $this->clock->now(), 'reason' => $reason, 'winner' => $winnerId, 'id' => $roundId]
        ) > 0;
    }

    /** True once a round is over or has been closed (its time is up, or close() ended it). */
    public function closed(int $roundId): bool
    {
        $row = $this->db->fetchOne('SELECT status, ends_at, end_reason FROM rounds WHERE round_id = :id', ['id' => $roundId]);
        return $row === null || $row['status'] !== 'active' || $row['end_reason'] !== null || (int)$row['ends_at'] <= $this->clock->now();
    }

    /**
     * End an active round now: store its standings (a declared winner first) and Hall of Fame (with the winner), post
     * the news, clear its play data and mark it ended, all in one transaction.
     * @param string $reason why, when close() has not said already
     * @return bool false when the round is not active (already ended, or unknown)
     */
    public function end(int $roundId, string $reason = self::REASON_ADMIN): bool
    {
        return $this->db->transaction(function (Database $db) use ($roundId, $reason): bool {
            $round = $db->fetchOne(
                "SELECT name, end_reason, winner_id FROM rounds WHERE round_id = :id AND status = 'active' FOR UPDATE", ['id' => $roundId]
            );
            if ($round === null) {
                return false;
            }
            $reason = (string)($round['end_reason'] ?? $reason);
            $standings = $this->hooks?->finalStandings($db, $roundId) ?? [];
            $declared = false;
            foreach ($round['winner_id'] === null ? [] : $standings as $i => $s) {
                if ($s['subject_id'] === (int)$round['winner_id']) {
                    array_splice($standings, $i, 1);
                    array_unshift($standings, $s);
                    $declared = true;
                    break;
                }
            }
            foreach ($standings as $i => $s) {
                $db->execute(
                    'INSERT INTO round_results (round_id, `rank`, subject_id, name, player, score, details)
                     VALUES (:r, :rank, :subject, :name, :player, :score, :details)',
                    ['r' => $roundId, 'rank' => $i + 1, 'subject' => $s['subject_id'], 'name' => $s['name'],
                        'player' => $s['player'], 'score' => $s['score'], 'details' => self::json($s['details'])]
                );
            }
            $honours = $this->hooks?->hallOfFame($db, $roundId) ?? [];
            if ($declared) {
                array_unshift($honours, ['category' => 'winner', 'name' => $standings[0]['name'], 'player' => $standings[0]['player'],
                    'value' => $standings[0]['score'], 'details' => ['reason' => $reason]]);
            }
            $ranks = [];
            foreach ($honours as $h) {
                $ranks[$h['category']] = ($ranks[$h['category']] ?? 0) + 1;
                $db->execute(
                    'INSERT INTO hall_of_fame (round_id, category, `rank`, name, player, value, details)
                     VALUES (:r, :category, :rank, :name, :player, :value, :details)',
                    ['r' => $roundId, 'category' => $h['category'], 'rank' => $ranks[$h['category']], 'name' => $h['name'],
                        'player' => $h['player'], 'value' => $h['value'], 'details' => self::json($h['details'])]
                );
            }
            // the news before the purge: the family tells every player of the round (a notice) while they are known
            $this->news?->post($roundId, null, 'round_ended', ['round' => (string)$round['name'], 'reason' => $reason,
                'winner' => $standings[0]['name'] ?? '', 'placed' => $standings === [] ? 'none' : ($declared ? 'declared' : 'first')], true);
            $this->hooks?->roundPurge($db, $roundId);
            $db->execute("UPDATE rounds SET status = 'ended', ended_at = :now, end_reason = :reason WHERE round_id = :id",
                ['now' => $this->clock->now(), 'reason' => $reason, 'id' => $roundId]);
            $this->moduleHooks?->fire('round.ended', ['round_id' => $roundId, 'name' => (string)$round['name'],
                'winner' => $standings[0]['name'] ?? null, 'reason' => $reason]);
            return true;
        });
    }

    /** End this ruleset's active rounds whose time is up (or that close() closed). @return int rounds ended */
    public function endDue(): int
    {
        $ended = 0;
        foreach ($this->db->fetchAll(
            "SELECT round_id, end_reason FROM rounds WHERE status = 'active' AND ruleset = :ruleset AND ends_at <= :now",
            ['ruleset' => $this->ruleset, 'now' => $this->clock->now()]
        ) as $row) {
            $ended += $this->end((int)$row['round_id'], (string)($row['end_reason'] ?? self::REASON_TIME)) ? 1 : 0;
        }
        return $ended;
    }

    /**
     * With rounds.auto_start, start the next round once rounds.pause_hours have passed since the last one of this
     * ruleset ended, with the round modifiers of rounds.modifiers (a choice the family refuses, say after a ruleset
     * update, stops the round from starting and shows as an error of the scheduler's `rounds` task). The first round is
     * always started by hand.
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
        return $this->start($name, (int)($this->settings['days'] ?? 42), self::keys($this->settings['modifiers'] ?? []));
    }

    /** The ruleset this server's rounds are started with. */
    public function ruleset(): string
    {
        return $this->ruleset;
    }

    /**
     * The ended rounds, latest first, of this ruleset and of any the server ran before a switch (each names its own).
     * `end_reason` is why it ended: `time`, `admin`, or the key the game gave (null for a round that ended before 0.4.0).
     * @return list<array{round_id:int, name:string, ruleset:string, starts_at:int, ended_at:int, end_reason:?string}>
     */
    public function past(int $limit = 50): array
    {
        return array_map(static fn(array $r): array => ['round_id' => (int)$r['round_id'], 'name' => (string)$r['name'],
            'ruleset' => (string)$r['ruleset'], 'starts_at' => (int)$r['starts_at'], 'ended_at' => (int)$r['ended_at'],
            'end_reason' => $r['end_reason'] === null ? null : (string)$r['end_reason']],
            $this->db->fetchAll(
                "SELECT round_id, name, ruleset, starts_at, ended_at, end_reason FROM rounds WHERE status = 'ended'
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

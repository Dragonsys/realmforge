<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Rounds: a game from start to end, the same for every family. At most one is active.
 *
 * - **Start:** the admin panel starts a round, or startDue() starts the next one on its own (rounds.auto_start) once
 *   rounds.pause_hours have passed since the last one ended. The family sets up its own tables in its RoundHooks.
 * - **Names:** a round has a name and a number; RoundNames words them and nextName() picks the name of a round that starts on
 *   its own (the admin's next name, the admin's list, the ruleset's list, the pattern). rename() renames a round, past ones too.
 * - **End:** endDue() ends rounds whose time is up, and the admin can end one early. Ending stores the final
 *   standings (the archive) and the Hall of Fame from the family's hooks, clears the round's play data (its map
 *   too), and posts the news, all in one transaction. The round's row, results, Hall of Fame and news stay.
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
 * - **Goal:** a round may be played for a goal (`rounds.settings.goal`: its key, measure, kind and target), picked the
 *   same way (the admin, or the rounds.goal setting). The family checks it (RoundHooks::chooseGoal()) and ends the round
 *   when an empire reaches a first-to goal, or ranks the final standings by a `best` goal's measure.
 * - **Season:** the admin may pick one of the ruleset's seasons instead (or the rounds.season setting): it fills the
 *   round's length, modifiers and goal and labels the round (`rounds.settings.season`: key, name, tournament). A
 *   tournament round is created with its start in the future, its sign-up window: empires may be founded then, and
 *   nothing runs for them until it starts (signingUp(), tournament()).
 */
final class RoundService
{
    /** The reason a round that ran out of time ends with, and the one the admin's End button gives. */
    public const REASON_TIME = 'time';
    public const REASON_ADMIN = 'admin';

    /**
     * The settings row that holds the name the admin gave the next round. It is not one of Settings::EDITABLE: the admin
     * dashboard writes it, and starting a round (by hand or on its own) clears it.
     */
    public const NEXT_NAME = 'rounds.next_name';

    /** SQL for a round's number (table alias `r`): its place among the rounds of its ruleset, counted by id. */
    private const NUMBER = '(SELECT COUNT(*) FROM rounds n WHERE n.ruleset = r.ruleset AND n.round_id <= r.round_id)';

    /** Who is told when a round starts, ends or is renamed (onChange()). */
    private ?\Closure $changed = null;

    /**
     * @param array<string,mixed> $settings the server's rounds section: auto_start, pause_hours, days, name ({n} is the
     *     round's number), modifiers (the round modifiers of rounds that start on their own: keys, in a list or split by
     *     commas), goal (the goal of those rounds: a key, or `key:target`), season (the key of the season they use, which
     *     replaces their length, modifiers and goal)
     * @param ?\Closure $endsAt the ruleset's set end day: a start time in, the end time out (null: the length is given)
     * @param list<string> $rulesetNames the names the ruleset offers its rounds (`round.names`), used after the admin's own
     * @param ?Random $random the dice for a list used at random (without them a list is used in order)
     *
     * The settings also hold `names` (the admin's list, one per line), `name_order` (`in_order` or `random`) and `name`
     * (the pattern); the name set for the next round is kept in the database (NEXT_NAME), not here.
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
        private array $rulesetNames = [],
        private ?Random $random = null,
    ) {}

    /**
     * Who to tell when a round starts, ends or is renamed: $changed runs once the change has committed (never inside its transaction;
     * Database::afterCommit(), so several changes of one transaction tell it once). The game list uses it to learn what its listing
     * says now (GameListRegistrar::changed()). Null stops telling.
     */
    public function onChange(?\Closure $changed): void
    {
        $this->changed = $changed;
    }

    /**
     * The active round. `number` is its place among the rounds of its ruleset (the first is 1); `name` is what pages call it
     * (the number is not shown with it).
     * @return array{round_id:int, name:string, number:int, ruleset:string, starts_at:int, ends_at:int}|null
     */
    public function current(): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT r.round_id, r.name, r.ruleset, r.starts_at, r.ends_at, ' . self::NUMBER . " AS number FROM rounds r
             WHERE r.status = 'active' AND r.ruleset = :ruleset ORDER BY r.round_id DESC LIMIT 1",
            ['ruleset' => $this->ruleset]
        );
        if ($row === null) {
            return null;
        }
        return ['round_id' => (int)$row['round_id'], 'name' => (string)$row['name'], 'number' => (int)$row['number'],
            'ruleset' => (string)$row['ruleset'], 'starts_at' => (int)$row['starts_at'], 'ends_at' => (int)$row['ends_at']];
    }

    /**
     * One round's row, active or ended, or null when there is none: what the Round settings page shows of it.
     * `ended_at` is null while it is active, `end_reason` null until something ends it (the admin, the date, the game).
     * @return array{round_id:int, name:string, number:int, ruleset:string, status:string, starts_at:int, ends_at:int, ended_at:?int,
     *     end_reason:?string, winner_id:?int}|null
     */
    public function details(int $roundId): ?array
    {
        $r = $this->db->fetchOne(
            'SELECT r.round_id, r.name, r.ruleset, r.status, r.starts_at, r.ends_at, r.ended_at, r.end_reason, r.winner_id, '
            . self::NUMBER . ' AS number FROM rounds r WHERE r.round_id = :id',
            ['id' => $roundId]
        );
        return $r === null ? null : ['round_id' => (int)$r['round_id'], 'name' => (string)$r['name'], 'number' => (int)$r['number'],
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
     * The goal a round was started with (settings `goal`), or null for none: the key, the measure, the kind (`first_to` or
     * `best`) and the target (null for `best`). A stored goal that is not whole is no goal.
     * @return array{key:string, measure:string, kind:string, target:?int}|null
     */
    public function goal(int $roundId): ?array
    {
        return self::goalOf($this->settings($roundId));
    }

    /**
     * The season a round was started with (settings `season`), or null for none: its key and name, whether it is a
     * tournament and the hours of its sign-up window.
     * @return array{key:string, name:string, tournament:bool, signup_hours:int}|null
     */
    public function season(int $roundId): ?array
    {
        return self::seasonOf($this->settings($roundId));
    }

    /** Whether the round is a tournament: nobody joins once it has started, nobody starts again and everyone starts equal. */
    public function tournament(int $roundId): bool
    {
        return ($this->season($roundId)['tournament'] ?? false) === true;
    }

    /**
     * Whether a round is in its sign-up window: a tournament that has not started yet. Empires may be founded, and
     * nothing else is open (isOpen() is false).
     * @param array{round_id:int, starts_at:int} $round
     */
    public function signingUp(array $round): bool
    {
        return $round['starts_at'] > $this->clock->now() && $this->tournament($round['round_id']);
    }

    /**
     * @param array<string,mixed> $settings the decoded `rounds.settings`
     * @return array{key:string, measure:string, kind:string, target:?int}|null
     */
    public static function goalOf(array $settings): ?array
    {
        $g = $settings['goal'] ?? null;
        if (!is_array($g) || !is_string($g['key'] ?? null) || !is_string($g['measure'] ?? null)
            || !in_array($g['kind'] ?? null, ['first_to', 'best'], true) || ($g['kind'] === 'first_to' && !is_int($g['target'] ?? null))) {
            return null;
        }
        return ['key' => $g['key'], 'measure' => $g['measure'], 'kind' => $g['kind'],
            'target' => $g['kind'] === 'first_to' ? $g['target'] : null];
    }

    /**
     * @param array<string,mixed> $settings the decoded `rounds.settings`
     * @return array{key:string, name:string, tournament:bool, signup_hours:int}|null
     */
    public static function seasonOf(array $settings): ?array
    {
        $s = $settings['season'] ?? null;
        if (!is_array($s) || !is_string($s['key'] ?? null) || !is_string($s['name'] ?? null)) {
            return null;
        }
        return ['key' => $s['key'], 'name' => $s['name'], 'tournament' => ($s['tournament'] ?? false) === true,
            'signup_hours' => is_int($s['signup_hours'] ?? null) ? $s['signup_hours'] : 0];
    }

    /**
     * Whether a goal could be played for, without starting a round.
     * @return array{key:string, measure:string, kind:string, target:?int}
     * @throws GameError bad_round_goal
     */
    public function checkGoal(string $key, mixed $target): array
    {
        return $this->hooks?->chooseGoal($key, $target) ?? throw new GameError('bad_round_goal', ['detail' => 'this game has no round goals']);
    }

    /**
     * Whether a season could start a round, without starting one.
     * @return array{key:string, name:string, days:?int, modifiers:list<string>,
     *     goal:?array{key:string, measure:string, kind:string, target:?int}, tournament:bool, signup_hours:int}
     * @throws GameError bad_round_season, bad_round_modifiers, bad_round_goal
     */
    public function checkSeason(string $key): array
    {
        return $this->hooks?->chooseSeason($key) ?? throw new GameError('bad_round_season', ['detail' => 'this game has no seasons']);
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

    /** True before the round has started: a tournament's sign-up window. */
    public function pending(array $round): bool
    {
        return $round['starts_at'] > $this->clock->now();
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
     * stored in the round's settings and hold until it ends. $goal (a key and, for a first-to goal, its target) is
     * the goal it is played for, checked the same way (RoundHooks::chooseGoal()).
     *
     * With $season, the season's length, modifiers and goal replace those given (RoundHooks::chooseSeason()), the round
     * is labelled with its name and, when the name given is empty, takes it as its own. A tournament season creates the
     * round with its start `signup_hours` ahead and its end counted from that start: empires may be founded in the
     * sign-up window, and the family sets the round up for its start.
     *
     * The name is cleaned (white space made single) and, when an earlier round has it already, takes the round's number
     * ("The Long Winter 4"); starting a round clears the name the admin set for the next one (setNextName()), whether
     * or not it was used.
     * @param list<string> $modifiers
     * @param ?array{key:string, target?:mixed} $goal
     * @throws GameError round_active, bad_round_name, bad_round_length, bad_round_modifiers, bad_round_goal, bad_round_season
     */
    public function start(string $name, ?int $days = null, array $modifiers = [], ?array $goal = null, ?string $season = null): int
    {
        $name = RoundNames::clean($name);
        $plan = $season === null || $season === '' ? null : $this->checkSeason($season);
        if ($plan !== null) {
            $name = $name === '' ? $plan['name'] : $name;
            $days = $plan['days'];
            $modifiers = $plan['modifiers'];
            $goal = $plan['goal'];
        }
        if (RoundNames::problem($name) !== null) {
            throw new GameError('bad_round_name');
        }
        if ($this->plannedEnd() === null && ($days === null || $days < 1 || $days > 365)) {
            throw new GameError('bad_round_length');
        }
        return $this->db->transaction(function (Database $db) use ($name, $days, $modifiers, $goal, $plan): int {
            if ($db->fetchValue("SELECT round_id FROM rounds WHERE status = 'active' FOR UPDATE") !== null) {
                throw new GameError('round_active');
            }
            $name = RoundNames::unique($name, $this->countRounds($db) + 1, $this->takenNames($db));
            $modifiers = $this->checkModifiers($modifiers);
            $goal = $goal === null ? null : $this->checkGoal($goal['key'], $goal['target'] ?? null);
            $now = $this->clock->now();
            $tournament = $plan !== null && $plan['tournament'];
            $begins = $tournament ? $now + $plan['signup_hours'] * 3600 : $now;
            $settings = ($modifiers === [] ? [] : ['modifiers' => $modifiers]) + ($goal === null ? [] : ['goal' => $goal])
                + ($plan === null ? [] : ['season' => ['key' => $plan['key'], 'name' => $plan['name'], 'tournament' => $tournament,
                    'signup_hours' => $tournament ? $plan['signup_hours'] : 0]]);
            $db->execute(
                "INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES (:name, :ruleset, 'active', :begins, :ends, :settings)",
                ['name' => $name, 'ruleset' => $this->ruleset, 'begins' => $begins,
                    'ends' => $this->plannedEnd($begins) ?? $begins + (int)$days * 86400, 'settings' => self::json($settings)]
            );
            $id = $db->lastInsertId();
            $db->execute('DELETE FROM settings WHERE name = :n', ['n' => self::NEXT_NAME]);
            $this->hooks?->roundStarted($db, $id, $begins);
            $this->announce();
            return $id;
        });
    }

    // ------------------------------------------------------------------ names

    /**
     * The name the next round would get if it started now (the order is in RoundNames): the name set for it, else the next
     * unused name of the admin's list, else of the ruleset's list, else the pattern; a name an earlier round has takes the
     * round's number. The admin dashboard offers it when a round is started by hand, and startDue() uses it. A list used at
     * random shows one of the names left, and a different one may come up at the start.
     */
    public function nextName(): string
    {
        $number = $this->countRounds($this->db) + 1;
        $taken = $this->takenNames($this->db);
        $set = $this->nextNameSet();
        if ($set !== null) {
            return RoundNames::unique($set, $number, $taken);
        }
        $order = RoundNames::order($this->settings['name_order'] ?? null);
        foreach ([RoundNames::parseList($this->settings['names'] ?? ''), RoundNames::parseList($this->rulesetNames)] as $list) {
            $name = RoundNames::pick($list, $taken, $order, $this->random);
            if ($name !== null) {
                return $name;
            }
        }
        $pattern = RoundNames::clean((string)($this->settings['name'] ?? ''));
        return RoundNames::unique(RoundNames::fromPattern($pattern === '' ? 'Round {n}' : $pattern, $number), $number, $taken);
    }

    /** The name the admin set for the next round, or null for none. */
    public function nextNameSet(): ?string
    {
        $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::NEXT_NAME]);
        $name = is_string($value) || is_int($value) ? json_decode((string)$value, true) : null;
        return is_string($name) && RoundNames::problem($name) === null ? RoundNames::clean($name) : null;
    }

    /**
     * Set (or, with an empty name, clear) the name of the round that starts next. A round that starts, by hand or on its own,
     * takes the place of this name in its own choice and clears it.
     * @return ?string the name kept, null when cleared
     * @throws GameError bad_round_name
     */
    public function setNextName(string $name): ?string
    {
        $name = RoundNames::clean($name);
        if ($name === '') {
            $this->db->execute('DELETE FROM settings WHERE name = :n', ['n' => self::NEXT_NAME]);
            return null;
        }
        if (RoundNames::problem($name) !== null) {
            throw new GameError('bad_round_name');
        }
        $now = $this->clock->now();
        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => self::NEXT_NAME, 'v' => json_encode($name, JSON_UNESCAPED_UNICODE), 't' => $now,
                'v2' => json_encode($name, JSON_UNESCAPED_UNICODE), 't2' => $now]
        );
        return $name;
    }

    /**
     * Give a round (running or past) a new name. A name another round has takes this round's number. Past news and
     * notices that spelled the old name out stay as they were written; everything that reads the name from the round
     * (every page, the Hall of Fame, the API) shows the new one. $audit runs inside the transaction with the round, the
     * old name and the new one (the admin log).
     * @param ?callable(Database,int,string,string):void $audit
     * @return array{round_id:int, from:string, to:string} the change; `from` equals `to` when nothing changed
     * @throws GameError bad_round_name, no_such_round
     */
    public function rename(int $roundId, string $name, ?callable $audit = null): array
    {
        $name = RoundNames::clean($name);
        if (RoundNames::problem($name) !== null) {
            throw new GameError('bad_round_name');
        }
        return $this->db->transaction(function (Database $db) use ($roundId, $name, $audit): array {
            $row = $db->fetchOne('SELECT name, ruleset FROM rounds WHERE round_id = :id FOR UPDATE', ['id' => $roundId]);
            if ($row === null) {
                throw new GameError('no_such_round');
            }
            $number = (int)$db->fetchValue(
                'SELECT COUNT(*) FROM rounds WHERE ruleset = :r AND round_id <= :id', ['r' => $row['ruleset'], 'id' => $roundId]
            );
            $to = RoundNames::unique($name, $number, $this->takenNames($db, $roundId));
            $from = (string)$row['name'];
            if ($to !== $from) {
                $db->execute('UPDATE rounds SET name = :name WHERE round_id = :id', ['name' => $to, 'id' => $roundId]);
                if ($audit !== null) {
                    $audit($db, $roundId, $from, $to);
                }
                $this->announce();
            }
            return ['round_id' => $roundId, 'from' => $from, 'to' => $to];
        });
    }

    /** Tell who asked to hear about a change (onChange()) that there is one; the call waits for the commit. */
    private function announce(): void
    {
        if ($this->changed !== null) {
            ($this->changed)();
        }
    }

    /** How many rounds this ruleset has had, running and ended. */
    private function countRounds(Database $db): int
    {
        return (int)$db->fetchValue('SELECT COUNT(*) FROM rounds WHERE ruleset = :r', ['r' => $this->ruleset]);
    }

    /**
     * The names the rounds of this server carry, lower-cased: a name in a list is used once a round has it.
     * @return array<string,true>
     */
    private function takenNames(Database $db, ?int $except = null): array
    {
        $taken = [];
        foreach ($db->fetchAll('SELECT name FROM rounds' . ($except === null ? '' : ' WHERE round_id <> :id'),
            $except === null ? [] : ['id' => $except]) as $row) {
            $taken[mb_strtolower((string)$row['name'])] = true;
        }
        return $taken;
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

    /**
     * Why the round was closed (the reason close() stored), or null while nothing has closed it. A round whose time is simply up has
     * no reason yet; this is what a computer player's move is checked against (ComputerHost::computerPlay()).
     */
    public function endReason(int $roundId): ?string
    {
        $reason = $this->db->fetchValue('SELECT end_reason FROM rounds WHERE round_id = :id', ['id' => $roundId]);
        return $reason === null || $reason === false ? null : (string)$reason;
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
                    ['r' => $roundId, 'rank' => self::place($s['rank'] ?? null, $i, $declared), 'subject' => $s['subject_id'], 'name' => $s['name'],
                        'player' => $s['player'], 'score' => $s['score'], 'details' => self::json($s['details'])]
                );
            }
            $honours = $this->hooks?->hallOfFame($db, $roundId) ?? [];
            if ($declared) {
                array_unshift($honours, ['category' => 'winner', 'name' => $standings[0]['name'], 'player' => $standings[0]['player'],
                    'value' => $standings[0]['score'], 'details' => ['reason' => $reason]
                        + (isset($standings[0]['details']['goal']) ? ['goal' => $standings[0]['details']['goal']] : [])
                        + (isset($standings[0]['details']['note']) ? ['note' => $standings[0]['details']['note']] : [])]);
            }
            $ranks = [];
            foreach ($honours as $h) {
                $ranks[$h['category']] = ($ranks[$h['category']] ?? 0) + 1;
                $place = $h['rank'] ?? $ranks[$h['category']];
                $db->execute(
                    'INSERT INTO hall_of_fame (round_id, category, `rank`, name, player, value, details)
                     VALUES (:r, :category, :rank, :name, :player, :value, :details)',
                    ['r' => $roundId, 'category' => $h['category'], 'rank' => $place, 'name' => $h['name'],
                        'player' => $h['player'], 'value' => $h['value'], 'details' => self::json($h['details'])]
                );
            }
            // two or more subjects level at the top, with nobody declared the winner, share first place; none is named ahead of the others
            $level = $declared ? 0 : count(array_filter($standings, static fn(array $s): bool => ($s['rank'] ?? 0) === 1));
            // the news before the purge: the family tells every player of the round (a notice) while they are known
            $this->news?->post($roundId, null, 'round_ended', ['round' => (string)$round['name'], 'reason' => $reason,
                'winner' => $standings[0]['name'] ?? '',
                'placed' => $standings === [] ? 'none' : ($declared ? 'declared' : ($level > 1 ? 'shared' : 'first'))]
                + ($level > 1 ? ['others' => $level - 1] : []), true);
            $this->hooks?->roundPurge($db, $roundId);
            ModuleState::purgeRound($db, $roundId); // what modules kept through the host goes with the round
            MapStore::purgeRound($db, $roundId); // and so does its map, with whatever stood on it
            $db->execute("UPDATE rounds SET status = 'ended', ended_at = :now, end_reason = :reason WHERE round_id = :id",
                ['now' => $this->clock->now(), 'reason' => $reason, 'id' => $roundId]);
            $this->moduleHooks?->fire('round.ended', ['round_id' => $roundId, 'name' => (string)$round['name'],
                'winner' => $level > 1 ? null : ($standings[0]['name'] ?? null), 'reason' => $reason]
                + ($level > 1 ? ['shared' => array_column(array_slice($standings, 0, $level), 'name')] : []));
            $this->announce();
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
            "SELECT ended_at FROM rounds WHERE ruleset = :ruleset AND status = 'ended' ORDER BY ended_at DESC LIMIT 1",
            ['ruleset' => $this->ruleset]
        );
        if ($last === null || $this->db->fetchValue("SELECT 1 FROM rounds WHERE status = 'active'") !== null
            || (int)$last['ended_at'] + (int)($this->settings['pause_hours'] ?? 24) * 3600 > $this->clock->now()) {
            return null;
        }
        $name = $this->nextName();
        $goal = self::parseGoal($this->settings['goal'] ?? '');
        $season = is_string($this->settings['season'] ?? null) && trim($this->settings['season']) !== '' ? trim($this->settings['season']) : null;
        return $this->start($name, (int)($this->settings['days'] ?? 42), self::keys($this->settings['modifiers'] ?? []), $goal, $season);
    }

    /**
     * A goal typed as text (the setting `rounds.goal`): the key, or `key:target`, as the choice start() takes; null for
     * nothing typed.
     * @return array{key:string, target:?string}|null
     */
    public static function parseGoal(mixed $text): ?array
    {
        if (!is_string($text) || trim($text) === '') {
            return null;
        }
        [$key, $target] = array_pad(explode(':', trim($text), 2), 2, null);
        return ['key' => trim($key), 'target' => $target === null ? null : trim($target)];
    }

    /** The ruleset this server's rounds are started with. */
    public function ruleset(): string
    {
        return $this->ruleset;
    }

    /**
     * The ended rounds, latest first, of this ruleset and of any the server ran before a switch (each names its own).
     * `end_reason` is why it ended: `time`, `admin`, or the key the game gave (null for a round that ended before 0.4.0).
     * @return list<array{round_id:int, name:string, number:int, ruleset:string, starts_at:int, ended_at:int, end_reason:?string}>
     */
    public function past(int $limit = 50): array
    {
        return array_map(static fn(array $r): array => ['round_id' => (int)$r['round_id'], 'name' => (string)$r['name'],
            'number' => (int)$r['number'], 'ruleset' => (string)$r['ruleset'], 'starts_at' => (int)$r['starts_at'],
            'ended_at' => (int)$r['ended_at'], 'end_reason' => $r['end_reason'] === null ? null : (string)$r['end_reason']],
            $this->db->fetchAll(
                'SELECT r.round_id, r.name, r.ruleset, r.starts_at, r.ended_at, r.end_reason, ' . self::NUMBER . " AS number
                 FROM rounds r WHERE r.status = 'ended'
                 ORDER BY r.ended_at DESC, r.round_id DESC LIMIT " . max(1, min(500, $limit))
            ));
    }

    /**
     * An ended round's final standings, best first. Subjects that finished level share a rank and are listed by their ids.
     * @return list<array{rank:int, subject_id:int, name:string, player:?string, score:int, details:array<string,mixed>}>
     */
    public function results(int $roundId, int $limit = 100): array
    {
        return array_map(static fn(array $r): array => ['rank' => (int)$r['rank'], 'subject_id' => (int)$r['subject_id'],
            'name' => (string)$r['name'], 'player' => $r['player'] === null ? null : (string)$r['player'],
            'score' => (int)$r['score'], 'details' => (array)json_decode((string)$r['details'], true)],
            $this->db->fetchAll(
                'SELECT * FROM round_results WHERE round_id = :r ORDER BY `rank`, subject_id LIMIT ' . max(1, min(1000, $limit)),
                ['r' => $roundId]
            ));
    }

    /**
     * The subjects that finished an ended round in first place: one when somebody was ahead (or was declared the winner), several
     * when a family that ranks ties left the top level. They come by id, which is only a stable order and gives no place.
     * @return list<array{rank:int, subject_id:int, name:string, player:?string, score:int, details:array<string,mixed>}>
     */
    public function leaders(int $roundId, int $limit = 100): array
    {
        return array_values(array_filter($this->results($roundId, $limit), static fn(array $r): bool => $r['rank'] === 1));
    }

    /**
     * An ended round's Hall of Fame by category, each best first.
     * @return array<string,list<array{rank:int, name:string, player:?string, value:int, details:array<string,mixed>}>>
     */
    public function hallOfFame(int $roundId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT * FROM hall_of_fame WHERE round_id = :r ORDER BY category, `rank`, entry_id', ['r' => $roundId]) as $r) {
            $out[(string)$r['category']][] = ['rank' => (int)$r['rank'], 'name' => (string)$r['name'],
                'player' => $r['player'] === null ? null : (string)$r['player'], 'value' => (int)$r['value'],
                'details' => (array)json_decode((string)$r['details'], true)];
        }
        return $out;
    }

    /**
     * The place stored for the subject at position $i of the final standings. A family that ranks ties gives each subject its place in
     * `rank`; the one the round's close declared the winner always takes first, and anyone else is placed no higher than second.
     */
    private static function place(?int $given, int $i, bool $declared): int
    {
        if ($declared) {
            return $i === 0 ? 1 : max($given ?? $i + 1, 2);
        }
        return $given ?? $i + 1;
    }

    /** @param array<string,mixed> $value */
    private static function json(array $value): string
    {
        return (string)json_encode((object)$value, JSON_THROW_ON_ERROR);
    }
}

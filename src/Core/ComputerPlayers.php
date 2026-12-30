<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Computer players (docs/CORE_SPEC.md#computer-players), for any game family: players the game itself plays, so a small game has
 * rivals. A computer player is an ordinary account that cannot be signed in to (Players::registerComputer()), with a row in
 * `computer_players` for how it plays: a personality (builder, raider, trader or turtle), a difficulty (easy, normal or hard),
 * a time zone with play hours, and when it next wakes. It plays only through the game's own action entry point
 * (ComputerHost::computerPlay(), which is FamilyGame::apiActions()), so every check, transaction and news item applies as for a
 * person, and it gets no perks. It spends turns like a person, so idle sweeps and "active" counts treat it as one.
 * A computer player never ends a round: the host takes back any move that would close it (the refusal `computer_ends_round`, counted as
 * refused), and the removals topUp() starts are kept from closing it too (an admin's own removal is the admin's move).
 *
 * - add() and remove() found a player in the running round and take it out again (an abdication).
 * - topUp() keeps the admin's target count (ComputerSettings): it founds players when a round starts (or, with `churn`, as
 *   they fall and over the round) and takes the extras out when the target was lowered.
 * - wake() plays one session: the strategy names moves, each is played, the state is read again, until the strategy has nothing
 *   more, the session's turn share is spent or a cap is reached. A refused move is skipped, never retried in the session.
 * - run() is the timed task (every minute): topUp() (about every ten minutes), then the players that are due, a few at a time, with the
 *   built-in strategy, each at its own second (see SPREAD_SECONDS); a player the language-model worker plays
 *   (ComputerLlm::handledByWorker()) is left to runWorker(), which only the command-line worker calls.
 * - Each player has a plan for the local day (ComputerSchedule), rolled from the game's dice when the day changes and kept in its row.
 *
 * @phpstan-import-type Plan from ComputerSchedule
 * @phpstan-import-type Rhythm from ComputerSchedule
 * @phpstan-import-type Options from ComputerSchedule
 */
final class ComputerPlayers
{
    /** How many times a session asks the strategy for moves. */
    public const MAX_STEPS = 8;

    /** The most seconds a session may take, and a whole run of the task. */
    public const SESSION_SECONDS = 20;
    /** The worker waits on a model, so its session and run may take longer. */
    public const WORKER_SESSION_SECONDS = 240;
    public const WORKER_RUN_SECONDS = 270;
    public const RUN_SECONDS = 120;

    /** Days of activity kept. */
    public const KEEP_DAYS = 30;

    /**
     * Seconds of a run of the timed task over which the players that are due (or due within them) wake, each at its own second, so a
     * person looking at the clock sees them act at any time and not all together when the run began. Also the most a run pauses in all, so
     * a run (every minute) never outlasts its interval on pauses.
     */
    public const SPREAD_SECONDS = 45;

    /** The most players one run founds or takes out. */
    private const MOVES_PER_RUN = 10;

    /** The named lock that keeps two worker runs from playing a player twice. */
    private const WORKER_LOCK = 'realmforge_computer_worker';

    /** @var array<int,bool> */
    private array $known = [];

    public function __construct(
        private Database $db,
        private Clock $clock,
        private Players $players,
        private ComputerSettings $settings,
        private FamilyGame $game,
        private ComputerHost $host,
        private Random $random,
        private ComputerLlm $llm,
        private ComputerChat $chat,
        private LlmPrompts $prompts,
    ) {}

    public function settings(): ComputerSettings
    {
        return $this->settings;
    }

    /** The optional language-model driver: its settings, key, budgets, log and the call. */
    public function llm(): ComputerLlm
    {
        return $this->llm;
    }

    /** Whether the account is a computer player's. */
    public function isComputer(int $userId): bool
    {
        return $this->known[$userId] ??= $this->players->isComputer($userId);
    }

    /** Whether the game has computer players at all: a target is set, or one exists. */
    public function present(): bool
    {
        return $this->settings->get()['target'] > 0
            || $this->db->fetchValue('SELECT 1 FROM computer_players WHERE retired_at IS NULL LIMIT 1') !== null;
    }

    /** Whether the front page and the Round page say the game has computer players (the admin's choice, and only when it does). */
    public function disclosed(): bool
    {
        return $this->settings->get()['disclosure'] && $this->present();
    }

    /**
     * The personalities a new player may get: the family's strategy knows them, the admin's mix weighs them.
     * @return array<string,int>
     */
    public function personalityWeights(): array
    {
        return self::weights($this->settings->get()['mix'], array_keys($this->host->computerPersonalities()));
    }

    /** @return array<string,int> */
    public function difficultyWeights(): array
    {
        return self::weights($this->settings->get()['difficulties'], ComputerSettings::DIFFICULTIES);
    }

    /**
     * @param array<string,int> $mix @param list<string> $allowed
     * @return array<string,int> the weights of the allowed keys; each weight 1 when the admin's mix names none of them
     */
    private static function weights(array $mix, array $allowed): array
    {
        $out = [];
        foreach ($allowed as $key) {
            if (($mix[$key] ?? 0) > 0) {
                $out[$key] = $mix[$key];
            }
        }
        return $out !== [] ? $out : array_fill_keys($allowed, 1);
    }

    /** @param array<string,int> $weights */
    private function pick(array $weights): string
    {
        $total = array_sum($weights);
        $at = $this->random->between(0, max(0.0, $total - 0.0001));
        foreach ($weights as $key => $weight) {
            $at -= $weight;
            if ($at < 0) {
                return (string)$key;
            }
        }
        return (string)array_key_last($weights);
    }

    // ------------------------------------------------------------------ joining and leaving

    /**
     * Make a computer player and found it in the running round. Without a personality or a difficulty the admin's mix picks one.
     * @param bool $manual added by the admin, so the target count does not count it
     * @return int the new account's id
     * @throws GameError no_round, round_closed, join_closed, bad_personality, bad_difficulty, no_name
     */
    public function add(?string $personality = null, ?string $difficulty = null, bool $manual = false): int
    {
        $known = $this->host->computerPersonalities();
        $personality ??= $this->pick($this->personalityWeights());
        $difficulty ??= $this->pick($this->difficultyWeights());
        if (!isset($known[$personality])) {
            throw new GameError('bad_personality');
        }
        if (!in_array($difficulty, ComputerSettings::DIFFICULTIES, true)) {
            throw new GameError('bad_difficulty');
        }
        $words = $this->host->computerWords();
        $names = new ComputerNames($this->random, $words['players'], $words['empires']);
        $userId = null;
        for ($try = 0; $try < 12 && $userId === null; $try++) {
            try {
                $userId = $this->players->registerComputer($names->player());
            } catch (GameError $e) {
                if ($e->key !== 'username_taken' && $e->key !== 'bad_username') {
                    throw $e;
                }
            }
        }
        if ($userId === null) {
            throw new GameError('no_name');
        }
        try {
            $rhythm = ComputerSchedule::roll($this->random);
            $now = $this->clock->now();
            $this->db->execute(
                'INSERT INTO computer_players (user_id, personality, difficulty, timezone, play_start, play_hours, sessions, manual, next_wake_at, created_at)
                 VALUES (:u, :p, :d, :tz, :start, :hours, :sessions, :manual, :next, :now)',
                ['u' => $userId, 'p' => $personality, 'd' => $difficulty, 'tz' => $rhythm['timezone'], 'start' => $rhythm['play_start'],
                    'hours' => $rhythm['play_hours'], 'sessions' => $rhythm['sessions'], 'manual' => $manual ? 1 : 0,
                    'next' => $now + (int)$this->random->between(60, 1800), 'now' => $now]
            );
            $this->host->computerFound($userId, $personality);
        } catch (\Throwable $e) {
            // nothing was founded (or its row could not be written): the account goes, with its row, so no ghost is left in the standings
            $this->db->execute('DELETE FROM users WHERE user_id = :id AND computer = 1', ['id' => $userId]);
            throw $e;
        }
        return $userId;
    }

    /**
     * Take a computer player out: its empire leaves the running round (an abdication, as a person may do) and it plays no more.
     * The account stays, so its name is kept in the standings and the history.
     * @param bool $keepRound the engine takes it out on its own (a lowered target, churn): it stays where it is, with the round, when its
     *     leaving would end the round; the admin's own removal ends the round if it must
     * @throws GameError no_computer, computer_ends_round
     */
    public function remove(int $userId, bool $keepRound = false): void
    {
        $row = $this->row($userId);
        if ($row === null || $row['retired_at'] !== null) {
            throw new GameError('no_computer');
        }
        $this->leave($userId, $keepRound);
        $this->db->execute('UPDATE computer_players SET retired_at = :now, next_wake_at = NULL WHERE user_id = :id',
            ['now' => $this->clock->now(), 'id' => $userId]);
    }

    /** The empire leaves the round when it is in play; a refusal because it has none, or is out already, is no error. */
    private function leave(int $userId, bool $keepRound): void
    {
        try {
            $this->host->computerLeave($userId, $keepRound);
        } catch (GameError $e) {
            if (!in_array($e->key, ['no_empire', 'empire_out', 'no_round'], true)) {
                throw $e;
            }
        }
    }

    /**
     * Keep the admin's target count in the running round: found players that are missing, take extras out. A game with `churn`
     * off fills the target once a round, when it starts (or when the admin changes the target) and replaces nobody; with it on
     * players arrive one at a time through the round, a fallen one is replaced, and now and then one leaves.
     * @return array{founded:int, left:int}
     */
    public function topUp(): array
    {
        $done = ['founded' => 0, 'left' => 0];
        $round = $this->game->rounds()->current();
        if ($round === null || (!$this->game->rounds()->isOpen($round) && !$this->game->rounds()->signingUp($round))) {
            return $done;
        }
        $roundId = (int)$round['round_id'];
        $settings = $this->settings->get();
        $filled = false;
        $live = [];
        foreach ($this->autoRows() as $row) {
            if ($this->host->computerInPlay((int)$row['user_id'])) {
                $live[] = (int)$row['user_id'];
            }
        }
        // a lowered target takes players out, newest first
        while (count($live) > $settings['target'] && $done['left'] < self::MOVES_PER_RUN) {
            if (!$this->removeUnlessItEndsTheRound((int)array_pop($live))) {
                break;
            }
            $done['left']++;
        }
        $need = $settings['target'] - count($live);
        $age = $this->clock->now() - (int)$round['starts_at'];
        if ($settings['churn']) {
            // the first hours fill the target; later they come as they are missed, now and then, and now and then one goes
            $found = $age < 7200 ? min($need, self::MOVES_PER_RUN) : ($need > 0 && $this->random->between(0, 1) < 0.3 ? 1 : 0);
            if ($age > 2 * 86400 && count($live) > 1 && $this->random->between(0, 1) < 0.01
                && $this->removeUnlessItEndsTheRound($live[(int)floor($this->random->between(0, count($live) - 0.001))])) {
                $done['left']++;
            }
        } else {
            $filled = $this->settings->filledRound() === $roundId;
            $found = $filled ? 0 : min($need, self::MOVES_PER_RUN);
        }
        $done['founded'] = $this->fill($roundId, max(0, $found));
        if (!$settings['churn'] && !$filled && $need - $done['founded'] <= 0) {
            $this->settings->markFilled($roundId);
        }
        return $done;
    }

    /** The engine takes a player out on its own; false when that would end the round, and the player stays. */
    private function removeUnlessItEndsTheRound(int $userId): bool
    {
        try {
            $this->remove($userId, true);
            return true;
        } catch (GameError $e) {
            if ($e->key !== 'computer_ends_round') {
                throw $e;
            }
            return false;
        }
    }

    /**
     * Found $count players in the round: the engine's own players that have no place in it yet come back first, then new ones.
     * @return int how many were founded
     */
    private function fill(int $roundId, int $count): int
    {
        $made = 0;
        foreach ($this->autoRows() as $row) {
            if ($made >= $count) {
                break;
            }
            $userId = (int)$row['user_id'];
            if ($this->host->computerInRound($userId)) {
                continue;
            }
            try {
                $this->host->computerFound($userId, (string)$row['personality']);
                $this->db->execute('UPDATE computer_players SET next_wake_at = :next WHERE user_id = :id',
                    ['next' => $this->clock->now() + (int)$this->random->between(60, 1800), 'id' => $userId]);
                $made++;
            } catch (GameError) {
                // joining is closed or the map is full: the next run tries again
                break;
            }
        }
        while ($made < $count) {
            try {
                $this->add();
                $made++;
            } catch (GameError) {
                break;
            }
        }
        return $made;
    }

    /** @return list<array<string,mixed>> the players the engine made for the target count (not retired, not added by hand) */
    private function autoRows(): array
    {
        return $this->db->fetchAll('SELECT user_id, personality FROM computer_players WHERE retired_at IS NULL AND manual = 0 ORDER BY user_id');
    }

    // ------------------------------------------------------------------ playing

    /**
     * Play one session for the player. A player with no place in the running round (a new round, a switched ruleset, one added before
     * the round began) founds an empire first, with a name from the ruleset's `computer.names` as add() does, through the same action a
     * person joins by; `no_empire` means it has none and could not found one now. One whose empire fell keeps it and follows the
     * round's restart rules.
     * @param bool $force wake it now, whatever the hour (the admin's button)
     * @param bool $worker the command-line worker asks: the language model plays a player it may play (ComputerLlm::blocked()); every
     *     other caller gets the built-in strategy, and leaves a player the worker plays to the worker (`worker`)
     * @return array{played:int, refused:int, skipped:?string, error:?string, notes:list<string>} how many moves were played and
     *     refused, why nothing was played (`banned`, `locked`, `no_empire`, `asleep`, `no_turns`, `worker`, `not_llm`), and what went wrong
     * @throws GameError no_computer
     */
    public function wake(int $userId, bool $force = false, bool $worker = false): array
    {
        $row = $this->row($userId);
        if ($row === null || $row['retired_at'] !== null) {
            throw new GameError('no_computer');
        }
        $now = $this->clock->now();
        $result = ['played' => 0, 'refused' => 0, 'skipped' => null, 'error' => null, 'notes' => []];
        // the schedule is left alone when the other side plays this player: the scheduler never plays a player the worker plays, and the
        // worker plays only the ones the model may play
        if (!$worker && !$force && $this->llm->handledByWorker($row)) {
            return ['skipped' => 'worker'] + $result;
        }
        if ($worker && $this->llm->blocked($row) !== null) {
            return ['skipped' => 'not_llm'] + $result;
        }
        // the day's plan (rolled when the day changes) and the next wake are set first, so a session that fails does not come round
        // again at once
        $rhythm = self::rhythmOf($row);
        $opts = $this->options();
        $plan = ComputerSchedule::plan(self::planOf($row), $now, $rhythm, $opts, $this->random);
        $awake = ComputerSchedule::awake($plan, $now);
        $left = $force ? 1 : ComputerSchedule::sessionsLeft($plan, $now);
        [$kept, $next] = ComputerSchedule::nextWake($now, $plan, $rhythm, $opts, $this->random, !$force && $awake);
        $this->db->execute(
            'UPDATE computer_players SET last_wake_at = :last, next_wake_at = :next, plan_date = :pd, plan_start = :ps, plan_end = :pe,
                plan_sessions = :pn, plan_done = :pdone, plan_off = :poff, plan_extra = :px WHERE user_id = :id',
            ['last' => $force || $awake ? $now : ($row['last_wake_at'] === null ? null : (int)$row['last_wake_at']), 'next' => $next,
                'pd' => $kept['date'], 'ps' => $kept['start'], 'pe' => $kept['end'], 'pn' => $kept['sessions'], 'pdone' => $kept['done'],
                'poff' => $kept['off'] ? 1 : 0, 'px' => $kept['extra'], 'id' => $userId]
        );
        $account = $this->db->fetchOne('SELECT banned, locked_until FROM users WHERE user_id = :id AND computer = 1', ['id' => $userId]);
        if ($account === null || (int)$account['banned'] === 1) {
            return ['skipped' => 'banned'] + $result;
        }
        if ($account['locked_until'] !== null && (int)$account['locked_until'] > $now) {
            return ['skipped' => 'locked'] + $result;
        }
        if (!$force && !$awake) {
            return ['skipped' => 'asleep'] + $result;
        }
        if (!$this->host->computerInRound($userId)) {
            // no place in the running round (a new round, a switched ruleset, a player added before the round began): it founds an
            // empire on its first wake, as a person joins; one that fell or abdicated has a place and follows the restart rules instead
            try {
                if (!$this->mayFound($row)) {
                    return ['skipped' => 'no_empire'] + $result;
                }
                $this->host->computerFound($userId, (string)$row['personality']);
            } catch (GameError) {
                // the round is closed to new empires, or the map is full: the next wake tries again
                return ['skipped' => 'no_empire'] + $result;
            } catch (\Throwable $e) {
                error_log('RealmForge: computer player ' . $userId . ' could not found an empire: ' . $e->getMessage());
                $this->db->execute('UPDATE computer_players SET next_wake_at = :next WHERE user_id = :id', ['next' => $now + 900, 'id' => $userId]);
                return ['error' => 'failed'] + $result;
            }
            $result['notes'][] = 'founded an empire';
        }
        // a session is a visit: it marks the account as last seen, as a person's sign-in does
        $this->db->execute('UPDATE users SET last_login = :now WHERE user_id = :id AND computer = 1', ['now' => $now, 'id' => $userId]);
        try {
            $this->session($userId, $row, $left, $worker, $result);
        } catch (GameError $e) {
            $result['error'] = $e->key;
        } catch (\Throwable $e) {
            error_log('RealmForge: computer player ' . $userId . ' failed: ' . $e->getMessage());
            $result['error'] = 'failed';
            $this->db->execute('UPDATE computer_players SET next_wake_at = :next WHERE user_id = :id', ['next' => $now + 900, 'id' => $userId]);
        }
        $this->record($userId, $result['played'], $result['refused']);
        return $result;
    }

    /**
     * Whether a player with no place in the running round may found one on waking. One the admin added by hand always may; one the
     * engine made for the target count only while the round has fewer of them in play than the target, so waking never overfills it
     * (topUp() would take the extra out again).
     * @param array<string,mixed> $row
     */
    private function mayFound(array $row): bool
    {
        if ((int)$row['manual'] === 1) {
            return true;
        }
        $live = 0;
        foreach ($this->autoRows() as $auto) {
            if ($this->host->computerInPlay((int)$auto['user_id'])) {
                $live++;
            }
        }
        return $live < $this->settings->get()['target'];
    }

    /**
     * @param array<string,mixed> $row
     * @param array{played:int, refused:int, skipped:?string, error:?string, notes:list<string>} $result
     */
    private function session(int $userId, array $row, int $left, bool $worker, array &$result): void
    {
        $now = $this->clock->now();
        $max = $this->settings->get()['max_actions'];
        $strategy = $this->host->computerStrategy((string)$row['personality'], (string)$row['difficulty']);
        $actions = $this->host->computerActions();
        $steps = self::MAX_STEPS;
        $seconds = self::SESSION_SECONDS;
        $llm = null;
        if ($worker) {
            // the model plays, with the built-in strategy behind it for a failed call and a spent budget
            $tools = new LlmTools($actions, $this->host->computerLlmActions());
            if ($tools->names() !== []) {
                $llm = new LlmStrategy($this->llm, $strategy, $tools, $this->prompts, $this->llm->model($row), $this->llm->username($userId),
                    $this->host->computerGameName());
                $strategy = $llm;
                $steps = $llm->stepLimit();
                $seconds = self::WORKER_SESSION_SECONDS;
            }
        }
        $view = $this->host->computerView($userId);
        $turns = $this->host->computerTurns($view);
        // a share of the stored turns: an even slice of what is left of the window, a little more or less each time
        $share = min(1.0, (1 / $left) * $this->random->between(0.8, 1.25));
        $budget = $turns > 0 ? max(1, min($turns, (int)ceil($turns * $share))) : 0;
        $refused = [];
        $started = microtime(true);
        for ($step = 0; $step < $steps; $step++) {
            $context = new ComputerContext($userId, (string)$row['personality'], (string)$row['difficulty'], $view, $actions, $now,
                $budget, $step, $refused, $this->random, fn(): array => $this->host->computerTargets($userId),
                $this->host->computerExtra($userId));
            $progressed = false;
            $tried = false;
            $refusedBefore = count($refused);
            foreach ($strategy->decide($context) as $move) {
                if ($result['played'] >= $max || microtime(true) - $started > $seconds) {
                    break 2;
                }
                if ($context->wasRefused($move) || !isset($actions[$move->action])) {
                    continue;
                }
                $tried = true;
                try {
                    $this->host->computerPlay($userId, $move->action, $move->params);
                    $result['played']++;
                    $progressed = true;
                    if ($move->note !== '' && count($result['notes']) < 20) {
                        $result['notes'][] = $move->action . ': ' . $move->note;
                    }
                } catch (GameError $e) {
                    $refused[] = $move->signature();
                    $result['refused']++;
                    if (count($result['notes']) < 20) {
                        $result['notes'][] = 'refused ' . $move->action . ': ' . $e->key;
                    }
                }
            }
            // the built-in strategy stops when nothing it asked for was played and nothing new was refused (it is shown a refusal on the next
            // pass and may fall back to another move); the model is shown what was refused and may try again
            if (!$progressed && count($refused) === $refusedBefore && !($llm !== null && $tried)) {
                break;
            }
            $before = $this->host->computerTurns($view);
            $view = $this->host->computerView($userId);
            $budget = max(0, $budget - max(0, $before - $this->host->computerTurns($view)));
        }
        if ($llm !== null) {
            $used = $llm->used();
            $result['notes'][] = 'model ' . $this->llm->model($row) . ': ' . $used['calls'] . ' call(s), ' . ComputerLlmLog::dollars($used['cost'])
                . ($used['fallback'] ? ', then the built-in strategy played' : '');
        }
    }

    /**
     * A player's usual rhythm, from its row.
     * @param array<string,mixed> $row
     * @return Rhythm
     */
    private static function rhythmOf(array $row): array
    {
        return ['timezone' => (string)$row['timezone'], 'play_start' => (int)$row['play_start'], 'play_hours' => (int)$row['play_hours'],
            'sessions' => (int)$row['sessions']];
    }

    /**
     * The day's plan a row holds, or null when it has none yet.
     * @param array<string,mixed> $row
     * @return ?Plan
     */
    private static function planOf(array $row): ?array
    {
        if ($row['plan_date'] === null || $row['plan_start'] === null || $row['plan_end'] === null || $row['plan_sessions'] === null) {
            return null;
        }
        return ['date' => (int)$row['plan_date'], 'start' => (int)$row['plan_start'], 'end' => (int)$row['plan_end'],
            'sessions' => (int)$row['plan_sessions'], 'done' => (int)$row['plan_done'], 'off' => (int)$row['plan_off'] === 1,
            'extra' => $row['plan_extra'] === null ? null : (int)$row['plan_extra']];
    }

    /**
     * The admin's daily-rhythm choices.
     * @return Options
     */
    private function options(): array
    {
        $s = $this->settings->get();
        return ['drift_hours' => $s['drift_hours'], 'length_percent' => $s['length_percent'], 'session_drift' => $s['session_drift'],
            'day_off_percent' => $s['day_off_percent'], 'extra_percent' => $s['extra_percent']];
    }

    /** Count a session and its moves for today. */
    private function record(int $userId, int $played, int $refused): void
    {
        $day = (int)gmdate('Ymd', $this->clock->now());
        $this->db->execute(
            'INSERT INTO computer_activity (user_id, day, wakes, actions, refused) VALUES (:u, :d, 1, :a, :r)
             ON DUPLICATE KEY UPDATE wakes = wakes + 1, actions = actions + :a2, refused = refused + :r2',
            ['u' => $userId, 'd' => $day, 'a' => $played, 'r' => $refused, 'a2' => $played, 'r2' => $refused]
        );
        $this->db->execute('UPDATE computer_players SET wakes = wakes + 1, actions = actions + :a WHERE user_id = :id',
            ['a' => $played, 'id' => $userId]);
    }

    /**
     * A pause for the timed task and the worker: a real sleep of that many seconds. Tests pass their own, or none (no pause).
     * @return \Closure(float):void
     */
    public static function sleeper(): \Closure
    {
        return static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int)round($seconds * 1_000_000));
            }
        };
    }

    /**
     * The timed task (every minute): about every ten minutes top the round up, then wake the players that are due, oldest due first, up to
     * the admin's batch. So that their sessions do not all fall in the second the run began, with a pause function each one is woken at its own
     * second: one that is due within the next SPREAD_SECONDS waits until its time, one that is overdue after a short random pause, and
     * the pauses together never pass SPREAD_SECONDS. Without one (a test) nobody waits.
     * @param ?\Closure(float):void $sleep waits that many seconds
     * @return string what was done, for the scheduler's log
     */
    public function run(?\Closure $sleep = null): string
    {
        if (!$this->present()) {
            return 'no computer players';
        }
        $started = microtime(true);
        $top = ['founded' => 0, 'left' => 0];
        $housekeeping = $this->settings->topUpDue();
        if ($housekeeping) {
            try {
                $top = $this->topUp();
            } catch (\Throwable $e) {
                error_log('RealmForge: topping up the computer players failed: ' . $e->getMessage());
            }
            $this->settings->markToppedUp();
        }
        // a player the worker plays (the model may play it and the worker is alive) is left to the worker; it must not use up the batch
        $now = $this->clock->now();
        $due = [];
        foreach ($this->db->fetchAll(
            'SELECT * FROM computer_players WHERE retired_at IS NULL AND next_wake_at IS NOT NULL AND next_wake_at <= :until
             ORDER BY next_wake_at, user_id LIMIT 500',
            ['until' => $now + ($sleep === null ? 0 : self::SPREAD_SECONDS)]
        ) as $d) {
            if (!$this->llm->handledByWorker($d)) {
                $due[] = $d;
            }
        }
        $due = array_slice($due, 0, $this->settings->get()['batch']);
        $when = $sleep === null ? [] : ComputerSchedule::spread(
            array_map('intval', array_column($due, 'next_wake_at', 'user_id')), $now, self::SPREAD_SECONDS, $this->random);
        if ($when !== []) {
            usort($due, static fn(array $a, array $b): int => $when[(int)$a['user_id']] <=> $when[(int)$b['user_id']]);
        }
        $woke = 0;
        $played = 0;
        $reached = 0.0;
        foreach ($due as $d) {
            if (microtime(true) - $started > self::RUN_SECONDS) {
                break;
            }
            $reached = self::pause($sleep, $when[(int)$d['user_id']] ?? 0.0, $reached, $started);
            $result = $this->wake((int)$d['user_id']);
            $woke += $result['skipped'] === null ? 1 : 0;
            $played += $result['played'];
        }
        $answered = 0;
        try {
            $answered = $this->chat->run(false)['replied'];
        } catch (\Throwable $e) {
            error_log('RealmForge: the computer players\' messages failed: ' . $e->getMessage());
        }
        if ($housekeeping) {
            $this->db->execute('DELETE FROM computer_activity WHERE day < :day',
                ['day' => (int)gmdate('Ymd', $this->clock->now() - self::KEEP_DAYS * 86400)]);
            $this->llm->log()->prune();
        }
        return "founded {$top['founded']}, took out {$top['left']}, woke $woke player(s) for $played move(s), answered $answered message(s)";
    }

    /**
     * Wait until $target seconds after the start of a run (never more than SPREAD_SECONDS), counting the pauses so far as time spent
     * even where a test's sleep does not really wait.
     * @param ?\Closure(float):void $sleep
     * @return float how far into the run it is now
     */
    private static function pause(?\Closure $sleep, float $target, float $reached, float $started): float
    {
        $target = min(self::SPREAD_SECONDS, $target);
        $wait = $target - max($reached, microtime(true) - $started);
        if ($sleep === null || $wait <= 0) {
            return $reached;
        }
        $sleep($wait);
        return $target;
    }

    /**
     * The command-line worker's run (bin/computer_players.php): play the players the model may play and that are due (or that the admin
     * woke), and answer their messages. It writes its heartbeat first and after each player, so the scheduler knows it is alive, and
     * takes a named lock so two runs never play a player twice. Only from the command line. With a $sleep each player is played at its
     * own wake time, as in run().
     * @param ?\Closure(float):void $sleep waits that many seconds
     * @return string what was done
     * @throws \LogicException when not run from the command line
     */
    public function runWorker(?\Closure $sleep = null): string
    {
        $this->llm->requireCli();
        if ((int)$this->db->fetchValue('SELECT GET_LOCK(:n, 0)', ['n' => self::WORKER_LOCK]) !== 1) {
            return 'another run is still going';
        }
        try {
            $beat = $this->llm->settings();
            $beat->beat();
            if ($this->game->rounds()->current() === null) {
                return 'no round';
            }
            $started = microtime(true);
            $played = 0;
            $woke = 0;
            $now = $this->clock->now();
            $due = $this->db->fetchAll(
                'SELECT * FROM computer_players WHERE retired_at IS NULL AND llm = 1 AND ((next_wake_at IS NOT NULL AND next_wake_at <= :until) OR llm_wake_at IS NOT NULL)
                 ORDER BY (llm_wake_at IS NULL), next_wake_at, user_id LIMIT 200',
                ['until' => $now + ($sleep === null ? 0 : self::SPREAD_SECONDS)]
            );
            // an admin's Wake now is played at once; the others each at their own second
            $timed = [];
            foreach ($due as $d) {
                if ($d['llm_wake_at'] === null) {
                    $timed[(int)$d['user_id']] = (int)$d['next_wake_at'];
                }
            }
            $when = $sleep === null ? [] : ComputerSchedule::spread($timed, $now, self::SPREAD_SECONDS, $this->random);
            if ($when !== []) {
                usort($due, static fn(array $a, array $b): int => ($when[(int)$a['user_id']] ?? -1.0) <=> ($when[(int)$b['user_id']] ?? -1.0));
            }
            $reached = 0.0;
            foreach ($due as $d) {
                if ($woke >= $this->settings->get()['batch'] || microtime(true) - $started > self::WORKER_RUN_SECONDS) {
                    break;
                }
                $reached = self::pause($sleep, $when[(int)$d['user_id']] ?? 0.0, $reached, $started);
                $force = $d['llm_wake_at'] !== null;
                $this->db->execute('UPDATE computer_players SET llm_wake_at = NULL WHERE user_id = :id', ['id' => (int)$d['user_id']]);
                if ($this->llm->blocked($d) !== null) {
                    continue;   // the scheduler plays it with the built-in strategy
                }
                $result = $this->wake((int)$d['user_id'], $force, true);
                $woke += $result['skipped'] === null ? 1 : 0;
                $played += $result['played'];
                $beat->beat();
            }
            $answered = 0;
            try {
                $answered = $this->chat->run(true)['replied'];
            } catch (\Throwable $e) {
                error_log('RealmForge: the computer players\' chat failed: ' . $e->getMessage());
            }
            $beat->beat();
            return "played $woke player(s) with the model for $played move(s), answered $answered message(s)";
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(:n)', ['n' => self::WORKER_LOCK]);
        }
    }

    /**
     * The admin's Wake now for a player the worker plays: ask the worker to play it at its next run.
     * @return bool false when the worker does not play it (the model may not, or the worker is quiet): the caller wakes it itself
     * @throws GameError no_computer
     */
    public function queueWake(int $userId): bool
    {
        $row = $this->row($userId);
        if ($row === null || $row['retired_at'] !== null) {
            throw new GameError('no_computer');
        }
        if (!$this->llm->handledByWorker($row)) {
            return false;
        }
        $this->llm->queue($userId);
        return true;
    }

    // ------------------------------------------------------------------ what the admin sees

    /**
     * One player's row, or null.
     * @return array<string,mixed>|null
     */
    public function row(int $userId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM computer_players WHERE user_id = :id', ['id' => $userId]);
    }

    /**
     * Every computer player not taken out, oldest first, for the admin's page: its account, how it plays, when it last woke and
     * will next, the day's plan (`plan`: the window, the sessions, whether it is a day off, an extra session; null before its first wake), what it did today (UTC day) and what it has in the running round, and for the language model: whether its switch is
     * on, its own model, why the model may not play it now (`llm_blocked`, see ComputerLlm::blocked(); null when it may), what it spent
     * today in millionths of a dollar, its failures in a row and whether the admin has asked the worker to play it.
     * @return list<array{user_id:int, username:string, personality:string, difficulty:string, manual:bool, timezone:string,
     *     play_start:int, play_hours:int, plan:?Plan, last_wake_at:?int, next_wake_at:?int, wakes:int, actions:int, wakes_today:int,
     *     actions_today:int, refused_today:int, llm:bool, model:?string, llm_blocked:?string, llm_spent:int, llm_failures:int,
     *     llm_queued:bool, banned:bool, place:?array{name:string, status:string, score:?int}}>
     */
    public function rows(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT c.*, u.username, u.banned, a.wakes AS wakes_today, a.actions AS actions_today, a.refused AS refused_today
             FROM computer_players c JOIN users u ON u.user_id = c.user_id
             LEFT JOIN computer_activity a ON a.user_id = c.user_id AND a.day = :day
             WHERE c.retired_at IS NULL ORDER BY c.user_id',
            ['day' => (int)gmdate('Ymd', $this->clock->now())]
        );
        $places = $this->host->computerSummary(array_map(static fn(array $r): int => (int)$r['user_id'], $rows));
        $spent = $this->llm->log()->perPlayerToday();
        return array_map(fn(array $r): array => ['user_id' => (int)$r['user_id'], 'username' => (string)$r['username'],
            'personality' => (string)$r['personality'], 'difficulty' => (string)$r['difficulty'], 'manual' => (int)$r['manual'] === 1,
            'timezone' => (string)$r['timezone'], 'play_start' => (int)$r['play_start'], 'play_hours' => (int)$r['play_hours'],
            'plan' => self::planOf($r), 'last_wake_at' => $r['last_wake_at'] === null ? null : (int)$r['last_wake_at'],
            'next_wake_at' => $r['next_wake_at'] === null ? null : (int)$r['next_wake_at'],
            'wakes' => (int)$r['wakes'], 'actions' => (int)$r['actions'], 'wakes_today' => (int)($r['wakes_today'] ?? 0),
            'actions_today' => (int)($r['actions_today'] ?? 0), 'refused_today' => (int)($r['refused_today'] ?? 0),
            'llm' => (int)$r['llm'] === 1, 'model' => $r['model'] === null ? null : (string)$r['model'],
            'llm_blocked' => $this->llm->blocked($r), 'llm_spent' => $spent[(int)$r['user_id']] ?? 0,
            'llm_failures' => (int)$r['llm_failures'], 'llm_queued' => $r['llm_wake_at'] !== null, 'banned' => (int)$r['banned'] === 1,
            'place' => $places[(int)$r['user_id']] ?? null], $rows);
    }

    /**
     * Switch the language model on or off for a player and set its own model (empty: the default).
     * @throws GameError no_computer, bad_model
     */
    public function setLlm(int $userId, bool $on, string $model): void
    {
        $row = $this->row($userId);
        if ($row === null || $row['retired_at'] !== null) {
            throw new GameError('no_computer');
        }
        $model = trim($model);
        if ($model !== '' && preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,95}$#', $model) !== 1) {
            throw new GameError('bad_model');
        }
        $this->db->execute('UPDATE computer_players SET llm = :on, model = :m, llm_failures = 0, llm_retry_at = NULL WHERE user_id = :id',
            ['on' => $on ? 1 : 0, 'm' => $model === '' ? null : $model, 'id' => $userId]);
    }
}

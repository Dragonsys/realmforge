<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ApiTokens;
use RealmForge\Core\Clock;
use RealmForge\Core\ComputerSchedule;
use RealmForge\Core\ComputerSettings;
use RealmForge\Core\GameError;
use RealmForge\Core\Players;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Computer players (#73, batch 1; docs/CORE_SPEC.md#computer-players), against a real database, on the `test` ruleset: the
 * accounts nobody can sign in to, founding, the target count and its top-up, removing, a session of real moves through the game's
 * own actions for every personality, refusals, the rule that people may not attack them when the admin says so, the disclosure line
 * and the ruleset's `computer` section. T0 is 08:00 UTC.
 */
final class ComputerPlayersTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const CALM = '{"drift_hours":0,"length_percent":0,"session_drift":0,"day_off_percent":0,"extra_percent":0}';
    private const HOUR = 3600;

    private Clock $clock;
    private Game $game;

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['DELETE FROM rounds', 'DELETE FROM users', 'DELETE FROM scheduler_tasks', "DELETE FROM settings WHERE name LIKE 'computer%'"] as $sql) {
            $db->execute($sql);
        }
        $this->clock = new Clock(self::T0);
        $this->calm();
        $this->play(self::config());
    }

    /** The daily rhythm held still (no drift, no day off, no extra session), so these tests find a player awake in its usual hours. */
    private function calm(): void
    {
        $this->db()->execute("INSERT INTO settings (name, value, updated_at) VALUES ('computer', :v, 0) ON DUPLICATE KEY UPDATE value = :v2",
            ['v' => self::CALM, 'v2' => self::CALM]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string,mixed> $computer the ruleset's `computer` section
     * @return array<string,mixed>
     */
    private static function config(array $computer = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        if ($computer !== []) {
            $c['computer'] = $computer;
        }
        return $c;
    }

    /** @param array<string,mixed> $config */
    private function play(array $config, ?int $seed = 7): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, new SeededRandom($seed ?? 7));
        $this->game->rounds->start('Round 1', 30);
    }

    /** @param array<string,mixed> $values */
    private function settings(array $values): void
    {
        $s = $this->game->computers->settings();
        $now = $s->get();
        $form = ['target' => (string)$now['target'], 'batch' => (string)$now['batch'], 'max_actions' => (string)$now['max_actions'],
            'model' => '', 'attackable' => $now['attackable'] ? '1' : '0', 'churn' => $now['churn'] ? '1' : '0',
            'disclosure' => $now['disclosure'] ? '1' : '0', 'llm' => '0'];
        foreach ($now['mix'] as $k => $w) {
            $form['mix_' . $k] = (string)$w;
        }
        foreach ($now['difficulties'] as $k => $w) {
            $form['difficulties_' . $k] = (string)$w;
        }
        $form = array_replace($form, array_map('strval', $values));
        foreach (['attackable', 'churn', 'disclosure', 'llm'] as $flag) {
            if ($form[$flag] === '0') {
                unset($form[$flag]);
            }
        }
        $this->assertSame([], $s->save($form));
    }

    private function empireOf(int $userId): \RealmForge\Engine\Empire
    {
        $round = $this->game->rounds->current();
        $e = $this->game->store->forPlayer($round['round_id'], $userId);
        $this->assertTrue($e !== null, 'the computer player has an empire');
        return $e;
    }

    /** Spend turns so the empire is out of protection. */
    private function unprotect(int $userId): void
    {
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $this->empireOf($userId)->id]);
    }

    // ------------------------------------------------------------------ the accounts

    public function testAComputerAccountLooksOrdinaryButNobodyCanSignInToIt(): void
    {
        $id = $this->game->computers->add('builder', 'normal');
        $user = $this->db()->fetchOne('SELECT * FROM users WHERE user_id = :id', ['id' => $id]);
        $this->assertSame(1, (int)$user['computer']);
        $this->assertTrue(str_ends_with((string)$user['email'], '.invalid'), 'the email can never receive mail');
        $this->assertTrue(preg_match(Players::NAME_PATTERN, (string)$user['username']) === 1, 'an ordinary player name');
        $this->assertFalse(str_contains(strtolower((string)$user['username']), 'computer'), 'the name gives nothing away');
        $this->assertSame(null, $this->game->players->authenticate((string)$user['username'], ''));
        $this->assertSame(null, $this->game->players->authenticate((string)$user['email'], (string)$user['password_hash']));
        $this->assertSame(null, $this->game->players->find($id), 'no session can belong to it');
        $this->assertTrue($this->game->players->isComputer($id));
        $this->assertThrows(GameError::class, fn() => $this->game->players->resetPassword($id));
        $tokens = new ApiTokens($this->db(), $this->clock);
        $token = $tokens->create($id, 'x');
        $this->assertSame(null, $tokens->authenticate($token['token']), 'an API token for it does not work');
        $this->assertTrue($this->game->players->get($id)['computer']);
        $human = $this->game->players->register('annie', 'annie@example.test', 'password-123');
        $this->assertFalse($this->game->players->get($human)['computer']);
        $this->assertSame($human, $this->game->players->authenticate('annie', 'password-123'));
    }

    // ------------------------------------------------------------------ founding, top-up, removing

    public function testAddFoundsAnEmpireInTheRunningRound(): void
    {
        $id = $this->game->computers->add('raider', 'hard', true);
        $e = $this->empireOf($id);
        $this->assertTrue($e->inPlay());
        $row = $this->game->computers->row($id);
        $this->assertSame('raider', $row['personality']);
        $this->assertSame('hard', $row['difficulty']);
        $this->assertSame(1, (int)$row['manual']);
        $this->assertSame(0, (int)$row['llm']);
        $this->assertThrows(GameError::class, fn() => $this->game->computers->add('wizard'), 'an unknown personality');
        $this->assertThrows(GameError::class, fn() => $this->game->computers->add('builder', 'godlike'), 'an unknown difficulty');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1'), 'a refused add leaves no account');
    }

    /** The `test` ruleset with its sign-up choices and new-empire state changed, the way a ruleset's own class may. */
    private function playClass(?\Closure $choices, ?\Closure $newEmpire = null): void
    {
        $ruleset = new class (self::config(), $choices, $newEmpire) extends ConfigRuleset {
            public function __construct(array $config, private ?\Closure $choices, private ?\Closure $newEmpire)
            {
                parent::__construct($config);
            }

            public function newEmpireChoices(): array
            {
                return $this->choices !== null ? ($this->choices)(parent::newEmpireChoices()) : parent::newEmpireChoices();
            }

            public function newEmpire(array $choices): \RealmForge\Engine\EmpireState
            {
                return $this->newEmpire !== null ? ($this->newEmpire)($choices) : parent::newEmpire($choices);
            }
        };
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, new SeededRandom(7));
        $this->game->rounds->start('Round 1', 30);
    }

    public function testAFailureWhileFoundingLeavesNoAccountAndNoRow(): void
    {
        // an error that is not a GameError, from the ruleset's own code, after the account and its row were written
        $this->playClass(null, static function (array $choices): never {
            throw new \RuntimeException('the ruleset broke');
        });
        $this->assertThrows(\RuntimeException::class, fn() => $this->game->computers->add('builder', 'normal', true), 'the failure is not hidden');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1'), 'no ghost account');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM computer_players'), 'and no row');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empires'), 'and no empire');
    }

    public function testAFailureWritingTheRowLeavesNoAccountEither(): void
    {
        $this->db()->execute('CREATE TRIGGER trg_computer_refuse BEFORE INSERT ON computer_players FOR EACH ROW
            SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'refused by the test\'');
        try {
            $this->assertThrows(\Throwable::class, fn() => $this->game->computers->add('builder', 'normal', true));
        } finally {
            $this->db()->execute('DROP TRIGGER trg_computer_refuse');
        }
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1'), 'no ghost account');
        $this->assertSame(1, $this->game->computers->add('builder', 'normal', true) > 0 ? 1 : 0, 'and the next add works');
    }

    public function testSignUpChoicesKeyedByNameAreOfferedAndAChoiceWithNoOptionsIsSkipped(): void
    {
        // the options of a choice may be keyed by name (not a list), and a choice may have none to offer
        $this->playClass(static fn(array $own): array => ['race' => ['h' => 'human', 'e' => 'elf', 'd' => 'dwarf'], 'banner' => []] + $own);
        $races = [];
        for ($i = 0; $i < 12; $i++) {
            $id = $this->game->computers->add('builder', 'normal', true);
            $races[$this->empireOf($id)->state->race ?? ''] = true;
        }
        $this->assertTrue(array_diff(array_keys($races), ['human', 'elf', 'dwarf']) === [], 'every race founded is one the ruleset offers: ' . implode(',', array_keys($races)));
        $this->assertTrue(count($races) > 1, 'the choice is spread over the options');
    }

    public function testARulesetWithNoTickIsNotAskedToSpendTurns(): void
    {
        // a clock with no tick (pace.clock.tick false) refuses `turns`: a session must not try it every time
        $this->play(require __DIR__ . '/../rulesets/clock.php');
        $id = $this->game->computers->add('builder', 'hard');
        $this->unprotect($id);
        for ($i = 0; $i < 6; $i++) {
            $r = $this->game->computers->wake($id, true);
            $this->assertSame(null, $r['error']);
            $this->assertSame([], array_values(array_filter($r['notes'], static fn(string $n): bool => str_contains($n, 'turns'))),
                'no move on turns: ' . implode('; ', $r['notes']));
        }
    }

    public function testTheTargetIsFilledOnceAndTheAdminsHandsAreNotCounted(): void
    {
        $c = $this->game->computers;
        $this->assertSame(['founded' => 0, 'left' => 0], $c->topUp(), 'the target is 0 by default');
        $this->assertFalse($c->present());
        $this->settings(['target' => 3]);
        $this->assertTrue($c->present());
        $c->add('builder', 'easy', true);
        $this->assertSame(['founded' => 3, 'left' => 0], $c->topUp());
        $this->assertCount(4, $c->rows());
        // with churn off nothing is replaced: the round was filled once
        $victim = (int)$this->db()->fetchValue('SELECT user_id FROM computer_players WHERE manual = 0 ORDER BY user_id LIMIT 1');
        $c->remove($victim);
        $this->assertSame(['founded' => 0, 'left' => 0], $c->topUp());
        $this->assertCount(3, $c->rows());
        // a lowered target takes the newest engine-added one out
        $this->settings(['target' => 1]);
        $this->assertSame(1, $c->topUp()['left']);
        $this->assertCount(2, $c->rows());
    }

    public function testChurnReplacesAFallenPlayer(): void
    {
        $c = $this->game->computers;
        $this->settings(['target' => 2, 'churn' => 1]);
        $this->assertSame(2, $c->topUp()['founded']);
        $this->assertCount(2, $c->rows());
        $gone = (int)$this->db()->fetchValue('SELECT user_id FROM computer_players ORDER BY user_id LIMIT 1');
        $c->remove($gone);
        $this->clock->set(self::T0 + 3 * self::HOUR);
        for ($i = 0; $i < 12 && count($c->rows()) < 2; $i++) {
            $c->topUp();
        }
        $this->assertCount(2, $c->rows(), 'the one that went was replaced');
    }

    public function testRemoveMakesTheEmpireAbdicateAndKeepsTheName(): void
    {
        $c = $this->game->computers;
        $id = $c->add('turtle', 'normal');
        $name = $this->empireOf($id)->name;
        $c->remove($id);
        $this->assertFalse($this->empireOf($id)->inPlay(), 'the empire left the round');
        $this->assertSame('abdicated', $this->empireOf($id)->outReason);
        $this->assertSame($name, $this->empireOf($id)->name, 'the standings keep the name');
        $this->assertSame([], $c->rows());
        $this->assertThrows(GameError::class, fn() => $c->remove($id), 'a second removal');
        $this->assertThrows(GameError::class, fn() => $c->wake($id, true), 'a removed player does not wake');
    }

    // ------------------------------------------------------------------ playing

    public function testASessionPlaysRealMovesForEveryPersonalityAndDifficulty(): void
    {
        $c = $this->game->computers;
        foreach (EmpireStrategy::personalities() as $i => $personality) {
            foreach (ComputerSettings::DIFFICULTIES as $difficulty) {
                $id = $c->add($personality, $difficulty);
                $this->unprotect($id);
                $before = $this->empireOf($id);
                $this->assertSame(null, $before->lastTurnAt, 'it has not played yet');
                $this->clock->set(self::T0 + (1 + $i) * self::HOUR);
                $r = $c->wake($id, true);
                $this->assertSame(null, $r['error'], "$personality/$difficulty: no error");
                $this->assertSame(null, $r['skipped'], "$personality/$difficulty: it played");
                $this->assertTrue($r['played'] > 0, "$personality/$difficulty played at least one move");
                $after = $this->empireOf($id);
                $this->assertTrue($after->lastTurnAt !== null, "$personality/$difficulty: last_turn_at was set");
                $this->assertTrue($after->turns < $before->turns, "$personality/$difficulty spent turns");
                $row = $c->row($id);
                $this->assertSame(1, (int)$row['wakes']);
                $this->assertSame($r['played'], (int)$row['actions']);
                $today = $this->db()->fetchOne('SELECT * FROM computer_activity WHERE user_id = :id', ['id' => $id]);
                $this->assertSame($r['played'], (int)$today['actions']);
                $this->assertSame($r['refused'], (int)$today['refused']);
                $this->assertTrue($row['next_wake_at'] !== null);
            }
        }
    }

    public function testAnEmpireThatKeepsPlayingStaysHealthyOverADay(): void
    {
        $c = $this->game->computers;
        $id = $c->add('builder', 'hard');
        $this->unprotect($id);
        $start = $this->empireOf($id);
        for ($h = 1; $h <= 24; $h++) {
            $this->clock->set(self::T0 + $h * self::HOUR);
            $this->game->turns->accrue(1);
            $r = $c->wake($id, true);
            $this->assertSame(null, $r['error'], "hour $h");
        }
        $end = $this->empireOf($id);
        $this->assertTrue($end->inPlay());
        $this->assertTrue($end->score >= $start->score, 'a hard builder does not shrink over a day');
    }

    public function testASessionStopsAtTheMoveLimit(): void
    {
        $this->settings(['max_actions' => 5]);
        $id = $this->game->computers->add('raider', 'normal');
        $this->unprotect($id);
        $this->assertTrue($this->game->computers->wake($id, true)['played'] <= 5);
    }

    public function testAnAsleepPlayerDoesNotPlayUnlessWokenByHand(): void
    {
        $c = $this->game->computers;
        $id = $c->add('trader', 'normal');
        $this->unprotect($id);
        $this->db()->execute('UPDATE computer_players SET timezone = :tz, play_start = 3, play_hours = 4 WHERE user_id = :id',
            ['tz' => 'UTC', 'id' => $id]);   // awake 03:00 to 07:00 UTC; it is 08:00
        $this->assertSame('asleep', $c->wake($id)['skipped']);
        $this->assertSame(null, $c->wake($id, true)['skipped'], 'the admin may wake it at any hour');
        $this->db()->execute('UPDATE users SET banned = 1 WHERE user_id = :id', ['id' => $id]);
        $this->assertSame('banned', $c->wake($id, true)['skipped']);
    }

    public function testARefusedMoveIsHandledAndNotRepeated(): void
    {
        $c = $this->game->computers;
        $id = $c->add('builder', 'normal');
        $this->unprotect($id);
        // no gold at all: whatever it tries to buy is refused, and the session ends without an error
        $this->db()->execute('UPDATE empire_resources SET amount = 0 WHERE empire_id = :id',
            ['id' => $this->empireOf($id)->id]);
        $r = $c->wake($id, true);
        $this->assertSame(null, $r['error']);
        $this->assertTrue($r['played'] + $r['refused'] <= $this->game->computers->settings()->get()['max_actions'] * 2);
        $this->assertTrue($this->empireOf($id)->inPlay());
    }

    public function testTheTimedTaskWakesDuePlayersInABatch(): void
    {
        $c = $this->game->computers;
        $this->settings(['target' => 4, 'batch' => 2]);
        $this->assertSame(4, $c->topUp()['founded']);
        $this->db()->execute('UPDATE computer_players SET timezone = :tz, play_start = 0, play_hours = 24, next_wake_at = :t', ['tz' => 'UTC', 't' => self::T0 - 10]);
        $this->assertContains('woke 2', $c->run());
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM computer_players WHERE wakes = 1'));
        $this->assertContains('woke 2', $c->run());
        $this->assertSame(4, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM computer_players WHERE wakes = 1'));
    }

    public function testTheTaskIsRegisteredAndDoesNothingWithoutComputerPlayers(): void
    {
        $scheduler = new \RealmForge\Core\Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertTrue(in_array('computer_players', $scheduler->taskNames(), true), 'registered: ' . implode(',', $scheduler->taskNames()));
        $this->assertSame('no computer players', $this->game->computers->run());
    }

    // ------------------------------------------------------------------ the schedule

    public function testTheRhythmHasATimeZoneAndPlayHours(): void
    {
        $r = ComputerSchedule::roll(new SeededRandom(3));
        $this->assertTrue(in_array($r['timezone'], ComputerSchedule::ZONES, true));
        $this->assertTrue($r['play_hours'] >= 4 && $r['play_hours'] <= 12, 'play hours ' . $r['play_hours']);
        $this->assertTrue($r['sessions'] >= 1);
        // held still (no drift, no day off, no extra session) a day is the usual rhythm
        $calm = ['drift_hours' => 0, 'length_percent' => 0, 'session_drift' => 0, 'day_off_percent' => 0, 'extra_percent' => 0];
        $morning = ComputerSchedule::rollDay(self::T0, ['timezone' => 'UTC', 'play_start' => 6, 'play_hours' => 6, 'sessions' => 3], $calm, new SeededRandom(5));
        $this->assertTrue(ComputerSchedule::awake($morning, self::T0), '08:00 is inside 06:00 to 12:00');
        $afternoon = ComputerSchedule::rollDay(self::T0, ['timezone' => 'UTC', 'play_start' => 12, 'play_hours' => 6, 'sessions' => 3], $calm, new SeededRandom(5));
        $this->assertFalse(ComputerSchedule::awake($afternoon, self::T0), '08:00 is outside 12:00 to 18:00');
        $rhythm = ['timezone' => 'UTC', 'play_start' => 12, 'play_hours' => 6, 'sessions' => 3];
        [, $next] = ComputerSchedule::nextWake(self::T0, $afternoon, $rhythm, $calm, new SeededRandom(5));
        $this->assertTrue($next > self::T0, 'the next wake is later');
        $this->assertTrue(ComputerSchedule::sessionsLeft($morning, self::T0) >= 1);
    }

    // ------------------------------------------------------------------ attacks on them

    public function testPeopleMayAttackThemUnlessTheAdminSaysNot(): void
    {
        $c = $this->game->computers;
        $bot = $c->add('turtle', 'normal');
        $this->unprotect($bot);
        $human = $this->game->players->register('annie', 'annie@example.test', 'password-123');
        $mine = $this->game->empires->create($this->game->rounds->current()['round_id'], $human, 'Annieland', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $mine->id]);
        $botEmpire = $this->empireOf($bot);
        $listed = static fn(array $rows): array => array_column($rows, 'empire_id');
        $filters = \RealmForge\Engine\Targets::filters([], 'rank');
        $this->assertTrue(in_array($botEmpire->id, $listed($this->game->targets->list($this->empireOf($human), $filters)), true), 'listed by default');
        $this->settings(['attackable' => 0]);
        $this->assertFalse(in_array($botEmpire->id, $listed($this->game->targets->list($this->empireOf($human), $filters)), true), 'left out when attacks are off');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->combat->check($this->empireOf($human), $botEmpire, 'raid'), 'an attack is refused');
        $this->assertSame('no_target', $e->key);
        // the other way round is allowed: a computer player may act on a person
        $this->assertTrue(in_array($mine->id, $listed($this->game->targets->list($botEmpire, $filters)), true));
        $this->settings(['attackable' => 1]);
        $this->assertTrue(in_array($botEmpire->id, $listed($this->game->targets->list($this->empireOf($human), $filters)), true));
    }

    // ------------------------------------------------------------------ the disclosure line

    public function testTheDisclosureLineShowsOnlyWhenThereAreComputerPlayersAndItIsOn(): void
    {
        $c = $this->game->computers;
        $this->assertFalse($c->disclosed(), 'no computer players, nothing to say');
        $this->settings(['target' => 1]);
        $this->assertTrue($c->disclosed());
        $lang = new \RealmForge\Core\Lang('test');
        $line = $lang->t('computer.disclosure');
        $this->assertTrue(str_contains($line, 'computer'), $line);
        $this->assertFalse(str_contains($line, '{'), 'every placeholder is filled: ' . $line);
        $this->settings(['disclosure' => 0]);
        $this->assertFalse($c->disclosed());
    }

    public function testTheSettingsAreCheckedAndKeptApartFromTheSettingsPage(): void
    {
        $s = $this->game->computers->settings();
        $this->assertSame(0, $s->get()['target']);
        $this->assertSame([], $s->save(['target' => '3', 'batch' => '5', 'max_actions' => '40', 'mix_builder' => '1', 'difficulties_easy' => '1']));
        $this->assertSame(3, $s->get()['target']);
        $this->assertSame(1, $s->get()['mix']['builder']);
        $bad = $s->save(['target' => '-1', 'batch' => '5', 'max_actions' => '40', 'mix_builder' => '0', 'difficulties_easy' => '1']);
        $this->assertTrue(isset($bad['target']), 'a negative target');
        $this->assertTrue(isset($bad['mix']), 'a mix with no weight');
        $this->assertSame(3, $s->get()['target'], 'a bad form stores nothing');
        (new \RealmForge\Core\Settings($this->db(), $this->clock))->reset();
        $this->assertSame(3, (new ComputerSettings($this->db(), $this->clock, static::$config))->get()['target'], 'the settings page reset keeps them');
    }

    // ------------------------------------------------------------------ the ruleset's section

    public function testTheComputerSectionIsChecked(): void
    {
        $schema = new RulesetSchema();
        $this->assertSame([], $schema->validate(self::config()), 'no section is fine');
        $good = ['aggression' => 1.5, 'build_order' => ['farm', 'house'], 'unit_order' => ['soldier'],
            'personalities' => ['raider' => ['aggression' => 2, 'priorities' => ['attack' => 8, 'build' => 1]]],
            'names' => ['players' => ['Alder', 'Birch'], 'empires' => ['Northreach', 'The Grey Fells']]];
        $this->assertSame([], $schema->validate(self::config($good)));
        $cases = [
            'an unknown key' => ['speed' => 3],
            'a bad aggression' => ['aggression' => 9],
            'an unknown personality' => ['personalities' => ['pirate' => ['aggression' => 1]]],
            'an unknown activity' => ['personalities' => ['raider' => ['priorities' => ['sing' => 3]]]],
            'a weight out of range' => ['personalities' => ['raider' => ['priorities' => ['attack' => 99]]]],
            'an unknown building' => ['build_order' => ['castle']],
            'an unknown unit' => ['unit_order' => ['dragon']],
            'a bad strategy class' => ['strategy' => 'not a class'],
            'a bad player name' => ['names' => ['players' => ['!']]],
        ];
        foreach ($cases as $what => $computer) {
            $this->assertTrue($schema->validate(self::config($computer)) !== [], "$what is refused");
        }
    }

    public function testARulesetsTuningReachesTheStrategy(): void
    {
        $config = self::config(['aggression' => 0, 'personalities' => ['raider' => ['aggression' => 0]]]);
        $this->play($config);
        $this->assertSame(0.0, (new ConfigRuleset($config))->computer()['aggression']);
        $this->assertSame(1.0, (new ConfigRuleset(self::config()))->computer()['aggression'], 'the default');
        $id = $this->game->computers->add('raider', 'hard');
        $this->unprotect($id);
        $r = $this->game->computers->wake($id, true);
        $this->assertSame(null, $r['error']);
        foreach ($r['notes'] as $note) {
            $this->assertFalse(str_starts_with($note, 'attack:'), 'a raider with no aggression never attacks: ' . $note);
        }
    }
}

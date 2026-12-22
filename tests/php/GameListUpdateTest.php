<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\GameSchedule;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The game updating the game list by itself (docs/GAME_LIST.md, "When the game updates the list", #282), on the `test` ruleset with a
 * fake list: a round that starts (by hand and on its own), ends (by hand and when its time is up) or is renamed sends one update
 * after the change has committed, nothing is sent while the game is not listed, several changes send once, a change that rolls
 * back sends nothing, and a list that is down or unhappy never undoes the change. Needs the test database server.
 */
final class GameListUpdateTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 86400;
    private const LIST = 'https://games.dragonsys.org';
    private const GAME = 'https://rf.dragonroost.org';

    private Clock $clock;
    private FakeListTransport $list;
    private GameListRegistrar $registrar;
    private Game $game;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $db->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListSettings::NAME, 'b' => GameListRegistrar::NAME]);
        $this->clock = new Clock(self::T0);
    }

    /** A game that tells a registrar with a fake list (the game's address is $appUrl). @param array<string,mixed> $rounds the rounds settings */
    private function play(bool $listed = true, array $rounds = [], string $appUrl = self::GAME, ?ProbeListTransport $probe = null): void
    {
        if ($listed) {
            $problems = (new GameListSettings($this->db(), $this->clock))->save(['enabled' => '1', 'description' => 'A calm round.',
                'show_players' => '1', 'show_active_players' => '1', 'address' => self::LIST]);
            $this->assertSame([], $problems);
        }
        $this->list = new FakeListTransport();
        $this->registrar = new GameListRegistrar($this->db(), $this->clock, $probe ?? $this->list,
            new GameListSettings($this->db(), $this->clock), $appUrl);
        $ruleset = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        $config = ['rounds' => $rounds + (static::$config['rounds'] ?? [])] + static::$config;
        $this->game = new Game($this->db(), $ruleset, $config, $this->clock, new FixedRandom());
        $this->registrar->watch($this->game);
    }

    public function testAStartedRoundUpdatesTheListOnceItHasCommitted(): void
    {
        $probe = new ProbeListTransport($this->db());
        $this->play(true, [], self::GAME, $probe);
        $this->game->rounds()->start('Spring', 30);

        $this->assertSame(1, $probe->calls, 'one update');
        $this->assertSame([false], $probe->inTransaction, 'sent after the commit, never inside the transaction');
        $this->assertTrue($this->game->rounds()->current() !== null, 'the round is running');
    }

    public function testTheUpdateIsTheRegistrationTheAdminSendsAndItsResultIsKept(): void
    {
        $this->play();
        $this->game->rounds()->start('Spring', 30);

        $this->assertSame(1, count($this->list->calls));
        $call = $this->list->calls[0];
        $this->assertSame(self::LIST . '/register', $call['url']);
        $this->assertSame('url=' . rawurlencode(self::GAME), $call['body']);
        $this->assertSame(GameListRegistrar::CHANGE_TIMEOUT, $call['timeout']);
        $this->assertTrue($call['timeout'] <= GameListRegistrar::TIMEOUT, 'the wait is short');
        $last = $this->registrar->last();
        $this->assertTrue($last !== null && $last['ok'] && $last['action'] === 'register' && $last['status'] === 'updated', 'the page shows it');
        $this->assertSame(self::T0, $last['at'] ?? null);
    }

    public function testNothingIsSentWhileTheGameIsNotListed(): void
    {
        foreach ([false, true] as $off) {
            $this->setUp();
            $this->play(false);
            if ($off) {
                // turned on, but with no description: the game is not listed
                $this->db()->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, 1)',
                    ['n' => GameListSettings::NAME, 'v' => '{"enabled":true,"description":"","address":"' . self::LIST . '"}']);
            }
            $id = $this->game->rounds()->start('Quiet', 30);
            $this->game->rounds()->rename($id, 'Quieter');
            $this->game->rounds()->end($id);
            $this->assertSame([], $this->list->calls, 'no update ' . ($off ? 'with no description' : 'with the listing off'));
            $this->assertTrue($this->registrar->last() === null, 'no result is kept');
        }
    }

    public function testNothingIsSentWhenTheGameDoesNotKnowItsOwnAddress(): void
    {
        $this->play(true, [], '');
        $this->game->rounds()->start('Spring', 30);
        $this->assertSame([], $this->list->calls);
        $this->assertTrue($this->registrar->last() === null, 'the admin\'s own save says why; an update stays quiet');
    }

    public function testEndingARoundByHandAndByItsTimeEachUpdateTheList(): void
    {
        $this->play();
        $id = $this->game->rounds()->start('Spring', 10);
        $this->assertSame(1, count($this->list->calls));

        $this->assertTrue($this->game->rounds()->end($id));
        $this->assertSame(2, count($this->list->calls), 'the admin ended it');
        $this->assertFalse($this->game->rounds()->end($id), 'ending it again changes nothing');
        $this->assertSame(2, count($this->list->calls), '... and tells nobody');

        $this->game->rounds()->start('Summer', 10);
        $this->assertSame(3, count($this->list->calls));
        $this->clock->set(self::T0 + 11 * self::DAY);
        $this->assertSame(1, $this->game->rounds()->endDue());
        $this->assertSame(4, count($this->list->calls), 'its time was up');
    }

    public function testARoundThatStartsOnItsOwnUpdatesTheList(): void
    {
        $this->play(true, ['auto_start' => true, 'pause_hours' => 0]);
        $this->game->rounds()->start('Spring', 10);
        $this->clock->set(self::T0 + 11 * self::DAY);
        $this->game->rounds()->endDue();
        $before = count($this->list->calls);
        $this->assertTrue($this->game->rounds()->startDue() !== null, 'the next round started');
        $this->assertSame($before + 1, count($this->list->calls));
    }

    public function testRenamingARoundUpdatesTheListOnlyWhenTheNameChanges(): void
    {
        $this->play();
        $id = $this->game->rounds()->start('Spring', 30);
        $before = count($this->list->calls);

        $this->game->rounds()->rename($id, 'The Long Winter');
        $this->assertSame($before + 1, count($this->list->calls));
        $this->assertSame('The Long Winter', $this->game->rounds()->current()['name'] ?? null);

        $this->game->rounds()->rename($id, 'The Long Winter');
        $this->assertSame($before + 1, count($this->list->calls), 'the same name changes nothing');
    }

    public function testAStartThatIsRefusedSendsNothing(): void
    {
        $this->play();
        $this->game->rounds()->start('Spring', 30);
        $before = count($this->list->calls);
        $this->assertThrows(\RealmForge\Core\GameError::class, fn() => $this->game->rounds()->start('Again', 30), 'a round is running already');
        $this->assertSame($before, count($this->list->calls));
    }

    public function testSeveralChangesInOneTransactionSendOneUpdateAfterTheCommit(): void
    {
        $probe = new ProbeListTransport($this->db());
        $this->play(true, [], self::GAME, $probe);
        $id = $this->game->rounds()->start('Spring', 30);
        $probe->calls = 0;
        $probe->inTransaction = [];

        $this->db()->transaction(function () use ($id, $probe): void {
            $this->game->rounds()->rename($id, 'One');
            $this->game->rounds()->rename($id, 'Two');
            $this->assertSame(0, $probe->calls, 'nothing goes out before the commit');
        });
        $this->assertSame(1, $probe->calls, 'one update for both changes');
        $this->assertSame([false], $probe->inTransaction);
        $this->assertSame('Two', $this->game->rounds()->current()['name'] ?? null);
    }

    public function testAChangeThatRollsBackSendsNothing(): void
    {
        $this->play();
        $id = $this->game->rounds()->start('Spring', 30);
        $before = count($this->list->calls);

        $this->assertThrows(\RuntimeException::class, function () use ($id): void {
            $this->db()->transaction(function () use ($id): void {
                $this->game->rounds()->rename($id, 'Never');
                throw new \RuntimeException('something else went wrong');
            });
        }, 'the transaction fails');
        $this->assertSame($before, count($this->list->calls), 'the update was dropped with the change');
        $this->assertSame('Spring', $this->game->rounds()->current()['name'] ?? null);

        // and the next change still sends: a dropped update leaves nothing behind
        $this->game->rounds()->rename($id, 'Later');
        $this->assertSame($before + 1, count($this->list->calls));
    }

    public function testAListThatIsDownOrUnhappyNeverUndoesOrFailsTheChange(): void
    {
        $this->play();
        $this->list->replies[] = new \RuntimeException('connection refused');
        $id = $this->game->rounds()->start('Spring', 30);
        $this->assertSame('Spring', $this->game->rounds()->current()['name'] ?? null, 'the round started');
        $last = $this->registrar->last();
        $this->assertTrue($last !== null && !$last['ok'] && $last['kind'] === 'unreachable', 'the page shows the list was not reached');

        $this->list->answer(500, '{"ok":false,"error":"We are busy."}');
        $this->game->rounds()->rename($id, 'Renamed');
        $this->assertSame('Renamed', $this->game->rounds()->current()['name'] ?? null, 'the new name stays');
        $last = $this->registrar->last();
        $this->assertTrue($last !== null && !$last['ok'] && $last['kind'] === 'refused' && $last['error'] === 'We are busy.', 'the refusal is kept');

        $this->assertTrue($this->game->rounds()->end($id), 'the round ends');
        $this->assertSame('ended', $this->db()->fetchValue('SELECT status FROM rounds WHERE round_id = :id', ['id' => $id]));
        $last = $this->registrar->last();
        $this->assertTrue($last !== null && $last['ok'], 'a list that is back is reported as it is');
    }

    public function testTheSchedulersRoundTaskSendsOneUpdateForAnEndAndAStart(): void
    {
        $this->play(true, ['auto_start' => true, 'pause_hours' => 0]);
        $this->game->rounds()->start('Spring', 10);
        $before = count($this->list->calls);
        $this->clock->set(self::T0 + 11 * self::DAY);

        $scheduler = GameSchedule::build($this->db(), static::$config, $this->game);
        $this->assertSame('success', $scheduler->forceRun('rounds')['status']);
        $this->assertSame('Round 2', $this->game->rounds()->current()['name'] ?? null, 'the round ended and the next one started');
        $this->assertSame($before + 1, count($this->list->calls), 'one update tells the list how it all ended up');
    }

    public function testAfterCommitRunsAtOnceOutsideATransactionAndDropsWhatThrows(): void
    {
        $db = $this->db();
        $ran = [];
        $db->afterCommit(function () use (&$ran): void {
            $ran[] = 'now';
        }, 'k');
        $this->assertSame(['now'], $ran, 'no transaction: at once');

        $db->afterCommit(static function (): void {
            throw new \RuntimeException('a notice that fails');
        }, 'k');
        $this->assertTrue(true, 'what it throws is dropped');

        $db->transaction(function (Database $db) use (&$ran): void {
            $db->afterCommit(function () use (&$ran): void {
                $ran[] = 'first';
            }, 'same');
            $db->afterCommit(function () use (&$ran): void {
                $ran[] = 'second';
            }, 'same');
            $db->transaction(function (Database $db) use (&$ran): void {
                $db->afterCommit(function () use (&$ran): void {
                    $ran[] = 'inner';
                }, 'inner');
            });
            $this->assertSame(['now'], $ran, 'a joined transaction waits for the outer commit');
        });
        $this->assertSame(['now', 'second', 'inner'], $ran, 'the same key runs once, with the later work');

        $held = [];
        $db->hold(function () use ($db, &$held): void {
            $db->transaction(function (Database $db) use (&$held): void {
                $db->afterCommit(function () use (&$held): void {
                    $held[] = 'a';
                }, 'g');
            });
            $db->transaction(function (Database $db) use (&$held): void {
                $db->afterCommit(function () use (&$held): void {
                    $held[] = 'b';
                }, 'g');
            });
            $this->assertSame([], $held, 'held back until the hold ends');
        });
        $this->assertSame(['b'], $held, 'two transactions, one notice');
    }
}

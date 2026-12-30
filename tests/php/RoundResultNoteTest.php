<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\HomeController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;


/**
 * The note a ruleset can put beside an empire in a finished round's results (#303, `RulesetInterface::resultNote()`),
 * against a real database, on the `test` ruleset: by default nobody gets one; a ruleset that words some empires has the
 * lang key stored in their `round_results` details (and on the winner's Hall of Fame entry), and the past round's page
 * and the Hall of Fame show it, translated and escaped, beside the name. A new human empire has 60 acres.
 */
final class RoundResultNoteTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private static string $dir = '';

    private Game $game;
    private int $round;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rf_resultnote_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/noted');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/noted/en.php', "<?php return ['result.finalist' => 'Finalist <1st>', 'ranking.score' => 'Holdfasts'];");
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/engine/en.php');
        @unlink(self::$dir . '/noted/en.php');
        @rmdir(self::$dir . '/engine');
        @rmdir(self::$dir . '/noted');
        @rmdir(self::$dir);
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $_SESSION = [];
        $_POST = [];
    }

    // ------------------------------------------------------------------ helpers

    /** Start a round on $ruleset with ann and bob (bob is given 10 more acres), and end it, with ann declared the winner when $declare. */
    private function playAndEnd(ConfigRuleset $ruleset, bool $declare = false): void
    {
        $this->game = new Game($this->db(), $ruleset, static::$config, new Clock(self::T0));
        $this->round = $this->game->rounds->start('Round 1', 30);
        foreach (['ann', 'bob'] as $name) {
            $user = $this->game->players->register($name, "$name@example.test", 'password-123');
            $e = $this->game->empires->create($this->round, $user, ucfirst($name) . 'ria', ['race' => 'human']);
            if ($name === 'bob') {
                $this->game->empires->change($e->id, static function (Empire $x): void {
                    $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + 10] + $x->state->land]);
                });
            }
        }
        if ($declare) {
            $this->db()->execute('UPDATE rounds SET winner_id = (SELECT empire_id FROM empires WHERE round_id = :r AND name = :n) WHERE round_id = :r2',
                ['r' => $this->round, 'r2' => $this->round, 'n' => 'Annria']);
        }
        $this->assertTrue($this->game->rounds->end($this->round));
    }

    /** A ruleset that notes every empire with more than 60 acres as a finalist. */
    private function noting(): ConfigRuleset
    {
        return new class (require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public int $asked = 0;

            public function resultNote(EmpireState $s): ?string
            {
                $this->asked++;
                return array_sum($s->land) > 60 ? 'result.finalist' : null;
            }
        };
    }

    /** The home controller on a view that speaks the ruleset language $ruleset. */
    private function home(string $ruleset): HomeController
    {
        $lang = new Lang($ruleset, 'en', self::$dir);
        $view = new View(['config' => static::$config, 'csrf' => new Csrf(new Session()), 'gameName' => 'Test', 'admin' => false,
            'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [], 'moduleLinks' => [], 'adminLinks' => []]);
        return new HomeController($view, $this->game, $lang);
    }

    // ------------------------------------------------------------------ the hook

    public function testNobodyGetsANoteByDefault(): void
    {
        $plain = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        $this->assertNull($plain->resultNote($plain->newEmpire(['race' => 'human'])));

        $this->playAndEnd($plain, true);
        foreach ($this->game->rounds->results($this->round) as $r) {
            $this->assertFalse(array_key_exists('note', $r['details']), $r['name'] . ' has no note');
        }
        foreach ($this->game->rounds->hallOfFame($this->round) as $category => $rows) {
            foreach ($rows as $f) {
                $this->assertFalse(array_key_exists('note', $f['details']), "$category has no note");
            }
        }
        $page = $this->home('noted')->pastRound((string)$this->round);
        $this->assertNotContains('title-badge', $page, 'the page looks as it always did');
    }

    public function testANotedEmpireKeepsItsNoteWithItsResult(): void
    {
        $ruleset = $this->noting();
        $this->playAndEnd($ruleset);
        $this->assertTrue($ruleset->asked >= 2, 'asked for each empire');
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Bobria', 'Annria'], array_column($results, 'name'));
        $this->assertSame('result.finalist', $results[0]['details']['note']);
        $this->assertFalse(array_key_exists('note', $results[1]['details']), 'the other empire is left without');
        $this->assertSame(70, $results[0]['details']['land'], 'and the rest of the details are as before');

        $fame = $this->game->rounds->hallOfFame($this->round);
        $this->assertSame('result.finalist', $fame['empire'][0]['details']['note'], 'the top empires carry it too');
        $this->assertFalse(array_key_exists('note', $fame['empire'][1]['details']));
    }

    public function testTheWinnerKeepsItsNoteInTheHallOfFame(): void
    {
        $this->playAndEnd(new class (require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public function resultNote(EmpireState $s): ?string
            {
                return 'result.finalist';
            }
        }, true);
        $fame = $this->game->rounds->hallOfFame($this->round);
        $this->assertSame(['Annria', 'result.finalist'], [$fame['winner'][0]['name'], $fame['winner'][0]['details']['note']]);
    }

    // ------------------------------------------------------------------ the pages

    public function testThePastRoundPageShowsTheNoteBesideTheName(): void
    {
        $this->playAndEnd($this->noting());
        $page = $this->home('noted')->pastRound((string)$this->round);
        $this->assertContains('<td>Bobria <span class="title-badge">Finalist &lt;1st&gt;</span></td>', $page, 'translated, escaped, and after the name');
        $this->assertContains('<td>Annria</td>', $page, 'no tag for the other empire');
        $this->assertNotContains('Finalist <1st>', $page);
        $this->assertContains('Bobria <span class="title-badge">Finalist &lt;1st&gt;</span>', substr($page, 0, (int)strpos($page, 'Final standings')),
            'the Hall of Fame on that page shows it too');
    }

    public function testTheHallOfFameShowsTheNoteBesideTheName(): void
    {
        $this->playAndEnd($this->noting(), true);
        $page = $this->home('noted')->hallOfFame();
        $this->assertContains('Bobria <span class="title-badge">Finalist &lt;1st&gt;</span> <span class="muted">(bob)</span>', $page,
            'in the top empires, before the player');
        $this->assertNotContains('Annria <span class="title-badge">', $page);
        // an unworded key is shown as the key, rather than hidden
        $bare = $this->home('plain')->hallOfFame();
        $this->assertContains('Bobria <span class="title-badge">result.finalist</span>', $bare);
    }
    /**
     * The list of past rounds mixes rounds of different games, so its score column is headed "Score" whatever the running
     * ruleset calls its score: a ruleset that says "Holdfasts" does not put that word over another game's rounds (#380).
     */
    public function testThePastRoundsScoreColumnKeepsANeutralHeading(): void
    {
        $this->playAndEnd($this->noting());
        $page = $this->home('noted')->hallOfFame();
        $past = substr($page, (int)strpos($page, 'Past rounds'));
        $this->assertContains('<th class="num">Score</th></tr></thead>', $past);
        $this->assertNotContains('Holdfasts', $past);
    }
}

<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\HomeController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\RoundEndLine;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The line on a round's Hall of Fame that says how it ended (#366, RoundEndLine), against a real database, on copies of the `test`
 * ruleset: the reason every way of ending a round stores, the engine's default wording for it, a ruleset's own wording laid over
 * the default, and the rounds that ended before a reason was kept, which show no line. The demos' own wording is checked on its
 * real lang files. A new human empire has 60 acres, and an acre is worth 10 score. T0 is 2027-01-15 08:00 UTC.
 */
final class RoundEndLineTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 86400;

    private static string $dir = '';

    private Clock $clock;
    private Game $game;
    private int $round;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rf_endline_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/plain');
        mkdir(self::$dir . '/test');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/plain/en.php', '<?php return [];');
        file_put_contents(self::$dir . '/test/en.php', '<?php return [];');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine', 'plain', 'test'] as $folder) {
            @unlink(self::$dir . "/$folder/en.php");
            @rmdir(self::$dir . "/$folder");
        }
        @rmdir(self::$dir);
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $_SESSION = [];
        $_POST = [];
        $this->wording([]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The words of the `test` ruleset, which these rounds are played with (a past round reads in its own ruleset's words).
     * @param array<string,string> $lines
     */
    private function wording(array $lines): void
    {
        file_put_contents(self::$dir . '/test/en.php', '<?php return ' . var_export($lines, true) . ';');
    }

    /**
     * The test ruleset with a `round` section, and one action, `claim`, that ends the round for the one who does it.
     * @param array<string,mixed> $round
     */
    private static function ruleset(array $round = []): ConfigRuleset
    {
        $config = require __DIR__ . '/../rulesets/test.php';
        $config['defeat'] = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]];
        $config['round'] = $round;
        $config['ruleset_actions'] = ['claim' => ['params' => [], 'turns' => 1, 'in_protection' => true]];
        return new class ($config) extends ConfigRuleset {
            public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
            {
                return (new ActionResult($self, $target))->endRound('self', 'claimed');
            }
        };
    }

    /**
     * Start a round on a copy of the test ruleset, with the empires ann and bob; bob has 10 more acres than ann.
     * @param array<string,mixed> $round
     * @param ?array{key:string, target?:mixed} $goal
     * @return array{Empire, Empire}
     */
    private function begin(array $round = [], ?array $goal = null): array
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->clock = new Clock(self::T0);
        $this->game = new Game($this->db(), self::ruleset($round), static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30, [], $goal);
        $empires = [];
        foreach (['ann', 'bob'] as $name) {
            $user = $this->game->players->register($name, "$name@example.test", 'password-123');
            $e = $this->game->empires->create($this->round, $user, ucfirst($name) . 'ria', ['race' => 'human']);
            $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
            $empires[] = $this->game->store->load($e->id) ?? throw new \LogicException('gone');
        }
        $this->grow($empires[1], 10);
        return $empires;
    }

    private function grow(Empire $e, int $acres): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($acres): void {
            $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + $acres] + $x->state->land]);
        });
    }

    private function strip(Empire $e): void
    {
        $this->game->empires->change($e->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
    }

    /** @return array{round_id:int, name:string, number:int, ruleset:string, starts_at:int, ended_at:int, end_reason:?string} */
    private function ended(): array
    {
        $past = $this->game->rounds->past();
        $this->assertTrue($past !== [] && $past[0]['round_id'] === $this->round, 'the round has ended');
        return $past[0];
    }

    /** The home controller on a view that speaks the language of the ruleset $ruleset. */
    private function home(string $ruleset = 'test'): HomeController
    {
        $lang = new Lang($ruleset, 'en', self::$dir);
        $view = new View(['config' => static::$config, 'csrf' => new Csrf(new Session()), 'gameName' => 'Test', 'admin' => false,
            'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [], 'moduleLinks' => [], 'adminLinks' => []]);
        return new HomeController($view, $this->game, $lang);
    }

    /** The line the past round's page shows, or null when it has none. */
    private function line(): ?string
    {
        $page = $this->home()->pastRound((string)$this->round);
        return preg_match('#<p class="round-end">(.*?)</p>#s', $page, $m) === 1 ? html_entity_decode($m[1]) : null;
    }

    // ------------------------------------------------------------------ the reason every ending keeps

    public function testEveryWayARoundEndsKeepsItsReason(): void
    {
        // the date
        $this->begin();
        $this->clock->advance(30 * self::DAY + 1);
        $this->assertSame(1, $this->game->rounds->endDue());
        $this->assertSame('time', $this->ended()['end_reason']);

        // the admin
        $this->begin();
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame('admin', $this->ended()['end_reason']);

        // too few left
        [$ann, $bob] = $this->begin(['end' => ['remaining' => 1]]);
        $this->strip($ann);
        $this->assertSame('remaining', $this->ended()['end_reason']);
        $this->assertSame('Bobria', $this->game->rounds->hallOfFame($this->round)['winner'][0]['name']);

        // a goal reached
        [$ann, $bob] = $this->begin([], ['key' => 'first_land', 'target' => 100]);
        $this->grow($bob, 30);
        $this->assertSame('goal', $this->ended()['end_reason']);
        $this->assertSame(100, $this->game->rounds->hallOfFame($this->round)['winner'][0]['details']['goal']['value'] ?? 0);

        // an action of the ruleset
        [$ann, $bob] = $this->begin();
        $this->game->actions->perform($ann->id, 'claim', null, []);
        $this->assertSame('claimed', $this->ended()['end_reason']);
        $this->assertSame('Annria', $this->game->rounds->hallOfFame($this->round)['winner'][0]['name']);
    }

    // ------------------------------------------------------------------ the engine's default wording

    public function testWhenTimeIsUpTheBestScoreIsNamed(): void
    {
        $this->begin();
        $this->clock->advance(30 * self::DAY + 1);
        $this->game->rounds->endDue();
        $score = $this->game->rounds->leaders($this->round)[0]['score'];
        $this->assertSame("Round 1 ran to its end date, and Bobria finished first with a score of " . number_format($score) . '.', $this->line());
    }

    public function testTheAdminEndingIsWordedAsAnEarlyEnd(): void
    {
        $this->begin();
        $this->game->rounds->end($this->round);
        $score = $this->game->rounds->leaders($this->round)[0]['score'];
        $this->assertSame('The administrator ended Round 1 early, with Bobria in front on a score of ' . number_format($score) . '.', $this->line());
    }

    public function testTooFewLeftNamesTheOneLeftStanding(): void
    {
        [$ann] = $this->begin(['end' => ['remaining' => 1]]);
        $this->strip($ann);
        $score = $this->game->rounds->leaders($this->round)[0]['score'];
        $this->assertSame('Round 1 ended when too few empires were left in play, and Bobria came out ahead with a score of ' . number_format($score) . '.',
            $this->line());
    }

    public function testAGoalNamesTheTargetAndWhatWasCounted(): void
    {
        [, $bob] = $this->begin([], ['key' => 'first_land', 'target' => 100]);
        $this->grow($bob, 30);
        $this->assertSame('Bobria was the first to 100 land and took Round 1.', $this->line());
    }

    public function testARulesetsOwnReasonGetsTheGenericLineWithItsWords(): void
    {
        [$ann] = $this->begin();
        $this->game->actions->perform($ann->id, 'claim', null, []);
        $score = $this->game->rounds->leaders($this->round)[0]['score'];
        // no `reason.claimed` in the plain words: the key stands in for them
        $this->assertSame('Round 1 ended: Claimed. Annria took the round with a score of ' . number_format($score) . '.', $this->line());
    }

    // ------------------------------------------------------------------ a ruleset words it itself

    public function testARulesetWordsAnEndingInItsOwnLangFile(): void
    {
        $this->wording(['hall.ended.claimed.declared' => '{winner} took the crown with {score} holdfasts.']);
        [$ann] = $this->begin();
        $this->game->actions->perform($ann->id, 'claim', null, []);
        $score = $this->game->rounds->leaders($this->round)[0]['score'];
        $this->assertSame('Annria took the crown with ' . number_format($score) . ' holdfasts.', $this->line());
    }

    public function testARulesetThatWordsOneEndingLeavesTheOthersToTheEngine(): void
    {
        $this->wording(['hall.ended.time.first' => 'The reeds went still on {round}, and {winner} held the ground with {score}.']);
        $this->begin();
        $this->clock->advance(30 * self::DAY + 1);
        $this->game->rounds->endDue();
        $score = number_format($this->game->rounds->leaders($this->round)[0]['score']);
        $this->assertSame("The reeds went still on Round 1, and Bobria held the ground with $score.", $this->line());

        $this->begin();
        $this->game->rounds->end($this->round);
        $score = number_format($this->game->rounds->leaders($this->round)[0]['score']);
        $this->assertSame("The administrator ended Round 1 early, with Bobria in front on a score of $score.", $this->line());
    }

    // ------------------------------------------------------------------ the pages

    public function testThePastRoundAndTheHallOfFameShowTheLineAndEscapeIt(): void
    {
        $this->begin();
        $this->db()->execute('UPDATE empires SET name = :n WHERE name = :o', ['n' => 'Bob <b>', 'o' => 'Bobria']);
        $this->game->rounds->end($this->round);
        $past = $this->home()->pastRound((string)$this->round);
        $this->assertContains('<p class="round-end">The administrator ended Round 1 early, with Bob &lt;b&gt; in front', $past);
        $this->assertNotContains('Bob <b>', $past);
        $hall = $this->home()->hallOfFame();
        $this->assertContains('<p class="round-end">The administrator ended Round 1 early', $hall, 'the latest round on the Hall of Fame');
    }

    public function testARoundThatEndedBeforeItsReasonWasKeptShowsNoLine(): void
    {
        $this->begin();
        $this->game->rounds->end($this->round);
        $this->db()->execute('UPDATE rounds SET end_reason = NULL WHERE round_id = :r', ['r' => $this->round]);
        $this->assertNull($this->game->rounds->past()[0]['end_reason']);
        $this->assertNull(RoundEndLine::of(new Lang('plain', 'en', self::$dir), $this->game->rounds->past()[0], $this->game->rounds->leaders($this->round), false));
        $this->assertNull($this->line());
        $this->assertNotContains('round-end', $this->home()->hallOfFame());
        $this->assertContains('Final standings', $this->home()->pastRound((string)$this->round), 'the page is whole without it');
    }

    // ------------------------------------------------------------------ the line on its own

    public function testTheLineSaysWhenFirstPlaceIsSharedOrNobodyIsLeft(): void
    {
        $words = new Lang('plain', 'en', self::$dir);
        $round = ['name' => 'The Long Winter', 'end_reason' => 'time'];
        $level = [['name' => 'Ann', 'player' => 'a', 'score' => 1200, 'details' => []], ['name' => 'Bob', 'player' => 'b', 'score' => 1200, 'details' => []]];
        $this->assertSame('The Long Winter ran to its end date with Ann and Bob level at the top, each with a score of 1,200.', RoundEndLine::of($words, $round, $level, false));
        $this->assertSame('The Long Winter ran to its end date with no empire left to rank.', RoundEndLine::of($words, $round, [], false));
        // an end that is not worded for a shared place or none falls back to the engine's line for the outcome
        $this->assertSame('The Long Winter ended: Diner. Ann and Bob finished level at the top, each with a score of 1,200.',
            RoundEndLine::of($words, ['name' => 'The Long Winter', 'end_reason' => 'diner'], $level, false));
        $this->assertSame('The Long Winter ended: Diner. Nobody was left to name.', RoundEndLine::of($words, ['name' => 'The Long Winter', 'end_reason' => 'diner'], [], false));
    }

    public function testAReasonNamedLikeAnOutcomeDoesNotPickTheOutcomesLine(): void
    {
        $words = new Lang('plain', 'en', self::$dir);
        $one = [['name' => 'Ann', 'player' => 'a', 'score' => 5, 'details' => []]];
        $this->assertSame('Round 1 ended: Shared. Ann finished first with a score of 5.', RoundEndLine::of($words, ['name' => 'Round 1', 'end_reason' => 'shared'], $one, false));
    }

    public function testABadReasonKeyGivesNoLine(): void
    {
        $words = new Lang('plain', 'en', self::$dir);
        $this->assertNull(RoundEndLine::of($words, ['name' => 'Round 1', 'end_reason' => 'Not A Key!'], [], false));
    }

    // ------------------------------------------------------------------ the demos' own wording

    public function testHearthvaleWordsItsEndingsInItsOwnVoice(): void
    {
        $words = new Lang('hearthvale');
        $goal = ['key' => 'hoard', 'kind' => 'first_to', 'measure' => 'resource.gold', 'target' => 5000, 'value' => 5120];
        $winner = [['name' => 'Thornwick', 'player' => 'tess', 'score' => 940, 'details' => ['goal' => $goal]]];
        $this->assertSame('Thornwick was the first to reach 5,000 silver, and the whole vale gave it The Long Winter.',
            RoundEndLine::of($words, ['name' => 'The Long Winter', 'end_reason' => 'goal'], $winner, true));
        $this->assertSame('The year turned on The Barley Moon, and Thornwick stood highest in the vale with a score of 940.',
            RoundEndLine::of($words, ['name' => 'The Barley Moon', 'end_reason' => 'time'], $winner, false));
        $this->assertSame('The keepers of the vale called The Barley Moon to a close before its time, with no realm left to count.',
            RoundEndLine::of($words, ['name' => 'The Barley Moon', 'end_reason' => 'admin'], [], false));
        $this->assertSame('The vale had emptied by the end of The Wet Spring, and Thornwick was the realm left standing, on a score of 940.',
            RoundEndLine::of($words, ['name' => 'The Wet Spring', 'end_reason' => 'remaining'], $winner, true));
        // a reason of a ruleset that Hearthvale does not word reads as the engine's line does, in the vale's own terms
        $this->assertSame('The Wet Spring ended: Burned. Thornwick took the round with a score of 940.',
            RoundEndLine::of($words, ['name' => 'The Wet Spring', 'end_reason' => 'burned'], $winner, true));
    }

    public function testReedmereWordsItsEndingsInItsOwnVoiceAndTheEngineCoversTheRest(): void
    {
        $words = new Lang('reedmere');
        $one = [['name' => 'House Heronsholm', 'player' => 'hal', 'score' => 80, 'details' => []]];
        $level = [['name' => 'House Alderwick', 'player' => 'a', 'score' => 60, 'details' => []], ['name' => 'House Otterbeck', 'player' => 'o', 'score' => 60, 'details' => []]];
        $this->assertSame('The floodwater fell on The Reed Flood, and House Heronsholm came through with the most units still standing, on a score of 80.',
            RoundEndLine::of($words, ['name' => 'The Reed Flood', 'end_reason' => 'time'], $one, false));
        $this->assertSame('The floodwater fell on The Low Water with House Alderwick and House Otterbeck level at the top, each on a score of 60.',
            RoundEndLine::of($words, ['name' => 'The Low Water', 'end_reason' => 'time'], $level, false));
        $this->assertSame('The reeve called The Eel Run off before the water had run its course, with no house left to count.',
            RoundEndLine::of($words, ['name' => 'The Eel Run', 'end_reason' => 'admin'], [], false));
        // the engine's line, with the family's word for a player: houses, not empires
        $this->assertSame('The Long Mist ended when too few houses were left in play, and House Heronsholm came out ahead with a score of 80.',
            RoundEndLine::of($words, ['name' => 'The Long Mist', 'end_reason' => 'remaining'], $one, true));
    }
}

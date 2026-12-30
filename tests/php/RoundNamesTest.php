<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminRoles;
use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\RoundNames;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Round names (issue #230): the lists and how they are used, the name set for the next round, renaming
 * rounds, and the ruleset's `round.names`. The service tests run on the `test` ruleset against a real database; they read
 * names and numbers back through RoundService and never depend on other tables being cleaned up.
 */
final class RoundNamesTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 86400;

    private Clock $clock;
    private Game $game;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute("DELETE FROM settings WHERE name LIKE 'rounds.%'");
        $db->execute('DELETE FROM admin_log');
        $this->clock = new Clock(self::T0);
    }

    /**
     * @param array<string,mixed> $rounds the server's rounds settings (auto start with no pause unless given)
     * @param list<string> $rulesetNames the ruleset's round.names
     * @param list<float> $dice the numbers the dice give, then the highest
     */
    private function play(array $rounds = [], array $rulesetNames = [], array $dice = []): void
    {
        $config = array_replace(require __DIR__ . '/../rulesets/test.php', ['round' => ['names' => $rulesetNames]]);
        $settings = ['rounds' => $rounds + ['auto_start' => true, 'pause_hours' => 0, 'days' => 10, 'name' => 'Round {n}']] + static::$config;
        $this->game = new Game($this->db(), new ConfigRuleset($config), $settings, $this->clock, new FixedRandom($dice));
    }

    /** End the running round and let the next one start on its own: its name. */
    private function nextByItself(): string
    {
        $current = $this->game->rounds->current();
        if ($current !== null) {
            $this->clock->set($this->clock->now() + self::DAY);
            $this->game->rounds->end($current['round_id']);
        }
        $this->clock->set($this->clock->now() + self::DAY);
        $id = $this->game->rounds->startDue();
        $this->assertTrue($id !== null, 'a round started on its own');
        return (string)$this->game->rounds->current()['name'];
    }

    /** @return list<string> the names of every round, oldest first */
    private function names(): array
    {
        return array_map('strval', array_column($this->db()->fetchAll('SELECT name FROM rounds ORDER BY round_id'), 'name'));
    }

    // ------------------------------------------------------------------ the helpers


    public function testNamesAreCleanedAndChecked(): void
    {
        $this->assertSame('The Long Winter', RoundNames::clean("  The   Long\tWinter \n"));
        $this->assertSame(null, RoundNames::problem('The Long Winter'));
        $this->assertSame(null, RoundNames::problem(str_repeat('a', 64)));
        $this->assertTrue(RoundNames::problem('') !== null && RoundNames::problem('   ') !== null);
        $this->assertTrue(RoundNames::problem(str_repeat('a', 65)) !== null);
        $this->assertTrue(RoundNames::problem("Bell\x07") !== null, 'no control characters');
        $this->assertSame(null, RoundNames::problem(str_repeat('é', 64)), 'a length counts characters, not bytes');
    }

    public function testAListDropsBlankLongAndRepeatedNames(): void
    {
        $text = "The Long Winter\r\n\r\n  Barley  Moon \nthe long winter\n" . str_repeat('x', 65) . "\nQuiet Summer";
        $this->assertSame(['The Long Winter', 'Barley Moon', 'Quiet Summer'], RoundNames::parseList($text));
        $this->assertSame(['A', 'B'], RoundNames::parseList(['A', 3, 'a', '', 'B']), 'a ruleset gives a list');
        $this->assertSame([], RoundNames::parseList(''));
        $this->assertSame(RoundNames::MAX_LIST, count(RoundNames::parseList(implode("\n", range(1, 300)))));
        $this->assertSame(null, RoundNames::listProblem("A\n\nB\nA"), 'blank and repeated lines are only dropped');
        $this->assertContains('1 to 64', (string)RoundNames::listProblem("A\n" . str_repeat('x', 65)));
        $this->assertContains('at most', (string)RoundNames::listProblem(implode("\n", range(1, 201))));
    }

    public function testAListIsUsedInOrderOrAtRandomAndNeverTwice(): void
    {
        $list = ['One', 'Two', 'Three'];
        $this->assertSame('One', RoundNames::pick($list, [], RoundNames::IN_ORDER, null));
        $this->assertSame('Two', RoundNames::pick($list, ['one' => true], RoundNames::IN_ORDER, null));
        $this->assertSame(null, RoundNames::pick($list, ['one' => true, 'two' => true, 'three' => true], RoundNames::IN_ORDER, null));
        // at random, the dice choose among the names left: 0 to 1 is the first, 1 to 2 the second, 2 to 3 the third
        $this->assertSame('Three', RoundNames::pick($list, [], RoundNames::RANDOM, new FixedRandom([2.5])));
        $this->assertSame('Two', RoundNames::pick($list, [], RoundNames::RANDOM, new FixedRandom([1.0])));
        $this->assertSame('Three', RoundNames::pick($list, [], RoundNames::RANDOM, new FixedRandom([3.0])), 'the top of the range is still a name');
        $this->assertSame('Three', RoundNames::pick($list, ['one' => true], RoundNames::RANDOM, new FixedRandom([1.9])), 'two are left');
        $this->assertSame('One', RoundNames::pick($list, [], RoundNames::RANDOM, null), 'without dice: the written order');
        $this->assertSame(RoundNames::RANDOM, RoundNames::order('random'));
        $this->assertSame(RoundNames::IN_ORDER, RoundNames::order('anything else'));
    }

    public function testADuplicateNameGetsTheNumber(): void
    {
        $this->assertSame('Winter', RoundNames::unique('Winter', 4, []));
        $this->assertSame('Winter 4', RoundNames::unique('Winter', 4, ['winter' => true]));
        $this->assertSame('winter 4-2', RoundNames::unique('winter', 4, ['winter' => true, 'winter 4' => true]), 'the next try adds a count');
        $long = str_repeat('a', 64);
        $unique = RoundNames::unique($long, 12, [$long => true]);
        $this->assertSame(64, mb_strlen($unique));
        $this->assertTrue(str_ends_with($unique, ' 12'));
    }

    // ------------------------------------------------------------------ the service

    public function testARoundKnowsItsNumber(): void
    {
        $this->play();
        $first = $this->game->rounds->start('Alpha', 5);
        $this->assertSame(1, $this->game->rounds->current()['number']);
        $this->assertSame(1, $this->game->rounds->details($first)['number']);
        $this->game->rounds->end($first);
        $second = $this->game->rounds->start('Beta', 5);
        $this->assertSame(2, $this->game->rounds->details($second)['number']);
        $this->assertSame(1, $this->game->rounds->past()[0]['number']);
        $this->game->rounds->end($second);
        $numbers = array_column($this->game->rounds->past(), 'number', 'name');
        $this->assertSame(['Beta' => 2, 'Alpha' => 1], $numbers);
    }

    public function testTheCurrentAndPastRoundsCanBeRenamed(): void
    {
        $this->play();
        $old = $this->game->rounds->start('Alpha', 5);
        $this->game->rounds->end($old);
        $now = $this->game->rounds->start('Beta', 5);

        $audit = [];
        $record = static function ($db, int $id, string $from, string $to) use (&$audit): void {
            $audit[] = [$id, $from, $to];
        };
        $this->assertSame(['round_id' => $now, 'from' => 'Beta', 'to' => 'The Long Winter'],
            $this->game->rounds->rename($now, "  The  Long Winter ", $record));
        $this->assertSame('The Long Winter', $this->game->rounds->current()['name']);
        $this->assertSame(['round_id' => $old, 'from' => 'Alpha', 'to' => 'The Barley Moon'],
            $this->game->rounds->rename($old, 'The Barley Moon', $record));
        $this->assertSame('The Barley Moon', $this->game->rounds->past()[0]['name']);
        $this->assertSame([[$now, 'Beta', 'The Long Winter'], [$old, 'Alpha', 'The Barley Moon']], $audit);

        // the same name again changes nothing and is not logged
        $this->game->rounds->rename($now, 'The Long Winter', $record);
        $this->assertSame(2, count($audit));
        // the same name in other letters is a change of the letters
        $this->game->rounds->rename($now, 'THE LONG WINTER', $record);
        $this->assertSame('THE LONG WINTER', $this->game->rounds->current()['name']);
    }

    public function testRenamingChecksTheName(): void
    {
        $this->play();
        $id = $this->game->rounds->start('Alpha', 5);
        foreach (['', '   ', str_repeat('x', 65), "Bell\x07"] as $bad) {
            $e = $this->assertThrows(GameError::class, fn() => $this->game->rounds->rename($id, $bad), json_encode($bad));
            $this->assertSame('bad_round_name', $e->key);
        }
        $e = $this->assertThrows(GameError::class, fn() => $this->game->rounds->rename($id + 1000, 'Nothing'));
        $this->assertSame('no_such_round', $e->key);
        $this->assertSame('Alpha', $this->game->rounds->current()['name'], 'nothing changed');
    }

    public function testARenameThatRepeatsAnEarlierNameGetsTheNumberAndAFailedAuditUndoesIt(): void
    {
        $this->play();
        $a = $this->game->rounds->start('Alpha', 5);
        $this->game->rounds->end($a);
        $b = $this->game->rounds->start('Beta', 5);
        $change = $this->game->rounds->rename($b, 'alpha');
        $this->assertSame('alpha 2', $change['to'], 'the second round');
        $this->assertThrows(\RuntimeException::class, fn() => $this->game->rounds->rename($b, 'Gamma', static function (): void {
            throw new \RuntimeException('the log is broken');
        }));
        $this->assertSame('alpha 2', $this->game->rounds->current()['name'], 'the rename went with the log, in one transaction');
    }

    public function testTheNextRoundNameIsUsedByAStartByHandAndClearedByAnyStart(): void
    {
        $this->play(['auto_start' => false]);
        $this->assertSame(null, $this->game->rounds->nextNameSet());
        $this->assertSame('Round 1', $this->game->rounds->nextName());
        $this->assertSame('The Silver Harvest', $this->game->rounds->setNextName("  The Silver\tHarvest "));
        $this->assertSame('The Silver Harvest', $this->game->rounds->nextNameSet());
        $this->assertSame('The Silver Harvest', $this->game->rounds->nextName(), 'what a start by hand is offered');
        $first = $this->game->rounds->start($this->game->rounds->nextName(), 5);
        $this->assertSame('The Silver Harvest', $this->game->rounds->details($first)['name']);
        $this->assertSame(null, $this->game->rounds->nextNameSet(), 'consumed');
        $this->game->rounds->end($first);

        // a start by hand with another name uses that one, and the name set ahead is gone anyway
        $this->game->rounds->setNextName('Kept Ahead');
        $second = $this->game->rounds->start('My Own', 5);
        $this->assertSame('My Own', $this->game->rounds->details($second)['name']);
        $this->assertSame(null, $this->game->rounds->nextNameSet());
    }

    public function testTheNextRoundNameIsUsedByARoundThatStartsOnItsOwn(): void
    {
        $this->play(['names' => "From The List\nSecond"]);
        $this->game->rounds->start('Opening', 5);
        $this->game->rounds->setNextName('Set Ahead');
        $this->assertSame('Set Ahead', $this->nextByItself(), 'the name set beats the admin list');
        $this->assertSame(null, $this->game->rounds->nextNameSet());
        $this->assertSame('From The List', $this->nextByItself(), 'then the list goes on');
    }

    public function testTheNextRoundNameCanBeClearedAndIsChecked(): void
    {
        $this->play();
        $this->game->rounds->setNextName('Set Ahead');
        $this->assertSame(null, $this->game->rounds->setNextName('  '));
        $this->assertSame(null, $this->game->rounds->nextNameSet());
        $this->game->rounds->setNextName('Kept');
        foreach ([str_repeat('x', 65), "Bell\x07"] as $bad) {
            $e = $this->assertThrows(GameError::class, fn() => $this->game->rounds->setNextName($bad));
            $this->assertSame('bad_round_name', $e->key);
        }
        $this->assertSame('Kept', $this->game->rounds->nextNameSet(), 'a refused name leaves the old one');
    }

    public function testTheAdminListIsUsedInOrderAndNeverTwiceThenTheRulesetsThenThePattern(): void
    {
        $this->play(['names' => "Admin One\nAdmin Two"], ['Ruleset One', 'admin two', 'Ruleset Two']);
        $this->game->rounds->start('Opening', 5);
        $this->assertSame('Admin One', $this->nextByItself());
        $this->assertSame('Admin Two', $this->nextByItself());
        $this->assertSame('Ruleset One', $this->nextByItself(), 'the admin list is used up; the ruleset\'s "admin two" is used already');
        $this->assertSame('Ruleset Two', $this->nextByItself());
        $this->assertSame('Round 6', $this->nextByItself(), 'both lists are used up: the pattern, with the round\'s number');
        $this->assertSame('Round 7', $this->nextByItself());
        $this->assertSame(['Opening', 'Admin One', 'Admin Two', 'Ruleset One', 'Ruleset Two', 'Round 6', 'Round 7'], $this->names());
    }

    public function testAnEditedListGivesNewNamesAndARenamedRoundFreesItsName(): void
    {
        $this->play(['names' => "Alpha\nBeta"]);
        $first = $this->game->rounds->start('Opening', 5);
        $this->assertSame('Alpha', $this->nextByItself());
        // the name is used by the round that carries it: rename that round and the name is free again
        $this->game->rounds->rename($this->game->rounds->current()['round_id'], 'Something Else');
        $this->assertSame('Alpha', $this->nextByItself(), 'freed, so the list gives it again');
        $this->assertSame('Beta', $this->nextByItself());
        $this->assertTrue($first > 0);
    }

    public function testAListUsedAtRandomTakesTheDiceAndNeverRepeats(): void
    {
        // each pick: the dice give a number from 0 to the names left; the whole part is the name
        $this->play(['names' => "A\nB\nC", 'name_order' => 'random'], [], [2.4, 0.3, 0.0]);
        $this->game->rounds->start('Opening', 5);
        $this->assertSame('C', $this->nextByItself(), '2.4 of 3 names');
        $this->assertSame('A', $this->nextByItself(), '0.3 of the 2 left (A, B)');
        $this->assertSame('B', $this->nextByItself(), 'the last one is left');
        $this->assertSame('Round 5', $this->nextByItself(), 'used up');
    }

    public function testAnInvalidOrderIsTheWrittenOrder(): void
    {
        $this->play(['names' => "A\nB", 'name_order' => 'sideways'], [], [1.9]);
        $this->game->rounds->start('Opening', 5);
        $this->assertSame('A', $this->nextByItself());
    }

    public function testTheRulesetsNamesAreUsedWhenTheAdminHasNone(): void
    {
        $this->play(['names' => ''], ['The Hollow Frost', 'The Wet Spring']);
        $this->game->rounds->start('Opening', 5);
        $this->assertSame('The Hollow Frost', $this->nextByItself());
        $this->assertSame('The Wet Spring', $this->nextByItself());
        $this->assertSame('Round 4', $this->nextByItself());
    }

    public function testWithNoListsThePatternNamesTheRound(): void
    {
        $this->play(['name' => 'Season {n}']);
        $this->game->rounds->start('Opening', 5);
        $this->assertSame('Season 2', $this->nextByItself());
        $this->assertSame('Season 3', $this->nextByItself());
    }

    public function testARoundWhoseNameRepeatsAnEarlierOneGetsTheNumber(): void
    {
        $this->play(['name' => 'The Round']);
        $this->game->rounds->start('Opening', 5);
        $this->assertSame('The Round', $this->nextByItself());
        $this->assertSame('The Round 3', $this->nextByItself(), 'a pattern without {n} would repeat itself');
        // a start by hand with a name in use
        $this->game->rounds->end($this->game->rounds->current()['round_id']);
        $id = $this->game->rounds->start('OPENING', 5);
        $this->assertSame('OPENING 4', $this->game->rounds->details($id)['name']);
    }

    public function testARoundStartedByHandNeedsAName(): void
    {
        $this->play();
        $e = $this->assertThrows(GameError::class, fn() => $this->game->rounds->start('  ', 5));
        $this->assertSame('bad_round_name', $e->key);
        $this->assertSame(null, $this->game->rounds->current());
    }

    // ------------------------------------------------------------------ the ruleset and the roles

    public function testTheRulesetSchemaChecksRoundNames(): void
    {
        $base = require __DIR__ . '/../rulesets/test.php';
        $with = static fn(mixed $names): array => (new RulesetSchema())->validate(array_replace($base, ['round' => ['names' => $names]]));
        $this->assertSame([], $with(['The Long Winter', 'The Barley Moon']));
        $this->assertSame([], $with([]));
        foreach ([['names' => 'one'], ['a' => 'x'], [''], ['  '], [str_repeat('x', 65)], ['A', 'a'], [7], ['Leading '], ["Two  spaces"], ["Bell\x07"]] as $bad) {
            $problems = $with($bad);
            $this->assertTrue($problems !== [], 'refused: ' . json_encode($bad));
            $this->assertContains('round.names', implode("\n", $problems));
        }
        $this->assertTrue($with(array_map(static fn(int $i): string => "Name $i", range(1, 201))) !== [], 'at most 200');
    }

    public function testTheRulesetGivesItsNamesCleaned(): void
    {
        $ruleset = new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', ['round' => ['names' => ['A', 'B']]]));
        $this->assertSame(['A', 'B'], $ruleset->roundRules()['names']);
        $plain = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        $this->assertSame([], $plain->roundRules()['names']);
    }

    public function testTheShippedDemoRulesetOffersNames(): void
    {
        $names = \RealmForge\Engine\EmpireFamily::ruleset('hearthvale')->roundRules()['names'];
        $this->assertTrue(count($names) >= 5, 'the demo has a list of names');
        $this->assertSame($names, array_values(array_unique($names)));
        foreach ($names as $name) {
            $this->assertSame(null, RoundNames::problem($name));
        }
    }

    public function testOnlyAnAdminMayRenameRoundsOrNameTheNextOne(): void
    {
        foreach (['/admin/rounds/5/rename', '/admin/rounds/next-name'] as $path) {
            $this->assertSame(AdminRoles::ADMIN, AdminRoles::required($path), $path);
            $this->assertFalse(AdminRoles::allows(AdminRoles::GAMEMASTER, $path), $path);
            $this->assertFalse(AdminRoles::allows(AdminRoles::MODERATOR, $path), $path);
            $this->assertTrue(AdminRoles::allows(AdminRoles::ADMIN, $path), $path);
        }
    }
}

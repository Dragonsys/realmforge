<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\HomeController;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Orders\Board;
use RealmForge\Orders\RoundOutcome;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\Rulesets\OrdersRulesetSchema;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * How an Orders round ends (docs/ORDERS_PLAN.md#rounds-and-their-end): the fewest sides in play before a ruleset's `roundEnd()` is
 * asked (`sides.min_to_win`, 2 unless the ruleset says otherwise), and sides that are level at the end sharing a place instead of the
 * side that joined first taking it.
 *
 * Both sides of the board here start with two footmen on plain ground and score nothing for their units, so they tie unless a test
 * changes that.
 */
final class OrdersRoundEndTest extends OrdersGameCase
{
    private const SEATS = ['mode' => 'seats', 'seats' => [
        'north' => ['start' => ['0_0' => 'footman', '3_0' => 'footman']],
        'south' => ['start' => ['3_1' => 'footman', '3_2' => 'footman']],
    ]];

    private ?EndingRuleset $rules = null;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->rules = new EndingRuleset($config);
    }

    /** @param array<string,mixed> $changes */
    protected function start(array $changes = []): void
    {
        parent::start(array_replace(['sides' => self::SEATS, 'score' => ['unit' => 0]], $changes));
    }

    /** A spawned side, which joins without a seat. @return array{user:int, side:int, units:list<int>} */
    private function spawn(string $name): array
    {
        $user = $this->user($name);
        $joined = $this->game->joiner->join($this->round, $user, null, $name);
        return ['user' => $user, 'side' => $joined['side_id'], 'units' => $joined['units']];
    }

    /** @return array<string,mixed> */
    private function round(): array
    {
        return $this->game->rounds->details($this->round) ?? [];
    }

    private function end(?int $winner, string $reason): void
    {
        $this->assertTrue($this->rules !== null);
        $this->rules->end = new RoundOutcome($winner, $reason);
    }

    // ------------------------------------------------------------------ the fewest sides in play

    public function testTheDefaultIsTwoSides(): void
    {
        $this->assertSame(2, ConfigOrdersRuleset::MIN_TO_WIN);
        $this->assertSame(2, $this->game->ruleset->sides()['min_to_win'], 'a ruleset that says nothing gets the engine default');
        $this->start(['sides' => self::SEATS + ['min_to_win' => 1]]);
        $this->assertSame(1, $this->game->ruleset->sides()['min_to_win']);
    }

    public function testALoneSideCannotWinAnEmptyBoardAndTheTurnsKeepRunning(): void
    {
        $this->start();
        $north = $this->join('north');
        $this->end($north['side'], 'conquest');
        $this->settle();
        $this->assertSame(['active', null, null], [$this->round()['status'], $this->round()['end_reason'], $this->round()['winner_id']]);
        $this->assertSame(0, count($this->rules?->ends ?? []), 'the ruleset is not even asked');
        $this->assertSame(2, $this->game->turns->open($this->round)['turn_no'], 'the next turn is open as usual');
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM ord_turns WHERE round_id = :r AND status = 'resolved'", ['r' => $this->round]));
    }

    public function testTheWinCountsOnceASecondSideHasJoined(): void
    {
        $this->start();
        $north = $this->join('north');
        $this->end($north['side'], 'conquest');
        $this->settle();
        $this->assertSame('active', $this->round()['status']);
        $this->join('south');
        $this->settle();
        $this->assertSame(['ended', 'conquest', $north['side']], [$this->round()['status'], $this->round()['end_reason'], $this->round()['winner_id']]);
    }

    public function testASideThatIsOutOfPlayDoesNotCountTowardsTheMinimum(): void
    {
        $this->start();
        $north = $this->join('north');
        $south = $this->join('south');
        $this->end($north['side'], 'conquest');
        $this->assertTrue($this->game->sides->retire($this->round, $south['side']));
        $this->settle();
        $this->assertSame('active', $this->round()['status'], 'one side left in play is a lone side');
    }

    public function testARulesetThatLowersTheMinimumLetsALoneSideWin(): void
    {
        $this->start(['sides' => self::SEATS + ['min_to_win' => 1]]);
        $north = $this->join('north');
        $this->end($north['side'], 'conquest');
        $this->settle();
        $this->assertSame(['ended', $north['side']], [$this->round()['status'], $this->round()['winner_id']]);
    }

    public function testARulesetThatRaisesTheMinimumHoldsBackTheWinUntilEnoughSidesAreIn(): void
    {
        $this->start(['sides' => ['mode' => 'spawn', 'spawn' => ['footman'], 'max' => 4, 'min_to_win' => 3]]);
        $ann = $this->spawn('Ann');
        $this->spawn('Bob');
        $this->end($ann['side'], 'conquest');
        $this->settle();
        $this->assertSame('active', $this->round()['status'], 'two sides are not three');
        $this->spawn('Cat');
        $this->settle();
        $this->assertSame(['ended', $ann['side']], [$this->round()['status'], $this->round()['winner_id']]);
    }

    public function testTheRoundsTimeAndTheAdminStillEndItWithTooFewSides(): void
    {
        $this->start();
        $this->join('north');
        $this->settle();
        $this->assertTrue($this->game->rounds->end($this->round), 'an admin ends it as always');
        $this->assertSame('ended', $this->round()['status']);
        $this->assertSame('admin', $this->round()['end_reason']);

        $this->start();
        $this->join('north');
        $this->clock->set(self::at(11, 0));
        $this->assertSame(1, $this->game->rounds->endDue(), 'and so does its time');
        $this->assertSame(['ended', 'time'], [$this->round()['status'], $this->round()['end_reason']]);
    }

    public function testTheMinimumIsCheckedByTheSchema(): void
    {
        $schema = new OrdersRulesetSchema();
        $config = Rulesets::load('orderstest');
        $with = static fn(array $sides): array => ['sides' => $sides + $config['sides']];
        $this->assertSame([], $schema->validate($with(['min_to_win' => 1]) + $config));
        $this->assertSame([], $schema->validate($with(['min_to_win' => 2]) + $config), 'as many as there are seats is fine');
        foreach ([0, -1, '2', 1.5, null, true] as $bad) {
            $this->assertSame(['sides.min_to_win must be a whole number from 1 to 200'], $schema->validate($with(['min_to_win' => $bad]) + $config),
                'rejects ' . var_export($bad, true));
        }
        $this->assertSame(['sides.min_to_win must be a whole number from 1 to 200'],
            $schema->validate(['sides' => ['mode' => 'spawn', 'spawn' => ['footman'], 'min_to_win' => 201]] + $config), 'and a spawned game has no seats to count');
        $this->assertSame(['sides.min_to_win asks for more sides than the 2 seats, so no round could ever be won'],
            $schema->validate($with(['min_to_win' => 3]) + $config));
        $spawn = ['mode' => 'spawn', 'spawn' => ['footman'], 'max' => 2];
        $this->assertSame([], $schema->validate(['sides' => $spawn + ['min_to_win' => 2]] + $config));
        $this->assertSame([], $schema->validate(['sides' => ['mode' => 'spawn', 'spawn' => ['footman'], 'min_to_win' => 5]] + $config), 'no limit, no check');
        $this->assertSame(['sides.min_to_win asks for more sides than sides.max allows, so no round could ever be won'],
            $schema->validate(['sides' => $spawn + ['min_to_win' => 3]] + $config));
    }

    public function testReedmereStillValidatesAndKeepsTheDefault(): void
    {
        $config = Rulesets::load('reedmere');
        $this->assertSame([], (new OrdersRulesetSchema())->validate($config));
        $this->assertSame(ConfigOrdersRuleset::MIN_TO_WIN, (new ConfigOrdersRuleset($config))->sides()['min_to_win']);
    }

    // ------------------------------------------------------------------ level sides share a place

    /** @param array<string,mixed> $changes */
    private function three(array $changes = []): void
    {
        parent::start(['sides' => ['mode' => 'spawn', 'spawn' => ['footman', 'footman'], 'max' => 4], 'score' => ['unit' => 0]] + $changes);
    }

    /** Give the sides these scores, in the order they joined. @param list<int> $scores @param list<array{side:int}> $sides */
    private function score(array $sides, array $scores): void
    {
        foreach ($scores as $i => $score) {
            $this->db()->execute('UPDATE ord_sides SET score = :n WHERE side_id = :s', ['n' => $score, 's' => $sides[$i]['side']]);
        }
    }

    public function testSidesLevelOnScoreAndUnitsShareARankAndTheNextOneSkipsAhead(): void
    {
        $this->three();
        $sides = [$this->spawn('Ann'), $this->spawn('Bob'), $this->spawn('Cat')];
        $this->score($sides, [50, 50, 30]);
        $rows = $this->game->rankings($this->round, 10);
        $this->assertSame([$sides[0]['side'], $sides[1]['side'], $sides[2]['side']], array_column($rows, 'side_id'), 'in a stable order');
        $this->assertSame([1, 1, 3], array_column($rows, 'rank'));
        $this->assertSame([1, 1, 3], array_map(fn(array $s): int => $this->game->sides->rank($this->round, $s['side']), $sides));
        $this->assertSame([1, 1, 3], array_column($this->game->sides->standings($this->db(), $this->round), 'rank'));
        $this->assertSame([1, 1, 3], array_column($this->game->rankings($this->round, 10, 'units'), 'rank'), 'and when sorted by units');
        $this->assertSame([1, 1], array_column($this->game->rankings($this->round, 2), 'rank'), 'a short list keeps the same places');
    }

    public function testMoreUnitsBreakATieOnlyWhenTheTiebreakIsUnits(): void
    {
        foreach (['units', 'none'] as $tiebreak) {
            $this->three(['rankings' => ['tiebreak' => $tiebreak]]);
            $sides = [$this->spawn('Ann'), $this->spawn('Bob'), $this->spawn('Cat')];
            $this->score($sides, [40, 40, 40]);
            $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $sides[1]['units'][0]]);
            $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $sides[2]['units'][0]]);
            $rows = $this->game->rankings($this->round, 10);
            $byName = array_column($rows, 'rank', 'name');
            $this->assertSame($tiebreak === 'units' ? ['Ann' => 1, 'Bob' => 2, 'Cat' => 2] : ['Ann' => 1, 'Bob' => 1, 'Cat' => 1], $byName, $tiebreak);
        }
    }

    public function testASideOutOfPlayIsRankedBelowTheRestInTheFinalStandings(): void
    {
        $this->three();
        $sides = [$this->spawn('Ann'), $this->spawn('Bob'), $this->spawn('Cat')];
        $this->score($sides, [50, 50, 50]);
        $this->game->sides->retire($this->round, $sides[2]['side']);
        $final = $this->game->sides->standings($this->db(), $this->round);
        $this->assertSame([[1, 'active'], [1, 'active'], [3, 'out']], array_map(static fn(array $s): array => [$s['rank'], $s['status']], $final));
    }

    // ------------------------------------------------------------------ a tie at the end is shared

    /** @return list<array<string,mixed>> the round_ended news */
    private function endedNews(): array
    {
        return array_values(array_filter($this->game->news->feed($this->round), static fn(array $n): bool => $n['event'] === 'round_ended'));
    }

    public function testARoundThatEndsLevelSharesFirstPlaceInsteadOfGivingItToTheFirstToJoin(): void
    {
        $this->start();
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->end(null, 'stalemate');
        $this->settle();
        $this->assertSame(['ended', null], [$this->round()['status'], $this->round()['winner_id']]);
        $results = $this->game->rounds->results($this->round);
        $this->assertSame([1, 1], array_column($results, 'rank'), 'both are first');
        $this->assertSame(['Ash', 'Bram'], array_column($results, 'name'), 'listed in a stable order');
        $this->assertSame([1, 1], array_column($this->game->rounds->hallOfFame($this->round)['side'] ?? [], 'rank'));
        $this->assertSame([], array_keys(array_diff_key($this->game->rounds->hallOfFame($this->round), ['side' => 1])), 'and no one is named the winner');
        $news = $this->endedNews();
        $this->assertSame(1, count($news));
        $this->assertSame(['shared', 1], [$news[0]['params']['placed'], $news[0]['params']['others']]);
        $text = (new Lang('test'))->t('news.round_ended', $news[0]['params']);
        $this->assertTrue(str_contains($text, 'Ash and 1 more share first place.'), $text);
    }

    public function testARoundThatEndsWithOneSideAheadStillNamesIt(): void
    {
        $this->start(['score' => ['unit' => 10]]);
        $this->join('north', 'Ash');
        $south = $this->join('south', 'Bram');
        $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $south['units'][0]]);
        $this->end(null, 'stalemate');
        $this->settle();
        $news = $this->endedNews();
        $this->assertSame(['first', 'Ash'], [$news[0]['params']['placed'], $news[0]['params']['winner']]);
        $this->assertSame(false, isset($news[0]['params']['others']));
        $this->assertSame([1, 2], array_column($this->game->rounds->results($this->round), 'rank'));
    }

    public function testADeclaredWinnerStaysFirstAndTheSideLevelWithItIsSecond(): void
    {
        $this->start();
        $this->join('north', 'Ash');
        $south = $this->join('south', 'Bram');
        $this->end($south['side'], 'conquest');
        $this->settle();
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Bram', 'Ash'], array_column($results, 'name'));
        $this->assertSame([1, 2], array_column($results, 'rank'), 'the ruleset named a winner, so there is one');
        $this->assertSame('declared', $this->endedNews()[0]['params']['placed']);
    }

    public function testATimedRoundEndsLevelAndSharesToo(): void
    {
        $this->start();
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->clock->set(self::at(11, 0));
        $this->assertSame(1, $this->game->rounds->endDue());
        $this->assertSame([1, 1], array_column($this->game->rounds->results($this->round), 'rank'));
        $this->assertSame('shared', $this->endedNews()[0]['params']['placed']);
    }

    // ------------------------------------------------------------------ how the round ended, on the Hall of Fame (#366)

    public function testAnOrdersRoundKeepsItsReasonAndTheHallOfFameSaysHowItEnded(): void
    {
        $this->start();
        $this->join('north', 'Ash');
        $south = $this->join('south', 'Bram');
        $this->end($south['side'], 'conquest');
        $this->settle();
        $this->assertSame('conquest', $this->game->rounds->past()[0]['end_reason']);
        $this->assertContains('<p class="round-end">Round 1 ended: Conquest. Bram took the round with a score of 0.</p>', $this->hallPage(),
            'the family default, for a reason the ruleset worded itself');

        $this->start();
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->clock->set(self::at(11, 0));
        $this->game->rounds->endDue();
        $this->assertSame('time', $this->game->rounds->past()[0]['end_reason']);
        $this->assertContains('<p class="round-end">Round 1 ran to its end date with Ash and Bram level at the top, each with a score of 0.</p>', $this->hallPage());
    }

    public function testAnOrdersRoundThatEndedBeforeItsReasonWasKeptShowsNoLine(): void
    {
        $this->start();
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->db()->execute('UPDATE rounds SET end_reason = NULL WHERE round_id = :r', ['r' => $this->round]);
        $this->assertNotContains('round-end', $this->hallPage());
    }

    // ------------------------------------------------------------------ the Hall of Fame names no winner for a shared first place

    /** The Hall of Fame page as a visitor sees it. */
    private function hallPage(): string
    {
        $lang = new Lang('test');
        $view = new View(['config' => static::$config, 'csrf' => new Csrf(new Session()), 'gameName' => 'Test', 'admin' => false,
            'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [], 'moduleLinks' => [], 'adminLinks' => []]);
        return (new HomeController($view, $this->game, $lang))->hallOfFame();
    }

    /** The winner cell and the score cell of the first row of the list of past rounds. @return array{string, string} */
    private function pastRow(): array
    {
        $page = $this->hallPage();
        $table = substr($page, (int)strpos($page, 'Past rounds'));
        $this->assertSame(1, preg_match('~<td><a href="/hall-of-fame/\d+">.*?</td>\s*<td>.*?</td>\s*<td>.*?</td>\s*<td>(.*?)</td>\s*<td class="num">(.*?)</td>~s', $table, $m), $table);
        return [$m[1], $m[2]];
    }

    public function testAnAdminEndedRoundWithThreeLeadersLevelHasNoSingleWinner(): void
    {
        $this->three();
        $this->spawn('Ann');
        $this->spawn('Bob');
        $this->spawn('Cat');
        $this->assertTrue($this->game->rounds->end($this->round), 'the admin ends it');
        $this->assertSame(['Ann', 'Bob', 'Cat'], array_column($this->game->rounds->leaders($this->round), 'name'));
        $this->assertSame([1, 1, 1], array_column($this->game->rounds->results($this->round), 'rank'));
        [$winner, $score] = $this->pastRow();
        $this->assertContains('Ann, Bob and Cat', $winner, 'the shared first place names every side at the top');
        $this->assertContains('shared first place', $winner);
        $this->assertNotContains('nobody', $winner);
        $this->assertNotContains('(', $winner, 'and no one player is credited');
        $this->assertSame('0', $score);
    }

    public function testTwoSidesLevelAtTheTopShareTheRowEvenWhenAThirdIsBehind(): void
    {
        $this->three(['score' => ['unit' => 10]]);
        $this->spawn('Ann');
        $this->spawn('Bob');
        $cat = $this->spawn('Cat');
        $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $cat['units'][0]]);
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame(['Ann', 'Bob'], array_column($this->game->rounds->leaders($this->round), 'name'));
        [$winner] = $this->pastRow();
        $this->assertContains('Ann and Bob', $winner);
        $this->assertNotContains('Cat', $winner);
    }

    public function testAClearLeaderStillWinsTheRowOfTheHallOfFame(): void
    {
        $this->start(['score' => ['unit' => 10]]);
        $this->join('north', 'Ash');
        $south = $this->join('south', 'Bram');
        $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $south['units'][0]]);
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame(['Ash'], array_column($this->game->rounds->leaders($this->round), 'name'));
        [$winner, $score] = $this->pastRow();
        $this->assertContains('Ash', $winner);
        $this->assertNotContains('shared', $winner);
        $this->assertNotContains('Bram', $winner);
        $this->assertSame('20', $score);
    }

    public function testACrownWinNamesItsWinnerEvenWhenTheScoresAreLevel(): void
    {
        $this->start();
        $this->join('north', 'Ash');
        $south = $this->join('south', 'Bram');
        $this->end($south['side'], 'conquest');
        $this->settle();
        $this->assertSame(['Bram'], array_column($this->game->rounds->leaders($this->round), 'name'));
        $this->assertSame('Bram', $this->game->rounds->hallOfFame($this->round)['winner'][0]['name'], 'the Hall of Fame has a winner entry');
        [$winner] = $this->pastRow();
        $this->assertContains('Bram', $winner);
        $this->assertNotContains('Ash', $winner);
        $this->assertNotContains('shared', $winner);
    }
}

/** A ruleset that ends the round with whatever it was given, and notes each time it was asked. */
final class EndingRuleset extends ConfigOrdersRuleset
{
    /** @var list<Board> */
    public array $ends = [];

    public ?RoundOutcome $end = null;

    public function roundEnd(array $sides, Board $board): ?RoundOutcome
    {
        $this->ends[] = $board;
        return $this->end;
    }
}

<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Lang;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Core\Scheduler;
use RealmForge\Core\View;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\Game;
use RealmForge\Engine\World;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Contracts\Strike;
use RealmForge\Shared\Contracts\Wallet;
use RealmForge\Shared\Events\EventsFeature;
use RealmForge\Shared\Events\EventsService;
use RealmForge\Shared\Offers\OffersService;

require_once __DIR__ . '/CombatTest.php';  // FixedRandom
require_once __DIR__ . '/PoolsTest.php';   // MemoryPurse
require_once __DIR__ . '/TitlesTest.php';  // MemoryRanked, MemoryBoons
require_once __DIR__ . '/OffersTest.php';  // MemoryRoster

/** A family's Strike that only records what it was asked. */
final class MemoryStrike implements Strike
{
    /** @var list<array{string, list<string>}> event and the owner keys it was given */
    public array $calls = [];

    public function strike(int $roundId, string $event, array $owners, Random $random): int
    {
        $this->calls[] = [$event, array_map(static fn(Owner $o): string => $o->key(), $owners)];
        return count($owners);
    }
}

/** A Purse that cannot change one owner, to show a failed owner does not stop the others. */
final class BrokenPurse implements Purse
{
    public function __construct(private MemoryPurse $inner, private string $broken) {}

    public function change(Owner $owner, callable $change): mixed
    {
        if ($owner->key() === $this->broken) {
            throw new \RuntimeException('the purse of ' . $owner->key() . ' is stuck');
        }
        return $this->inner->change($owner, $change);
    }

    public function owners(int $roundId, string $resource): array
    {
        return $this->inner->owners($roundId, $resource);
    }

    public function resources(): array
    {
        return $this->inner->resources();
    }
}

/**
 * Engine 0.4.0 part 4, batch 2 (docs/ENGINE_PLAN.md): round-wide random events, a shared feature, on the `test` ruleset
 * (tests/rulesets/test.php) with an `events` section: a game year of 5 days, one event a year, and `feast`: +100 food
 * and income x1.1 for 6 hours, to every empire. T0 is 2027-01-15 08:00 UTC, so round day 1 ends 16 hours in and day 3
 * begins 40 hours in. A new empire has 1000 gold, 500 food and no ore (`ore` says `trade: false`).
 */
final class EventsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['resources']['ore']['trade'] = false;
        $c['offers'] = ['gift' => ['gives' => ['resources' => ['ore' => 10]], 'hours' => 5]];
        $c['events'] = ['year_days' => 5, 'per_year' => 1, 'list' => [
            'feast' => ['resources' => ['food' => 100], 'effects' => ['modifiers' => ['income' => 1.1], 'hours' => 6]],
        ]];
        return $c;
    }

    /** @param array<string,mixed> $list the events, in place of feast; $more sets year_days and per_year */
    private static function with(array $list, array $more = []): array
    {
        $c = self::config();
        $c['events'] = $more + $c['events'];
        $c['events']['list'] = $list;
        return $c;
    }

    /** @return array<string,mixed> the test ruleset as a WorldCalendar game with a 30-minute day */
    private static function days(): array
    {
        $c = self::config();
        $c['turn_model'] = 'WorldCalendar';
        $c['pace'] = ['day_minutes' => 30, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0];
        return $c;
    }

    /** @param array<string,mixed>|RulesetInterface|null $ruleset */
    private function play(array|RulesetInterface|null $ruleset = null): void
    {
        $ruleset = $ruleset instanceof RulesetInterface ? $ruleset : new ConfigRuleset($ruleset ?? self::config());
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function events(): EventsService
    {
        return $this->game->events ?? throw new \LogicException('no events');
    }

    /** @return array<string,int> */
    private function held(Empire $e): array
    {
        return $this->reload($e)->state->resources + ['gold' => 0, 'food' => 0, 'ore' => 0];
    }

    /** Put a drawn event in the table, due on a day, as the year's draw would have. */
    private function due(string $key, int $day = 1, int $year = 1, int $slot = 1): void
    {
        $this->db()->execute('INSERT INTO round_events (round_id, year, slot, event_key, due_day) VALUES (:r, :y, :s, :k, :d)',
            ['r' => $this->round, 'y' => $year, 's' => $slot, 'k' => $key, 'd' => $day]);
    }

    /** @return list<array<string,mixed>> */
    private function rows(): array
    {
        return $this->db()->fetchAll('SELECT year, slot, event_key, due_day, struck_at, hit FROM round_events ORDER BY year, slot');
    }

    /** @param list<Empire> $empires @return list<string> the names of those whose held amount of a resource is not what it began as */
    private function changed(array $empires, string $resource, int $began): array
    {
        return array_values(array_map(fn(Empire $e): string => $e->name,
            array_filter($empires, fn(Empire $e): bool => ($this->held($e)[$resource] ?? 0) !== $began)));
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, subject:?string}> */
    private function ownNews(Empire $e): array
    {
        return array_values(array_filter($this->game->news->forSubject($this->round, $e->id, 200),
            static fn(array $n): bool => $n['event'] !== 'founded'));
    }

    // ------------------------------------------------------------------ the rules

    public function testTheSchemaChecksEvents(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem = function (string $path, callable $break): void {
            $c = self::config();
            $break($c);
            $errors = implode("\n", (new RulesetSchema())->validate($c));
            $this->assertContains($path, $errors, "expected a problem at $path");
        };
        $problem('events must be a list', function (array &$c): void { $c['events'] = []; });
        $problem('events.list must be a list of events', function (array &$c): void { $c['events']['list'] = []; });
        $problem('events.list must be a list of events', function (array &$c): void { unset($c['events']['list']); });
        $problem('events.year_days must be a whole number from 1 to 3650', function (array &$c): void { $c['events']['year_days'] = 0; });
        $problem('events.per_year must be a whole number from 1 to 20', function (array &$c): void { $c['events']['per_year'] = 21; });
        $problem('events.luck is not a known setting', function (array &$c): void { $c['events']['luck'] = 1; });
        $problem('events.list.Bad must be a key', function (array &$c): void { $c['events']['list']['Bad'] = $c['events']['list']['feast']; });
        $problem('events.list.feast must be a list of settings', function (array &$c): void { $c['events']['list']['feast'] = 'party'; });
        $problem('events.list.feast.mood is not a known setting', function (array &$c): void { $c['events']['list']['feast']['mood'] = 1; });
        $problem('events.list.feast.weight must be a whole number from 1 to 1000', function (array &$c): void { $c['events']['list']['feast']['weight'] = 0; });
        $problem('events.list.feast must do something', function (array &$c): void { $c['events']['list']['feast'] = ['weight' => 2]; });
        $problem('events.list.feast.resources.gems is not a known resource', function (array &$c): void { $c['events']['list']['feast']['resources'] = ['gems' => 5]; });
        $problem('events.list.feast.resources.food must be a whole number, not 0', function (array &$c): void { $c['events']['list']['feast']['resources'] = ['food' => 0]; });
        $problem('events.list.feast.resources.food must be a whole number', function (array &$c): void { $c['events']['list']['feast']['resources'] = ['food' => 1.5]; });
        $problem('events.list.feast.resources.food must be a number or a list with percent', function (array &$c): void {
            $c['events']['list']['feast']['resources'] = ['food' => ['percent' => -101]];
        });
        $problem('events.list.feast.resources.food must be a number or a list with percent', function (array &$c): void {
            $c['events']['list']['feast']['resources'] = ['food' => ['pct' => 5]];
        });
        $problem('events.list.feast.effects.hours', function (array &$c): void { $c['events']['list']['feast']['effects']['hours'] = 0; });
        $problem('events.list.feast.effects.modifiers.luck is not a known modifier', function (array &$c): void {
            $c['events']['list']['feast']['effects']['modifiers'] = ['luck' => 1.2];
        });
        $problem('events.list.feast.scope must be', function (array &$c): void { $c['events']['list']['feast']['scope'] = 'some'; });
        $problem('events.list.feast.scope must have one of share, top or bottom', function (array &$c): void { $c['events']['list']['feast']['scope'] = ['top' => 1, 'bottom' => 1]; });
        $problem('events.list.feast.scope.share must be a number above 0', function (array &$c): void { $c['events']['list']['feast']['scope'] = ['share' => 0]; });
        $problem('events.list.feast.scope.top must be a whole number from 1 to 1000', function (array &$c): void { $c['events']['list']['feast']['scope'] = ['top' => 0]; });
        $problem('events.list.feast.scope.by goes with top or bottom', function (array &$c): void { $c['events']['list']['feast']['scope'] = ['share' => 0.5, 'by' => 'land']; });
        $problem('events.list.feast.scope.by must be one of score, land', function (array &$c): void { $c['events']['list']['feast']['scope'] = ['top' => 2, 'by' => 'luck']; });
        $problem('events.list.feast.scope.color is not a known setting', function (array &$c): void { $c['events']['list']['feast']['scope'] = ['top' => 2, 'color' => 'red']; });
        $problem('events.list.feast.hook must be true or false', function (array &$c): void { $c['events']['list']['feast']['hook'] = 'yes'; });
        $problem('events.list.feast.offer must be a kind of the offers section', function (array &$c): void { $c['events']['list']['feast']['offer'] = 'nope'; });
        $problem('events.list.feast.offer must be a kind of the offers section', function (array &$c): void { unset($c['offers']); $c['events']['list']['feast']['offer'] = 'gift'; });
        // the good forms
        $good = self::with([
            'a' => ['hook' => true], 'b' => ['offer' => 'gift'], 'c' => ['scope' => ['bottom' => 3, 'by' => 'networth'], 'resources' => ['gold' => ['percent' => -10]]],
            'd' => ['scope' => ['share' => 0.25], 'resources' => ['ore' => 5, 'food' => ['percent' => 12.5]]],
        ], ['year_days' => 1, 'per_year' => 20]);
        $this->assertSame([], (new RulesetSchema())->validate($good));
        $this->assertSame(EventsFeature::KEY, 'events');
    }

    public function testTheYearsDrawHappensOnceAndIsStable(): void
    {
        $this->play(self::with([
            'feast' => ['weight' => 1, 'resources' => ['food' => 100]],
            'tax' => ['weight' => 3, 'resources' => ['gold' => -10]],
        ], ['per_year' => 2]));
        $this->dice->queue(0.5, 2.5, 3.9, 4.9); // slot 1: feast (roll under 1), day 3; slot 2: what is left, tax, day 5
        $this->assertSame(['drawn' => 2, 'struck' => 0], $this->events()->run($this->round));
        $first = $this->rows();
        $this->assertSame([[1, 1, 'feast', 3], [1, 2, 'tax', 5]], array_map(static fn(array $r): array =>
            [(int)$r['year'], (int)$r['slot'], (string)$r['event_key'], (int)$r['due_day']], $first));
        $this->assertSame(['drawn' => 0, 'struck' => 0], $this->events()->run($this->round), 'not again');
        $this->clock->advance(self::HOUR);
        $this->assertSame(['drawn' => 0, 'struck' => 0], $this->events()->run($this->round));
        $this->assertSame($first, $this->rows(), 'the same draw, whatever the dice say now');
        $this->assertSame(0, $this->events()->draw($this->round, 1), 'drawing the year directly is refused too');

        // the next year (days 6 to 10) starts 112 hours in; the dice roll again, and a year nobody ran in stays undrawn
        $this->clock->advance(112 * self::HOUR);
        $this->dice->queue(3.5, 0.0, 2.0, 1.0); // slot 1: tax (roll past feast), day 6; slot 2: feast, day 7
        $this->assertSame(['drawn' => 2, 'struck' => 3], $this->events()->run($this->round), 'the old year strikes late; the new one is due too');
        $this->assertSame([[1, 'feast'], [1, 'tax'], [2, 'tax'], [2, 'feast']], array_map(static fn(array $r): array =>
            [(int)$r['year'], (string)$r['event_key']], $this->rows()));
        $this->clock->advance(5 * 24 * self::HOUR * 2); // two years on: year 4 only
        $this->dice->queue(0.0, 0.0, 0.0, 0.0);
        $this->events()->run($this->round);
        $this->assertSame([1, 1, 2, 2, 4, 4], array_map(static fn(array $r): int => (int)$r['year'], $this->rows()));
    }

    public function testAnEventStrikesOnItsDueDayOnceInUtcDays(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->dice->queue(0.5, 2.5); // feast, on day 3: 40 hours in
        $this->events()->run($this->round);
        $this->clock->advance(39 * self::HOUR);
        $this->assertSame(['drawn' => 0, 'struck' => 0], $this->events()->run($this->round), 'day 2 still');
        $this->assertSame(500, $this->held($ann)['food']);
        $this->clock->advance(2 * self::HOUR);
        $this->assertSame(['drawn' => 0, 'struck' => 1], $this->events()->run($this->round), 'day 3');
        $this->assertSame(600, $this->held($ann)['food']);
        $row = $this->rows()[0];
        $this->assertSame([self::T0 + 41 * self::HOUR, 1], [(int)$row['struck_at'], (int)$row['hit']]);
        $this->assertSame(['drawn' => 0, 'struck' => 0], $this->events()->run($this->round), 'once');
        $this->clock->advance(self::HOUR);
        $this->assertSame(['drawn' => 0, 'struck' => 0], $this->events()->run($this->round));
        $this->assertSame(600, $this->held($ann)['food'], 'no second strike');
        // a strike that was claimed is never taken again, even when it is asked for directly
        $this->assertSame(0, $this->events()->strikeDue($this->round, 99));
        $this->assertSame(600, $this->held($ann)['food']);
    }

    public function testAnEventsDueDayIsAnInGameDayInACalendarGame(): void
    {
        $this->play(self::days()); // a game day is 30 minutes, so a game year is 150 minutes
        $ann = $this->newEmpire('ann');
        $this->dice->queue(0.5, 2.5); // day 3 begins 60 minutes in
        $this->assertSame(['drawn' => 1, 'struck' => 0], $this->events()->run($this->round));
        $this->clock->advance(59 * 60);
        $this->assertSame(['drawn' => 0, 'struck' => 0], $this->events()->run($this->round));
        $this->clock->advance(60);
        $this->assertSame(['drawn' => 0, 'struck' => 1], $this->events()->run($this->round));
        $this->assertSame(600, $this->held($ann)['food']);
        // the second year (days 6 to 10) starts 150 minutes in
        $this->clock->advance(90 * 60);
        $this->dice->queue(0.5, 0.0);
        $this->assertSame(['drawn' => 1, 'struck' => 1], $this->events()->run($this->round));
        $this->assertSame([1, 2], array_map(static fn(array $r): int => (int)$r['year'], $this->rows()));
        $this->assertSame(700, $this->held($ann)['food']);
        $game = $this->game->roundInfo($this->round);
        $row = array_values(array_filter(array_column($game, 'rows', 'key')['events'], static fn(array $r): bool => $r['key'] === 'year_days'))[0];
        $this->assertSame('5 game days', $row['value'], 'the Round page says in-game days');
    }

    public function testAnEventTheRulesetNoLongerHasIsClaimedAndSkipped(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->due('ghost');
        $this->assertSame(0, $this->events()->strikeDue($this->round, 1));
        $this->assertSame(500, $this->held($ann)['food']);
        $this->assertTrue($this->rows()[0]['struck_at'] !== null, 'claimed, so it is not asked for again');
        $this->assertSame([], array_filter($this->game->news->feed($this->round, 50), static fn(array $n): bool => $n['event'] === 'round_event'));
    }

    // ------------------------------------------------------------------ scopes

    /** @return list<Empire> ann, bob, cy and dee, scored 100, 300, 200 and 50 and worth 5, 1, 9 and 3 */
    private function four(): array
    {
        $out = [];
        foreach (['ann' => [100, 5], 'bob' => [300, 1], 'cyd' => [200, 9], 'dee' => [50, 3]] as $name => [$score, $worth]) {
            $e = $this->newEmpire($name);
            $this->db()->execute('UPDATE empires SET score = :s, networth = :n WHERE empire_id = :id', ['s' => $score, 'n' => $worth, 'id' => $e->id]);
            $out[] = $e;
        }
        return $out;
    }

    public function testScopeAllHitsEveryEmpireInPlay(): void
    {
        $this->play();
        $empires = $this->four();
        $this->db()->execute("UPDATE empires SET status = 'dead' WHERE empire_id = :id", ['id' => $empires[1]->id]);
        $this->due('feast');
        $this->assertSame(1, $this->events()->strikeDue($this->round, 1));
        $this->assertSame(['Annria', 'Cydria', 'Deeria'], $this->changed($empires, 'food', 500), 'bob is out of play');
        $this->assertSame(3, (int)$this->rows()[0]['hit']);
    }

    public function testScopeShareDrawsThatShareAtRandomAndAtLeastOne(): void
    {
        $this->play(self::with(['half' => ['scope' => ['share' => 0.5], 'resources' => ['ore' => 20]],
            'few' => ['scope' => ['share' => 0.1], 'resources' => ['ore' => 20]]]));
        $empires = $this->four();
        $this->due('half');
        $this->dice->queue(0.0, 0.99); // the first of four, then the last of the three left
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(['Annria', 'Deeria'], $this->changed($empires, 'ore', 0));
        $this->assertSame(2, (int)$this->rows()[0]['hit']);

        $this->due('few', 1, 1, 2);
        $this->dice->queue(0.6); // 0.1 of four rounds to none: one is drawn all the same: the third (0.6 of four)
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(['Annria', 'Cydria', 'Deeria'], $this->changed($empires, 'ore', 0), 'cy got 20 too');
        $this->assertSame(1, (int)$this->rows()[1]['hit']);
        $this->assertSame(20, $this->held($empires[2])['ore']);
    }

    public function testScopesTopAndBottomRankByScoreThroughRanked(): void
    {
        $this->play(self::with([
            'boom' => ['scope' => ['top' => 2], 'resources' => ['ore' => 7]],
            'bust' => ['scope' => ['bottom' => 1], 'resources' => ['ore' => 8]],
            'rich' => ['scope' => ['top' => 1, 'by' => 'networth'], 'resources' => ['ore' => 9]],
            'poor' => ['scope' => ['bottom' => 2, 'by' => 'networth'], 'resources' => ['ore' => 10]],
        ]));
        [$ann, $bob, $cy, $dee] = $empires = $this->four();
        // a hit re-scores an empire, so each step starts from the same standings
        $reset = function () use ($empires): void {
            foreach ($empires as $i => $e) {
                $this->db()->execute('UPDATE empires SET score = :s, networth = :n WHERE empire_id = :id',
                    ['s' => [100, 300, 200, 50][$i], 'n' => [5, 1, 9, 3][$i], 'id' => $e->id]);
            }
        };
        $this->due('boom');
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(['Bobria', 'Cydria'], $this->changed($empires, 'ore', 0), 'the two best scores');
        $this->assertSame(2, (int)$this->rows()[0]['hit']);

        $reset();
        $this->due('bust', 1, 1, 2);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(8, $this->held($dee)['ore'], 'the lowest score');
        $this->assertSame(0, $this->held($ann)['ore']);

        $reset();
        $this->due('rich', 1, 1, 3);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(16, $this->held($cy)['ore'], 'cy is worth the most (9): 7 from boom and 9 now');

        $reset();
        $this->due('poor', 1, 1, 4);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame([0, 17, 18], [$this->held($ann)['ore'], $this->held($bob)['ore'], $this->held($dee)['ore']],
            'bob (worth 1) and dee (worth 3) are the two least worth; ann (5) is not');

        // an empire out of play is never ranked in
        $reset();
        $this->db()->execute("UPDATE empires SET status = 'dead' WHERE empire_id = :id", ['id' => $bob->id]);
        $this->db()->execute('UPDATE empires SET score = 400 WHERE empire_id = :id', ['id' => $dee->id]);
        $ore = [$this->held($dee)['ore'], $this->held($cy)['ore'], $this->held($bob)['ore']];
        $this->due('boom', 1, 2, 1);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame([$ore[0] + 7, $ore[1] + 7, $ore[2]], [$this->held($dee)['ore'], $this->held($cy)['ore'], $this->held($bob)['ore']],
            'dee leads now, then cy; bob, who was second, is dead');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT hit FROM round_events WHERE year = 2'));
    }

    // ------------------------------------------------------------------ what a strike does

    public function testGivingAndTakingByNumberAndPercentNeverGoesBelowZero(): void
    {
        $this->play(self::with([
            'mix' => ['resources' => ['gold' => ['percent' => -10], 'food' => -2000, 'ore' => 7]],
            'more' => ['resources' => ['gold' => ['percent' => 15.5], 'ore' => ['percent' => -50], 'food' => ['percent' => -100]]],
            'odd' => ['resources' => ['gold' => ['percent' => -33]]],
        ]));
        $ann = $this->newEmpire('ann');
        $this->due('mix');
        $this->events()->strikeDue($this->round, 1);
        $held = $this->held($ann);
        $this->assertSame([900, 0, 7], [$held['gold'], $held['food'], $held['ore']], 'a tenth of the gold, all the food it had, and ore from nowhere');
        $news = $this->ownNews($ann)[0];
        $this->assertSame([['ore' => 7], ['gold' => 100, 'food' => 500]], [$news['params']['gave'], $news['params']['took']],
            'the notice says what was actually taken: 500 food, not 2000');

        $this->due('more', 1, 1, 2);
        $this->events()->strikeDue($this->round, 1);
        $held = $this->held($ann);
        $this->assertSame([900 + 139, 0, 4], [$held['gold'], $held['food'], $held['ore']], '15.5% of 900 rounded down, half of 7 rounded down, none of no food');
        $this->assertSame([['gold' => 139], ['ore' => 3]], [$this->ownNews($ann)[0]['params']['gave'], $this->ownNews($ann)[0]['params']['took']]);

        $this->due('odd', 1, 1, 3);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(1039 - 342, $this->held($ann)['gold'], 'a third of 1039 is 342.9: 342');
    }

    public function testATimedEffectIsGrantedWithTheEventsSource(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->due('feast');
        $this->events()->strikeDue($this->round, 1);
        $fx = $this->db()->fetchAll('SELECT modifier, value, source, expires_at FROM empire_effects WHERE empire_id = :e', ['e' => $ann->id]);
        $this->assertSame([['income', 1.1, 'event:feast', self::T0 + 6 * self::HOUR]], array_map(static fn(array $r): array =>
            [$r['modifier'], (float)$r['value'], $r['source'], (int)$r['expires_at']], $fx));
        $this->assertTrue(isset($this->reload($ann)->state->effects['income']), 'the empire has it while it lasts');
        // the same event again in a later year replaces its own earlier effect
        $this->clock->advance(3 * self::HOUR);
        $this->due('feast', 1, 2, 1);
        $this->events()->strikeDue($this->round, 1);
        $fx = $this->db()->fetchAll('SELECT expires_at FROM empire_effects WHERE empire_id = :e', ['e' => $ann->id]);
        $this->assertSame([self::T0 + 9 * self::HOUR], array_map(static fn(array $r): int => (int)$r['expires_at'], $fx));
    }

    public function testTheStrikePostsPublicNewsAndANoticeToEachEmpireHit(): void
    {
        $this->play(self::with(['feast' => ['scope' => ['top' => 1], 'resources' => ['food' => 100]]]));
        [$ann, $bob] = $this->four();
        $this->due('feast');
        $this->events()->strikeDue($this->round, 1);
        $public = array_values(array_filter($this->game->news->feed($this->round, 50), static fn(array $n): bool => $n['event'] === 'round_event'));
        $this->assertSame([['event' => 'feast', 'headline' => 'feast', 'hit' => 1]], array_map(static fn(array $n): array => $n['params'], $public));
        $this->assertSame(['round_event_hit'], array_column($this->ownNews($bob), 'event'));
        $this->assertSame([], $this->ownNews($ann), 'ann was not hit and hears nothing');
        $this->assertSame(['event' => 'feast', 'outcome' => 'feast', 'gave' => ['food' => 100], 'took' => []], $this->ownNews($bob)[0]['params']);
        $this->assertSame(1, $this->game->messages->unread($bob->userId), 'the empire hit has a notice in its mailbox');
        $this->assertSame(0, $this->game->messages->unread($ann->userId));
    }

    public function testAnEventMayPostAnOfferToEachEmpireItHits(): void
    {
        $this->play(self::with(['caravan' => ['offer' => 'gift'], 'both' => ['offer' => 'gift', 'resources' => ['ore' => 1]]]));
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $offers = $this->game->offersOrFail();
        $this->due('caravan');
        $this->events()->strikeDue($this->round, 1);
        foreach ([$ann, $bob] as $e) {
            $this->assertSame(['gift'], array_column($offers->open(EmpirePurse::owner($e)), 'kind'));
            $this->assertSame(['offer_posted', 'round_event_hit'], array_column(array_reverse($this->ownNews($e)), 'event'));
        }
        $this->assertSame(500, $this->held($ann)['food'], 'an event that only posts an offer changes nothing else');
        $this->assertSame('gift', $this->ownNews($ann)[0]['params']['offer']);
        // an empire that already has one open is not offered another (max_open 1) and is still told of the event
        $this->due('both', 1, 1, 2);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame(1, count($offers->open(EmpirePurse::owner($ann))));
        $this->assertSame(1, $this->held($ann)['ore']);
        $this->assertFalse(isset($this->ownNews($ann)[0]['params']['offer']));
    }

    public function testTheRulesetsWorldEventHookDoesTheRest(): void
    {
        $ruleset = new class (self::with([
            'storm' => ['hook' => true, 'scope' => ['top' => 2]],
            'quake' => ['hook' => true, 'resources' => ['ore' => 3]],
        ])) extends ConfigRuleset {
            /** @var list<array{string, list<int>}> */
            public array $seen = [];
            /** @var array<int,int> */
            public array $outside = [];

            public function worldEvent(string $key, World $world, array $empires, Random $random): array
            {
                $this->seen[] = [$key, array_keys($empires)];
                $items = [['event' => 'storm_struck', 'empire' => null, 'params' => ['hit' => count($empires)], 'public' => true]];
                foreach ($empires as $id => $e) {
                    $items[] = ['event' => 'storm_hurt', 'empire' => $id, 'params' => ['empire' => $e['name']], 'resources' => ['gold' => -100]];
                }
                $items[] = ['event' => 'storm_hurt', 'empire' => $this->outside[0] ?? 999, 'params' => ['empire' => 'Outside'], 'resources' => ['gold' => -100]];
                return $items;
            }
        };
        $this->play($ruleset);
        [$ann, $bob, $cy, $dee] = $empires = $this->four();
        $ruleset->outside = [$dee->id];
        $this->due('storm');
        $this->assertSame(1, $this->events()->strikeDue($this->round, 1));
        $this->assertSame([['storm', [$bob->id, $cy->id]]], $ruleset->seen, 'only the empires in scope, oldest first, are handed over');
        $this->assertSame([1000, 900, 900, 1000], array_map(fn(Empire $e): int => $this->held($e)['gold'], $empires),
            'applied to the two in scope; the item for dee, outside it, is left out');
        $this->assertSame(2, (int)$this->rows()[0]['hit'], 'the number of empires the ruleset changed');
        $this->assertSame(['storm_hurt'], array_column($this->ownNews($bob), 'event'));
        $public = array_column($this->game->news->feed($this->round, 50), 'event');
        $this->assertSame(['storm_struck', 'round_event'], array_slice(array_reverse($public), -2), 'the ruleset\'s news, then the event\'s own');

        // an event that also has built-in changes counts the empires in scope, and the hook adds to them
        $this->due('quake', 1, 1, 2);
        $this->events()->strikeDue($this->round, 1);
        $this->assertSame([3, 3, 3, 3], array_map(fn(Empire $e): int => $this->held($e)['ore'], $empires));
        $this->assertSame(['quake', [$ann->id, $bob->id, $cy->id, $dee->id]], $ruleset->seen[1]);
        $this->assertSame(4, (int)$this->rows()[1]['hit']);
        $this->assertSame([], (new ConfigRuleset(self::config()))->worldEvent('x', $this->game->world->of($this->round), [], $this->dice),
            'a config ruleset gives nothing by default, so existing rulesets need no change');
    }

    public function testEventsGoWithTheirRound(): void
    {
        $this->play();
        $this->newEmpire('ann');
        $this->dice->queue(0.5, 0.0);
        $this->events()->run($this->round);
        $this->assertSame(1, count($this->rows()));
        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame([], $this->rows());
    }

    // ------------------------------------------------------------------ the task, the Round page and the demo

    public function testTheEventsTaskDrawsAndStrikesFromTheScheduler(): void
    {
        $this->play();
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertTrue(in_array('events', $scheduler->taskNames(), true));
        $ann = $this->newEmpire('ann');
        $this->dice->queue(0.5, 0.0); // due on day 1
        $result = $scheduler->forceRun('events');
        $this->assertSame(600, $this->held($ann)['food']);
        $this->assertContains('drew 1 event(s), struck 1', json_encode($result, JSON_THROW_ON_ERROR));
        $scheduler->forceRun('events');
        $this->assertSame(600, $this->held($ann)['food'], 'running it again strikes nothing');

        $plain = self::config();
        unset($plain['events']);
        $other = new Scheduler($this->db());
        (new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice))->schedule($other);
        $this->assertFalse(in_array('events', $other->taskNames(), true), 'no events section, no task');
        $this->assertNull((new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice))->events);
    }

    public function testTheRoundPageListsTheEventsThatHaveStruck(): void
    {
        $this->play(self::with([
            'feast' => ['resources' => ['food' => 100]], 'tax' => ['resources' => ['gold' => -10]],
        ], ['year_days' => 7, 'per_year' => 2]));
        $this->newEmpire('ann');
        $section = function (): ?array {
            return array_column($this->game->roundInfo($this->round), null, 'key')['events'] ?? null;
        };
        $this->assertSame(['year_days', 'per_year', 'struck_none'], array_column($section()['rows'], 'key'));
        $this->assertSame(['7 days', '2 each year', 'Nothing yet.'], array_column($section()['rows'], 'value'));
        $this->assertSame('Random events', $section()['title']);
        $this->dice->queue(0.5, 1.0, 1.9, 5.0); // feast on day 2, tax on day 6
        $this->events()->run($this->round);
        $this->assertSame(['year_days', 'per_year', 'struck_none'], array_column($section()['rows'], 'key'), 'nothing has struck on day 1');
        $this->clock->advance(20 * self::HOUR);
        $this->events()->run($this->round);
        $rows = $section()['rows'];
        $this->assertSame(['year_days', 'per_year', 'struck'], array_column($rows, 'key'));
        $this->assertSame(['Feast', 'Day 2'], [$rows[2]['label'], $rows[2]['value']]);
        $this->assertSame(['year' => 1, 'slot' => 1, 'event' => 'feast', 'day' => 2, 'struck_at' => self::T0 + 20 * self::HOUR, 'hit' => 1], $rows[2]['data']);
        $this->clock->advance(4 * 24 * self::HOUR);
        $this->events()->run($this->round);
        $rows = $section()['rows'];
        $this->assertSame(['Tax', 'Feast'], [$rows[2]['label'], $rows[3]['label']], 'newest first');
        $this->assertTrue(is_string(json_encode($rows, JSON_THROW_ON_ERROR)), 'the API sends the same rows');

        $features = [];
        foreach ($this->game->roundInfo($this->round) as $s) {
            foreach ($s['rows'] as $row) {
                $features[$row['key']] = $row['data'];
            }
        }
        $this->assertTrue($features['events']);
        $plain = self::config();
        unset($plain['events']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice);
        $sections = array_column($game->roundInfo($this->round), null, 'key');
        $this->assertFalse(isset($sections['events']), 'no section for a ruleset without events');
        $this->assertFalse(array_column($sections['features']['rows'], 'data', 'key')['events']);
    }

    public function testTheDemoHasAHarvestFestivalEachGameYear(): void
    {
        $demo = EmpireFamily::ruleset('hearthvale');
        $this->assertSame([], (new RulesetSchema())->validate(\RealmForge\Core\Rulesets::load('hearthvale')));
        $this->play($demo);
        $ann = $this->newEmpire('ann');
        $this->assertSame(['harvest_festival'], $this->events()->keys());
        $this->assertSame([7, 1], [$this->events()->yearDays(), $this->events()->perYear()]);
        $before = $this->held($ann)['food'];
        $this->dice->queue(0.0, 0.0);
        $this->events()->run($this->round);
        $this->assertSame($before + 400, $this->held($ann)['food']);
        $boon = (float)$this->db()->fetchValue("SELECT value FROM empire_effects WHERE empire_id = :e AND source = 'event:harvest_festival'", ['e' => $ann->id]);
        $this->assertTrue(abs($boon - 1.1) < 0.0001, 'the growth boon');

        $lang = new Lang('hearthvale');
        $text = $lang->t('news.' . $this->ownNews($ann)[0]['event'], $this->ownNews($ann)[0]['params']);
        $this->assertContains('The harvest festival has come to your realm. You gained 400 Grain', $text);
        $this->assertContains('multiply faster for 24 hours', $text);
        $public = array_values(array_filter($this->game->news->feed($this->round, 50), static fn(array $n): bool => $n['event'] === 'round_event'))[0];
        $this->assertContains('every realm', $lang->t('news.round_event', $public['params']));

        $view = new View(['lang' => $lang]);
        $page = $view->render('round', ['round' => $this->game->rounds->current(), 'sections' => $this->game->roundInfo($this->round)], null);
        $this->assertContains('<h2>Random events</h2>', $page);
        $this->assertContains('<dt>A game year lasts</dt><dd>7 days</dd>', $page);
        $this->assertContains('<dt>The harvest festival</dt><dd>Day 1</dd>', $page);
        $this->assertContains('<dt>Random events</dt><dd>On</dd>', $page);
        $this->assertNotContains(' style=', $page);
    }

    // ------------------------------------------------------------------ another family

    public function testAnotherFamilyCanHaveRoundEvents(): void
    {
        $this->play(); // a round to hang the events on; the events themselves know no empire
        $purse = new MemoryPurse();
        $boons = new MemoryBoons();
        $roster = new MemoryRoster();
        $ranked = new MemoryRanked();
        $strike = new MemoryStrike();
        $roster->states = ['hero:1' => Roster::ACTIVE, 'hero:2' => Roster::ACTIVE, 'hero:3' => Roster::ACTIVE, 'hero:4' => Roster::DEAD];
        $purse->held = ['hero:1' => ['coin' => 50], 'hero:2' => ['coin' => 20], 'hero:3' => ['coin' => 5], 'hero:4' => ['coin' => 90]];
        $ranked->numbers = ['score' => [1 => 10, 2 => 30, 3 => 20]]; // Ranked lists the owners in play
        $section = ['year_days' => 4, 'per_year' => 1, 'list' => [
            'windfall' => ['scope' => ['top' => 2], 'resources' => ['coin' => 10, 'gems' => 1],
                'effects' => ['modifiers' => ['luck' => 1.2], 'hours' => 3]],
            'robbery' => ['scope' => ['bottom' => 1], 'resources' => ['coin' => ['percent' => -50]]],
            'omen' => ['hook' => true],
        ]];
        $events = new EventsService($this->db(), $section, $purse, $boons, $roster, $ranked, $strike, new NewsService($this->db(), $this->clock),
            $this->clock, $this->dice);

        $roster->day = 6; // the second year
        $this->dice->queue(0.5, 0.0); // windfall, on the first day of the year: day 5 (the year is days 5 to 8)
        $this->assertSame(['drawn' => 1, 'struck' => 1], $events->run($this->round));
        $this->assertSame([['year' => 2, 'slot' => 1, 'event' => 'windfall', 'day' => 5, 'hit' => 2]],
            array_map(static fn(array $p): array => array_diff_key($p, ['struck_at' => 1]), $events->past($this->round)));
        // the two best of the heroes in play: hero 2 (30) and hero 3 (20)
        $this->assertSame(['hero:1' => ['coin' => 50], 'hero:2' => ['coin' => 30, 'gems' => 1], 'hero:3' => ['coin' => 15, 'gems' => 1],
            'hero:4' => ['coin' => 90]], $purse->held);
        $this->assertSame(['hero:2' => ['event:windfall' => ['luck' => 1.2]], 'hero:3' => ['event:windfall' => ['luck' => 1.2]]], $boons->held);
        $this->assertSame(2, count($this->db()->fetchAll("SELECT news_id FROM news WHERE event = 'round_event_hit' AND round_id = :r", ['r' => $this->round])));
        $this->assertSame(['drawn' => 0, 'struck' => 0], $events->run($this->round));

        $this->due('robbery', 6, 2, 2);
        $this->due('omen', 6, 2, 3);
        $roster->states['hero:1'] = Roster::DEAD; // hero 1 has the lowest score, and is out of play now
        $this->assertSame(2, $events->strikeDue($this->round, 6));
        $this->assertSame(['hero:1' => ['coin' => 50], 'hero:2' => ['coin' => 30, 'gems' => 1], 'hero:3' => ['coin' => 15, 'gems' => 1],
            'hero:4' => ['coin' => 90]], $purse->held, 'the lowest score belongs to a hero who is out of play, so nobody loses a coin');
        $this->assertSame([['omen', ['hero:2', 'hero:3']]], $strike->calls, 'the hook event goes to the family with every owner in play');
    }

    public function testAnOwnerThatCannotBeChangedDoesNotStopTheOthers(): void
    {
        $this->play();
        $purse = new MemoryPurse();
        $roster = new MemoryRoster();
        $roster->states = ['hero:1' => Roster::ACTIVE, 'hero:2' => Roster::ACTIVE, 'hero:3' => Roster::ACTIVE];
        $section = ['list' => ['gift' => ['resources' => ['coin' => 5]]]];
        $events = new EventsService($this->db(), $section, new BrokenPurse($purse, 'hero:2'), new MemoryBoons(), $roster, new MemoryRanked(),
            new MemoryStrike(), new NewsService($this->db(), $this->clock), $this->clock, $this->dice);
        $this->due('gift');
        $e = $this->assertThrows(\RuntimeException::class, fn() => $events->strikeDue($this->round, 1));
        $this->assertSame('the purse of hero:2 is stuck', $e->getMessage());
        $this->assertSame(['hero:1' => ['coin' => 5], 'hero:3' => ['coin' => 5]], $purse->held);
        $this->assertSame([2, 1], [(int)$this->rows()[0]['hit'], count(array_filter($this->game->news->feed($this->round, 50), static fn(array $n): bool => $n['event'] === 'round_event'))], 'it struck once, for the two it could hit');
        $this->assertSame(0, $events->strikeDue($this->round, 1), 'and is not tried again');
        $this->assertSame(30, $events->yearDays());
    }

    public function testNoFamilyWithoutAStrikeAdapterCanRunEvents(): void
    {
        $this->assertThrows(\LogicException::class, fn() => \RealmForge\Shared\Features::checkAdapters('empire', new EventsFeature(), [
            Purse::class => new MemoryPurse(), \RealmForge\Shared\Contracts\Boons::class => new MemoryBoons(),
            Roster::class => new MemoryRoster(), \RealmForge\Shared\Contracts\Ranked::class => new MemoryRanked()]));
        $this->assertSame(0, count((new EventsFeature())->check(['list' => ['a' => ['hook' => true]]], ['gold'])));
    }
}

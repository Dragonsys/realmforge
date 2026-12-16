<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\HomeController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\NewsService;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Ranked;
use RealmForge\Shared\Titles\TitlesService;

/** A family that is not the empire one: owners' numbers and boons kept in memory. */
final class MemoryRanked implements Ranked
{
    /** @var array<string,array<int,int>> category => owner id => number */
    public array $numbers = [];

    public function categories(): array
    {
        return array_keys($this->numbers);
    }

    public function leader(int $roundId, string $category): ?array
    {
        $all = $this->numbers[$category] ?? [];
        if ($all === []) {
            return null;
        }
        arsort($all);
        $id = (int)array_key_first($all);
        return ['owner' => new Owner('hero', $id, $roundId, "Hero $id"), 'value' => $all[$id]];
    }

    public function standings(int $roundId, string $category, int $count, bool $lowest = false): array
    {
        $all = $this->numbers[$category] ?? [];
        $lowest ? asort($all) : arsort($all);
        return array_map(static fn(int $id): Owner => new Owner('hero', $id, $roundId, "Hero $id"), array_slice(array_keys($all), 0, $count));
    }
}

final class MemoryBoons implements Boons
{
    /** @var array<string,array<string,array<string,float>>> owner key => source => modifiers */
    public array $held = [];

    public function grant(Owner $owner, string $source, array $modifiers, int $until): void
    {
        $this->held[$owner->key()][$source] = $modifiers;
    }

    public function revoke(Owner $owner, string $source): void
    {
        unset($this->held[$owner->key()][$source]);
    }
}

/**
 * Engine 0.3.0 part 7 batch 1 (docs/ENGINE_PLAN.md): daily titles, a shared feature, on the `test` ruleset
 * (tests/rulesets/test.php) with two titles added: `landlord` (most land, at least 1 acre, 2 points a day, income
 * x1.1 while held) and `magnate` (most net worth, at least 10 million: nobody qualifies).
 */
final class TitlesTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000 - 1_800_000_000 % 86400 + 3600;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['daily_titles'] = [
            'landlord' => ['category' => 'land', 'min' => 1, 'points' => 2, 'modifiers' => ['income' => 1.1]],
            'magnate' => ['category' => 'networth', 'min' => 10_000_000],
        ];
        return $c;
    }

    /** @param array<string,mixed> $rounds site settings for rounds (rank_by, hide_points) */
    private function play(array $rounds = []): void
    {
        $config = static::$config;
        $config['rounds'] = $rounds + (array)($config['rounds'] ?? []);
        $this->game = new Game($this->db(), new ConfigRuleset(self::config()), $config, $this->clock);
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

    /** Give an empire more plains. */
    private function addLand(Empire $e, int $acres): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($acres): void {
            $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + $acres] + $x->state->land]);
        });
    }

    /** @return array<string,?string> title => holder's name */
    private function holders(): array
    {
        return array_column($this->game->titles($this->round), 'name', 'title');
    }

    public function testAnotherFamilyCanHoldTitles(): void
    {
        $this->play(); // a round to hang the titles on; the titles themselves know no empire
        $ranked = new MemoryRanked();
        $ranked->numbers = ['fame' => [1 => 5, 2 => 9]];
        $boons = new MemoryBoons();
        $titles = new TitlesService($this->db(), ['hero_of_the_day' => ['category' => 'fame', 'points' => 3,
            'modifiers' => ['luck' => 1.2]]], $ranked, $boons, new NewsService($this->db(), $this->clock), $this->clock);
        $this->assertSame(1, $titles->run($this->round));
        $this->assertSame(0, $titles->run($this->round), 'once a day');
        $this->assertSame(['hero:2' => ['title:hero_of_the_day' => ['luck' => 1.2]]], $boons->held);
        $ranked->numbers['fame'][1] = 20;
        $this->clock->advance(86400);
        $this->assertSame(1, $titles->run($this->round));
        $this->assertSame([], $boons->held['hero:2'], 'the last holder loses the boon');
        $this->assertSame(['luck' => 1.2], $boons->held['hero:1']['title:hero_of_the_day']);
        $this->assertSame(['hero:1' => 3, 'hero:2' => 3], $titles->points($this->round));
    }

    public function testTheLeaderTakesTheTitleAndItsModifiers(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->addLand($bob, 10);
        $this->assertSame(['landlord' => null, 'magnate' => null], $this->holders(), 'nobody before the first run');
        $this->assertSame(1, $this->game->titles?->run($this->round), 'the landlord moves; nobody is a magnate');
        $this->assertSame(['landlord' => 'Bobria', 'magnate' => null], $this->holders());
        $this->assertSame(1.1, $this->reload($bob)->state->effects['income'] ?? null, 'the holder has the title\'s modifier');
        $this->assertSame(null, $this->reload($ann)->state->effects['income'] ?? null);
        $this->assertSame(0, $this->game->titles?->run($this->round), 'the run is done for today');

        $this->addLand($ann, 30);
        $this->clock->advance(86400);
        $this->game->titles?->run($this->round);
        $this->assertSame('Annria', $this->holders()['landlord']);
        $this->assertSame(1.1, $this->reload($ann)->state->effects['income'] ?? null);
        $this->assertSame(null, $this->reload($bob)->state->effects['income'] ?? null, 'the modifier moves with the title');
        $this->clock->advance(86400);
        $this->game->titles?->run($this->round);
        $landlord = $this->game->titles($this->round)[0];
        $this->assertSame(['Annria', 2, 4], [$landlord['name'], $landlord['days'], $landlord['points']]);
        $this->assertSame(['empire:' . $ann->id => 4, 'empire:' . $bob->id => 2], $this->game->titles?->points($this->round));

        $events = array_column($this->game->news->forSubject($this->round, $ann->id, 50), 'event');
        $this->assertTrue(in_array('title_won', $events, true), 'the new holder is in the news');
    }

    public function testTheRankingsTheApiAndTheFrontPageShowTitles(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->newEmpire('bob');
        $this->addLand($ann, 5);
        $this->game->titles?->run($this->round);
        $rows = $this->game->rankings($this->round, 10);
        $this->assertSame([['landlord'], 2], [$rows[0]['titles'], $rows[0]['title_points']]);
        $this->assertSame([[], 0], [$rows[1]['titles'], $rows[1]['title_points']]);
        $state = (new EmpireApi($this->game))->state($ann->userId);
        $this->assertSame(2, $state['titles']['points']);
        $this->assertSame('landlord', $state['titles']['holders'][0]['title']);

        $view = new View(['config' => static::$config, 'csrf' => new Csrf(new Session()), 'ruleset' => self::config(),
            'gameName' => 'Test', 'admin' => false, 'lang' => new Lang('test'), 'player' => null, 'gameOpen' => true,
            'announcements' => [], 'moduleLinks' => [], 'adminLinks' => []]);
        $home = (new HomeController($view, $this->game))->index();
        $this->assertContains('Titles of the day', $home);
        $this->assertContains('Annria', $home);
        $this->assertContains('Title points', (new HomeController($view, $this->game))->rankings());

        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM title_tally'));
    }

    /** Give an empire title points as if it had held a title ($days days at 1 point). */
    private function tally(Empire $e, string $title, int $days): void
    {
        $this->db()->execute(
            'INSERT INTO title_tally (round_id, title_key, owner_key, owner_name, days, points) VALUES (:r, :t, :o, :n, :d, :p)',
            ['r' => $this->round, 't' => $title, 'o' => 'empire:' . $e->id, 'n' => $e->name, 'd' => $days, 'p' => $days]
        );
    }

    public function testTheHallOfFameRecordsDaysHeld(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->tally($ann, 'landlord', 3);
        $this->tally($bob, 'landlord', 5);
        $this->tally($ann, 'magnate', 1);
        $this->game->rounds->end($this->round);
        $fame = $this->game->rounds->hallOfFame($this->round);
        $this->assertSame([['Bobria', 'bob', 5], ['Annria', 'ann', 3]], array_map(static fn(array $f): array =>
            [$f['name'], $f['player'], $f['value']], $fame['title.landlord']));
        $this->assertSame(1, $fame['title.magnate'][0]['value']);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM title_tally'), 'the tallies go with the round');
        $points = array_combine(array_column($this->game->rounds->results($this->round), 'name'),
            array_map(static fn(array $r): mixed => $r['details']['title_points'] ?? null, $this->game->rounds->results($this->round)));
        $this->assertSame(['Annria' => 4, 'Bobria' => 5], $points, 'the final standings keep each empire\'s title points');
    }

    public function testARoundCanBeRankedByTitlePoints(): void
    {
        $this->play(['rank_by' => 'points']);
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->addLand($ann, 50); // ann leads on score
        $this->tally($bob, 'landlord', 4);
        $this->assertSame(['Bobria', 'Annria'], array_column($this->game->rankings($this->round, 10, ''), 'name'),
            'ranked by points by default');
        $this->assertSame(['Annria', 'Bobria'], array_column($this->game->rankings($this->round, 10, 'score'), 'name'));
        $this->game->rounds->end($this->round);
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Bobria', 'Annria'], array_column($results, 'name'), 'the round ends ranked by points');
        $top = $this->game->rounds->hallOfFame($this->round)['empire'];
        $this->assertSame([4, 'points'], [$top[0]['value'], $top[0]['details']['ranked_by'] ?? null]);
    }

    public function testTitlePointsCanStayHiddenUntilTheEnd(): void
    {
        $this->play(['rank_by' => 'points', 'hide_points' => true]);
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->addLand($ann, 50);
        $this->game->titles?->run($this->round);
        $this->tally($bob, 'magnate', 4);
        $rows = $this->game->rankings($this->round, 10, '');
        $this->assertSame(['Annria', 'Bobria'], array_column($rows, 'name'), 'by score while the points are hidden');
        $this->assertSame([['landlord'], false], [$rows[0]['titles'], array_key_exists('title_points', $rows[0])],
            'who holds a title still shows; the points do not');
        $this->assertSame(['Annria', null, null], [$this->game->titles($this->round)[0]['name'],
            $this->game->titles($this->round)[0]['days'], $this->game->titles($this->round)[0]['points']]);
        $this->assertSame(null, (new EmpireApi($this->game))->state($bob->userId)['titles']['points']);
        $this->game->rounds->end($this->round);
        $this->assertSame(['Bobria', 'Annria'], array_column($this->game->rounds->results($this->round), 'name'),
            'the end shows the ranking by points');
    }

    public function testTheSchemaChecksTitles(): void
    {
        $c = self::config();
        $c['daily_titles']['landlord']['category'] = 'luck';
        $c['daily_titles']['magnate']['modifiers'] = ['nonsense' => 1.2];
        $c['daily_titles']['magnate']['points'] = -1;
        $c['daily_titles']['magnate']['colour'] = 'red';
        $errors = implode("\n", (new RulesetSchema())->validate($c));
        $this->assertContains('daily_titles.landlord.category', $errors);
        $this->assertContains('daily_titles.magnate.modifiers', $errors);
        $this->assertContains('daily_titles.magnate.points', $errors);
        $this->assertContains('daily_titles.magnate.colour', $errors);
        $this->assertNotContains('daily_titles', implode("\n", (new RulesetSchema())->validate(self::config())));
    }
}

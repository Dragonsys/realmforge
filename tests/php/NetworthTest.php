<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.3.0 part 1 (docs/ENGINE_PLAN.md): net worth and ranking columns, on the `test` ruleset
 * (tests/rulesets/test.php).
 *
 * Added here: net worth of 20 an acre (25 for plains), 1 a person, 0.1 a gold, 5 a soldier, 10 a house and 2 a
 * miner; ranking columns for the whole army (`army`), gold (`gold`), plains (`fields`), net worth (`worth`) and a
 * meter (`mood`); and an appraisal op that reveals a rival's net worth.
 *
 * A new human empire has 50 plains and 10 hills, 100 people, 1000 gold and 10 soldiers, so it is worth
 * 60 x 20 + 50 x 5 + 100 + 1000 x 0.1 + 10 x 5 = 1700.
 */
final class NetworthTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const START_WORTH = 1700;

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
        $c['meters'] = ['mood' => ['start' => 50, 'min' => 0, 'max' => 100]];
        $c['networth'] = [
            'land' => 20,
            'land_types' => ['plains' => 5],
            'population' => 1,
            'resources' => ['gold' => 0.1],
            'units' => ['soldier' => 5],
            'buildings' => ['house' => 10],
            'workers' => ['miner' => 2],
        ];
        $c['ranking_columns'] = ['army' => 'units', 'gold' => 'resources.gold', 'fields' => 'land.plains', 'worth' => 'networth',
            'mood' => 'meters.mood'];
        $c['ops']['appraise'] = ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'enemy', 'turns' => 0,
            'effect' => 'reveal', 'reveals' => 'networth'];
        return $c;
    }

    private function play(?ConfigRuleset $r = null): void
    {
        $this->game = new Game($this->db(), $r ?? new ConfigRuleset(self::config()), static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function human(): EmpireState
    {
        return new EmpireState(resources: ['gold' => 1000, 'food' => 500], population: 100,
            land: ['plains' => 50, 'hills' => 10], units: ['soldier' => 10], race: 'human');
    }

    // ------------------------------------------------------------------ the formulas

    public function testNetWorthAddsUpTheWeights(): void
    {
        $r = new ConfigRuleset(self::config());
        $this->assertSame(self::START_WORTH, $r->networth($this->human()));
        $more = $this->human()->with(['buildings' => ['house' => 3], 'workers' => ['miner' => 4]]);
        $this->assertSame(self::START_WORTH + 30 + 8, $r->networth($more), 'houses 10 each, miners 2 each');
        $this->assertSame(self::START_WORTH + 25, $r->networth($this->human()->with(['land' => ['plains' => 51, 'hills' => 10]])),
            'a plains acre is worth 20 + 5');
        $this->assertSame(0, $r->networth(new EmpireState()));

        $c = self::config();
        unset($c['networth']);
        $this->assertSame(0, (new ConfigRuleset($c))->networth($this->human()), 'no networth section, no net worth');
    }

    public function testRankingColumnsReadTheirSources(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = $this->human()->with(['units' => ['soldier' => 10, 'spy' => 4], 'meters' => ['mood' => 62.5]]);
        $this->assertSame(['army' => 14, 'gold' => 1000, 'fields' => 50, 'worth' => self::START_WORTH, 'mood' => 62.5],
            $r->rankingColumns($s));

        $c = self::config();
        $c['ranking_columns'] = ['acres' => 'land', 'people' => 'population', 'miners' => 'workers.miner', 'houses' => 'buildings'];
        $this->assertSame(['acres' => 60, 'people' => 100, 'miners' => 0, 'houses' => 0], (new ConfigRuleset($c))->rankingColumns($s));
        unset($c['ranking_columns']);
        $this->assertSame([], (new ConfigRuleset($c))->rankingColumns($s));
    }

    public function testTheSchemaChecksNetWorthAndColumns(): void
    {
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem('networth', function (array &$c): void { $c['networth'] = 5; });
        $problem('networth.land', function (array &$c): void { $c['networth']['land'] = -1; });
        $problem('networth.land_types.swamp', function (array &$c): void { $c['networth']['land_types'] = ['swamp' => 1]; });
        $problem('networth.resources.souls', function (array &$c): void { $c['networth']['resources'] = ['souls' => 1]; });
        $problem('networth.workers.farmer', function (array &$c): void { $c['networth']['workers'] = ['farmer' => 1]; });
        $problem('networth.units.soldier', function (array &$c): void { $c['networth']['units'] = ['soldier' => -2]; });
        $problem('networth.towers', function (array &$c): void { $c['networth']['towers'] = 1; });
        $problem('ranking_columns', function (array &$c): void { $c['ranking_columns'] = 'units'; });
        $problem('ranking_columns.score', function (array &$c): void { $c['ranking_columns']['score'] = 'land'; });
        $problem('ranking_columns.Bad', function (array &$c): void { $c['ranking_columns']['Bad'] = 'land'; });
        $problem('ranking_columns.army', function (array &$c): void { $c['ranking_columns']['army'] = 'units.dragon'; });
        $problem('ranking_columns.gold', function (array &$c): void { $c['ranking_columns']['gold'] = 'treasure'; });
        $problem('ranking_columns.mood', function (array &$c): void { $c['ranking_columns']['mood'] = 'meters'; });
        $problem('ops.appraise.reveals', function (array &$c): void { $c['ops']['appraise']['reveals'] = 'worth'; });
    }

    // ------------------------------------------------------------------ stored and ranked

    public function testNetWorthAndColumnsAreSavedWithTheEmpire(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $this->assertSame(self::START_WORTH, $a->networth);
        $this->assertSame(['army' => 10, 'gold' => 1000, 'fields' => 50, 'worth' => self::START_WORTH, 'mood' => 50.0],
            $a->columns, 'worked out when it is founded');

        $after = $this->game->empires->build($a->id, 'house', 1);
        $this->assertSame(self::START_WORTH + 10 - 10, $after->networth, 'a house is worth 10 and cost 100 gold (10)');
        $this->assertSame(900, $after->columns['gold']);
        $loaded = $this->game->store->load($a->id);
        $this->assertSame($after->networth, $loaded?->networth);
        $this->assertSame($after->columns, $loaded?->columns);

        $state = (new EmpireApi($this->game))->state($a->userId)['empire'];
        $this->assertSame($after->networth, $state['networth']);
        $this->assertSame(900, $state['ranking_columns']['gold']);
    }

    public function testTheRankingsSortByAnyColumn(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('cat');
        // Bob builds a house (more score, same worth); Cat hires soldiers (more worth and army); Ann gets more plains
        $this->game->empires->build($b->id, 'house', 1);
        $this->game->empires->change($c->id, function (Empire $e): void {
            $e->state = $e->state->with(['units' => ['soldier' => 30], 'resources' => ['gold' => 1000, 'food' => 500]]);
        });
        $this->game->empires->change($a->id, function (Empire $e): void {
            $e->state = $e->state->with(['land' => ['plains' => 52, 'hills' => 10]]);
        });

        $names = fn(string $sort): array => array_column($this->game->rankings($this->round, 10, $sort), 'name');
        $this->assertSame(['Catria', 'Annria', 'Bobria'], $names('score'));
        $this->assertSame(['Catria', 'Annria', 'Bobria'], $names('networth'));
        $this->assertSame(['Catria', 'Annria', 'Bobria'], $names('army'));
        $this->assertSame(['Annria', 'Catria', 'Bobria'], $names('fields'), 'then by score');
        $this->assertSame(['Annria', 'Catria', 'Bobria'], $names('land'));
        $this->assertSame(['Catria', 'Annria', 'Bobria'], $names('gold'), 'Bob spent 100 on the house; the others tie on score');
        $this->assertSame($names('score'), $names('nonsense'), 'an unknown column sorts by score');

        $rows = $this->game->rankings($this->round, 2, 'fields');
        $this->assertSame([1, 2], array_column($rows, 'rank'));
        $this->assertSame(52, $rows[0]['columns']['fields']);
        $this->assertSame(self::START_WORTH + 2 * 25, $rows[0]['networth']);
    }

    public function testTheWorldAddsUpNetWorth(): void
    {
        $this->play();
        $this->newEmpire('ann');
        $this->newEmpire('bob');
        $world = $this->game->world->of($this->round);
        $this->assertSame(2 * self::START_WORTH, $world->totalNetworth);
        $this->assertSame((float)self::START_WORTH, $world->averageNetworth());
    }

    public function testAnAppraisalRevealsNetWorth(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $this->db()->execute("INSERT INTO empire_units (empire_id, item_key, amount) VALUES (:e, 'spy', 5)", ['e' => $a->id]);
        $out = $this->game->ops->cast($a->id, 'appraise', $d->id);
        $this->assertTrue($out['success']);
        $this->assertSame(['name' => 'Bobria', 'score' => $d->score, 'networth' => self::START_WORTH], $out['worth']);
        $this->assertSame(self::START_WORTH, $this->game->ops->cast($a->id, 'scout', $d->id)['report']['networth'],
            'a scouting report shows it too');
    }
}

<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.2.0 part 4 (docs/ENGINE_PLAN.md): ops, on the `test` ruleset (tests/rulesets/test.php) with even dice
 * (FixedRandom: 1.0, the middle of combat.luck 0.8-1.2, so an op works when its chance is at least a half).
 *
 * Added here: a support meter; two books (light for anyone, shadow for elves only), one of which an empire may learn,
 * and a library that allows one more; and ops that take or kill people and workers, give the caster food, end
 * enemies' effects, move a meter or unrest (after an hour), reveal treaties (also under protection), need a tier, or
 * are carried out by miners at a cost in people.
 */
final class OpsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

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
        $c['meters'] = ['support' => ['start' => 50, 'min' => 0, 'max' => 100]];
        $c['op_groups'] = ['max' => 1, 'groups' => ['light' => [], 'shadow' => ['races' => ['elf']]]];
        $c['buildings']['library'] = ['cost' => ['gold' => 100], 'modifiers' => ['+books' => 1]];
        $spy = ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'enemy', 'turns' => 0];
        $mage = ['family' => 'magic', 'agent' => 'mage', 'difficulty' => 1, 'turns' => 0];
        $c['ops'] += [
            'kidnap' => $spy + ['effect' => 'steal', 'resource' => 'population', 'share' => 0.1],
            'poach' => $spy + ['effect' => 'steal', 'resource' => 'workers', 'keys' => ['miner'], 'share' => 0.5],
            'plague' => $spy + ['effect' => 'destroy', 'destroys' => 'population', 'share' => 0.2],
            'walkout' => $spy + ['effect' => 'destroy', 'destroys' => 'workers', 'share' => 0.5],
            'rumour' => $spy + ['effect' => 'meter', 'meters' => ['support' => -10], 'daily_per_target' => 1],
            'riot' => $spy + ['effect' => 'unrest', 'steps' => 2, 'delay_minutes' => 60],
            'ledger' => $spy + ['effect' => 'reveal', 'reveals' => 'treaties', 'in_protection' => true],
            'harvest' => $mage + ['target' => 'self', 'effect' => 'grant', 'gives' => ['food' => 100], 'group' => 'light'],
            'cleanse' => $mage + ['target' => 'self', 'effect' => 'dispel', 'group' => 'light'],
            'curse' => $mage + ['target' => 'enemy', 'effect' => 'modifier', 'modifiers' => ['growth' => 0.5], 'minutes' => 60,
                'group' => 'shadow'],
            'smite' => $mage + ['target' => 'enemy', 'effect' => 'destroy', 'destroys' => 'units', 'keys' => ['soldier'],
                'share' => 0.1, 'tier' => 2],
            'offering' => ['family' => 'magic', 'agent' => 'miner', 'difficulty' => 1, 'target' => 'self',
                'cost' => ['population' => 10], 'turns' => 0, 'effect' => 'grant', 'gives' => ['gold' => 50]],
            'muster' => ['family' => 'covert', 'agent' => 'miner', 'difficulty' => 1, 'target' => 'enemy', 'effect' => 'reveal'],
        ];
        return $c;
    }

    private function play(?ConfigRuleset $r = null): void
    {
        $this->game = new Game($this->db(), $r ?? new ConfigRuleset(self::config()), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player, bool $protected = false, string $race = 'human'): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => $race]);
        if (!$protected) {
            $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        }
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function give(Empire $e, string $table, array $items): void
    {
        foreach ($items as $k => $n) {
            $this->db()->execute("INSERT INTO $table (empire_id, item_key, amount) VALUES (:e, :k, :n)
                ON DUPLICATE KEY UPDATE amount = :n2", ['e' => $e->id, 'k' => $k, 'n' => $n, 'n2' => $n]);
        }
    }

    /** @return list<string> */
    private function events(Empire $e): array
    {
        return array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    // ------------------------------------------------------------------ the chance

    public function testTheChanceAndItsBands(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState();
        $this->assertSame(0.5, round($r->opChance('scout', 1.0, $s, $s)['chance'], 6), 'needs a roll of 1.0 or more');
        $this->assertSame(0.5, round($r->opChance('pilfer', 2.0, $s, $s)['chance'], 6));
        $this->assertSame(1.0, $r->opChance('scout', INF, $s, $s)['chance']);
        $this->assertSame(0.0, $r->opChance('scout', 0.5, $s, $s)['chance'], 'needs 2.0, past the luck');
        $this->assertSame(0.5, $r->opChance('pilfer', 1.0, $s, $s)['exposure']);
        $this->assertSame(0.25, $r->opChance('pilfer', 1.0, new EmpireState(effects: ['exposure' => 0.5]), $s)['exposure']);

        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $this->give($a, 'empire_units', ['spy' => 5]);
        $this->assertSame(7, $this->game->ops->chance($a->id, 'scout', $d->id)['band'], 'no spies against it');
        $this->give($d, 'empire_units', ['spy' => 5]);
        $this->assertSame(4, $this->game->ops->chance($a->id, 'scout', $d->id)['band'], 'even');
        $this->give($d, 'empire_units', ['spy' => 50]);
        $this->assertSame(0, $this->game->ops->chance($a->id, 'scout', $d->id)['band']);
        $this->assertFalse($this->game->ops->cast($a->id, 'scout', $d->id)['success']);
        $this->refusal('self_target', fn() => $this->game->ops->chance($a->id, 'scout', $a->id));
    }

    public function testARulesetSetsTheChanceAndTheOutcome(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            public bool $broken = false;

            public function opChance(string $op, float $ratio, EmpireState $caster, EmpireState $target): array
            {
                return ['chance' => $op === 'scout' ? 1.0 : 0.0, 'exposure' => 1.0];
            }

            public function opOutcome(string $op, bool $success, float $ratio, EmpireState $caster, EmpireState $target): array
            {
                if ($this->broken) {
                    return ['target' => $target];
                }
                return ['caster' => $caster->with(['resources' => ['gold' => $caster->resource('gold') + 7] + $caster->resources]),
                    'target' => $target, 'effects' => [['side' => 'target', 'modifier' => 'growth', 'value' => 0.9, 'minutes' => 30]],
                    'notices' => [['side' => 'target', 'event' => 'op_whisper', 'params' => []]], 'result' => ['whispered' => $success]];
            }
        };
        $this->play($r);
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $this->give($a, 'empire_units', ['spy' => 1]);
        $this->give($d, 'empire_units', ['spy' => 500]);
        $gold = $a->state->resource('gold');
        $out = $this->game->ops->cast($a->id, 'scout', $d->id);
        $this->assertTrue($out['success'], 'the ruleset said sure');
        $this->assertTrue($out['whispered']);
        $this->assertSame($gold + 7, $this->reload($a)->state->resource('gold'));
        $this->assertSame(['growth' => 0.9], $this->reload($d)->state->effects);
        $this->assertTrue(in_array('op_whisper', $this->events($d), true));
        $out = $this->game->ops->cast($a->id, 'pilfer', $d->id);
        $this->assertFalse($out['success']);
        $this->assertTrue($out['exposed']);

        $r->broken = true;
        $before = $this->reload($a);
        $this->assertThrows(\LogicException::class, fn() => $this->game->ops->cast($a->id, 'scout', $d->id));
        $this->assertSame($before->turns, $this->reload($a)->turns, 'nothing kept');
        $this->assertSame($before->state->resource('gold'), $this->reload($a)->state->resource('gold'));
    }

    // ------------------------------------------------------------------ effects

    public function testPeopleAndWorkersCanBeTakenOrKilled(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $this->give($a, 'empire_units', ['spy' => 5]);
        $this->give($d, 'empire_workers', ['miner' => 10]);
        $people = [$a->state->population, $d->state->population];
        $this->assertSame(['population' => 10], $this->game->ops->cast($a->id, 'kidnap', $d->id)['stolen']);
        $this->assertSame(['miner' => 5], $this->game->ops->cast($a->id, 'poach', $d->id)['stolen']);
        $this->assertSame($people[0] + 15, $this->reload($a)->state->population, 'the miners join her people');
        $this->assertSame(['population' => 18], $this->game->ops->cast($a->id, 'plague', $d->id)['destroyed'], '20% of 90');
        $this->assertSame(['miner' => 2], $this->game->ops->cast($a->id, 'walkout', $d->id)['destroyed']);
        $after = $this->reload($d)->state;
        $this->assertSame($people[1] - 28, $after->population);
        $this->assertSame(3, $after->workers['miner']);
    }

    public function testGrantsDispelsMetersAndUnrest(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $e = $this->newEmpire('cara', false, 'elf');
        $this->give($a, 'empire_units', ['mage' => 1, 'spy' => 5]);
        $this->give($e, 'empire_units', ['mage' => 5]);
        $this->game->ops->learn($a->id, 'light');
        $this->game->ops->learn($e->id, 'shadow');

        $food = $a->state->resource('food');
        $this->assertSame(['food' => 100], $this->game->ops->cast($a->id, 'harvest')['granted']);
        $this->assertSame($food + 100, $this->reload($a)->state->resource('food'));

        $this->game->ops->cast($a->id, 'bless');
        $this->game->ops->cast($e->id, 'curse', $a->id);
        $this->assertSame(0.75, round($this->game->ruleset->modifier($this->reload($a)->state, 'growth'), 4));
        $this->assertSame(1, $this->game->ops->cast($a->id, 'cleanse')['dispelled'], 'the curse, not her own blessing');
        $this->assertSame(['growth' => 1.5], $this->reload($a)->state->effects);

        $this->assertSame(['support' => -10], $this->game->ops->cast($a->id, 'rumour', $d->id)['meters']);
        $this->assertSame(40.0, $this->reload($d)->state->meter('support'));
        $this->refusal('op_target_limit', fn() => $this->game->ops->cast($a->id, 'rumour', $d->id));
        $this->assertTrue($this->game->ops->cast($a->id, 'rumour', $e->id)['success'], 'once a day on each');

        $out = $this->game->ops->cast($a->id, 'riot', $d->id);
        $this->assertTrue($out['queued']);
        $this->assertSame(self::T0 + 3600, $out['due_at']);
        $this->assertSame('calm', $this->reload($d)->state->unrest, 'not yet');
        $this->clock->set(self::T0 + 3600);
        $this->assertSame(1, $this->game->ops->resolve());
        $this->assertSame('angry', $this->reload($d)->state->unrest, 'two levels worse');
    }

    public function testCostsInPeopleAgentsFromJobsAndTheModifiers(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $this->refusal('no_agent', fn() => $this->game->ops->cast($a->id, 'offering'));
        $this->give($a, 'empire_workers', ['miner' => 10]);
        $this->game->ops->cast($a->id, 'offering');
        $after = $this->reload($a)->state;
        $this->assertSame($a->state->population - 10, $after->population);
        $this->assertSame($a->state->resource('gold') + 50, $after->resource('gold'));

        $this->give($d, 'empire_units', ['spy' => 5]);
        $this->give($d, 'empire_workers', ['miner' => 5]);
        $mine = $this->reload($a)->state;
        $theirs = $this->reload($d)->state;
        $this->assertSame(1.0, $this->game->ops->ratio($mine, $theirs, 'muster'), '10 miners against 5 spies and 5 miners');
        $this->assertSame(0.5, $this->game->ops->ratio($mine, $theirs->with(['effects' => ['covert_defence' => 2.0]]), 'muster'));
        $this->assertSame(2.0, $this->game->ops->ratio($mine->with(['units' => ['mage' => 10], 'effects' => ['magic.shadow' => 2.0]]),
            $theirs->with(['units' => ['mage' => 10]]), 'curse'));
    }

    // ------------------------------------------------------------------ who may cast what

    public function testBooksAndTiers(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $e = $this->newEmpire('cara', false, 'elf');
        $this->give($a, 'empire_units', ['mage' => 5]);
        $this->give($e, 'empire_units', ['mage' => 5]);
        $this->refusal('not_learned', fn() => $this->game->ops->cast($a->id, 'harvest'));
        $this->refusal('not_for_race', fn() => $this->game->ops->learn($a->id, 'shadow'));
        $this->refusal('unknown', fn() => $this->game->ops->learn($a->id, 'thunder'));
        $this->game->ops->learn($a->id, 'light');
        $this->assertSame(['light'], $this->reload($a)->state->opGroups);
        $this->refusal('already_learned', fn() => $this->game->ops->learn($a->id, 'light'));

        $this->game->ops->learn($e->id, 'shadow');
        $this->refusal('books_full', fn() => $this->game->ops->learn($e->id, 'light'));
        $this->give($e, 'empire_buildings', ['library' => 1]);
        $this->assertSame(2, $this->game->ops->maxGroups($this->reload($e)));
        $this->game->ops->learn($e->id, 'light');
        $this->assertSame(['light', 'shadow'], $this->reload($e)->state->opGroups);

        $this->refusal('tier_locked', fn() => $this->game->ops->cast($a->id, 'smite', $d->id));
        $this->db()->execute('UPDATE empires SET op_tier = 2 WHERE empire_id = :id', ['id' => $a->id]);
        $this->assertSame(2, $this->reload($a)->state->opTier);
        $this->assertSame(['soldier' => 1], $this->game->ops->cast($a->id, 'smite', $d->id)['destroyed']);

        $r = new class (self::config()) extends ConfigRuleset {
            public function mayCast(EmpireState $state, string $op): bool
            {
                return $op !== 'bless';
            }
        };
        $this->setUp();
        $this->play($r);
        $a = $this->newEmpire('ann');
        $this->give($a, 'empire_units', ['mage' => 5]);
        $this->assertSame('cannot_cast', $this->game->ops->whyNot($this->reload($a)->state, 'bless')?->key);
        $this->refusal('cannot_cast', fn() => $this->game->ops->cast($a->id, 'bless'));
    }

    public function testSomeOpsWorkUnderProtectionAndRevealTreaties(): void
    {
        $this->play();
        $a = $this->newEmpire('ann', true);
        $d = $this->newEmpire('bob');
        $c = $this->newEmpire('cara');
        $this->give($a, 'empire_units', ['spy' => 5]);
        $this->game->diplomacy->accept($c->id, $this->game->diplomacy->propose($d->id, $c->id, 'pact'));
        $this->refusal('you_protected', fn() => $this->game->ops->cast($a->id, 'scout', $d->id));
        $this->assertSame('ledger', $this->game->ops->inProtection());
        $out = $this->game->ops->cast($a->id, 'ledger', $d->id);
        $this->assertSame([['type' => 'pact', 'with' => 'Cararia']], $out['treaties']);
    }

    public function testTheSchemaChecksTheOpSettings(): void
    {
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem('ops.offering.agent', function (array &$c): void { $c['ops']['offering']['agent'] = 'farmer'; });
        $problem('ops.offering.cost.souls', function (array &$c): void { $c['ops']['offering']['cost'] = ['souls' => 1]; });
        $problem('ops.riot.delay_minutes', function (array &$c): void { $c['ops']['riot']['delay_minutes'] = 0; });
        $problem('ops.rumour.daily_per_target', function (array &$c): void { $c['ops']['rumour']['daily_per_target'] = 0; });
        $problem('ops.ledger.in_protection', function (array &$c): void { $c['ops']['ledger']['in_protection'] = 1; });
        $problem('ops.smite.tier', function (array &$c): void { $c['ops']['smite']['tier'] = 0; });
        $problem('ops.harvest.group', function (array &$c): void { $c['ops']['harvest']['group'] = 'thunder'; });
        $problem('ops.ledger.reveals', function (array &$c): void { $c['ops']['ledger']['reveals'] = 'secrets'; });
        $problem('ops.kidnap.resource', function (array &$c): void { $c['ops']['kidnap']['resource'] = 'souls'; });
        $problem('ops.poach.keys', function (array &$c): void { $c['ops']['poach']['keys'] = ['farmer']; });
        $problem('ops.plague.destroys', function (array &$c): void { $c['ops']['plague']['destroys'] = 'souls'; });
        $problem('ops.harvest.gives', function (array &$c): void { $c['ops']['harvest']['gives'] = []; });
        $problem('ops.rumour.meters.mood', function (array &$c): void { $c['ops']['rumour']['meters'] = ['mood' => 1]; });
        $problem('ops.riot.steps', function (array &$c): void { $c['ops']['riot']['steps'] = 0; });
        $problem('ops.riot.effect', function (array &$c): void { unset($c['unrest']); });
        $problem('op_groups.max', function (array &$c): void { $c['op_groups']['max'] = -1; });
        $problem('op_groups.groups', function (array &$c): void { $c['op_groups']['groups'] = []; });
        $problem('op_groups.groups.shadow.races', function (array &$c): void { $c['op_groups']['groups']['shadow']['races'] = ['orc']; });
        $problem('buildings.library.modifiers.magic.thunder', function (array &$c): void {
            $c['buildings']['library']['modifiers'] = ['magic.thunder' => 1.1];
        });
    }
}

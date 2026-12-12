<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.2.0 part 5 (docs/ENGINE_PLAN.md): empire settings and changing land, on the `test` ruleset
 * (tests/rulesets/test.php).
 *
 * Added here: forges, land that makes 10 soldiers, 10 archers or 100 gold an acre, split by the forge shares (20% to
 * soldiers at first, the rest to gold); a draft rate of 0-30 (10 at first); a craft chosen once, smiths (+50% soldiers
 * made) or traders (+20% income); waste land that can't be settled; a clean-up that turns a fifth of the waste into
 * plains, and a clearing that turns 2 acres of hills a use into the type picked; and a conquest whose land arrives
 * unsettled.
 */
final class SettingsLandTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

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
        $c['land']['types'] += [
            'forge' => ['start' => 0, 'produces' => ['soldier' => 10, 'archer' => 10, 'gold' => 100], 'mix' => 'forge'],
            'waste' => ['start' => 0, 'upkeep' => ['gold' => 1], 'settle' => false],
        ];
        $c['empire_settings'] = [
            'forge' => ['kind' => 'shares', 'targets' => ['soldier', 'archer'], 'rest' => 'gold', 'start' => ['soldier' => 20]],
            'draft' => ['kind' => 'rate', 'min' => 0, 'max' => 30, 'start' => 10],
            'craft' => ['kind' => 'choice', 'options' => [
                'smith' => ['modifiers' => ['production.soldier' => 1.5]],
                'trader' => ['modifiers' => ['income' => 1.2, '+ops' => 1]],
            ]],
        ];
        $c['ruleset_actions'] = [
            'clean' => ['turns' => 0, 'cost' => ['gold' => 10], 'convert' => ['from' => 'waste', 'to' => 'plains', 'share' => 0.2]],
            'clear' => ['params' => ['item', 'amount'], 'items' => ['plains', 'forge'], 'turns' => 0,
                'convert' => ['from' => 'hills', 'to' => 'item', 'acres' => 2]],
        ];
        $c['attack_types']['conquest'] = ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'land', 'share' => 0.1,
            'captured' => 'unsettled'];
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
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return array<string,int|float> what one tick produced, target => amount */
    private static function produced(ConfigRuleset $r, EmpireState $s): array
    {
        $out = [];
        foreach ($r->tick($s, new TickContext())->events() as $ev) {
            if ($ev['event'] === 'produced') {
                $out[(string)$ev['params']['target']] = $ev['params']['amount'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ settings

    public function testASharesSettingSplitsWhatLandMakes(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState(resources: ['gold' => 0, 'food' => 0, 'ore' => 0], land: ['forge' => 2], race: 'human',
            unrest: 'calm');
        $this->assertSame(['soldier' => 20], $r->setting($s, 'forge'));
        $this->assertSame(10, $r->setting($s, 'draft'));
        $this->assertNull($r->setting($s, 'craft'));
        $this->assertSame(['soldier' => 4, 'gold' => 160], self::produced($r, $s), '20% and the 80% left');
        $s = $s->with(['settings' => ['forge' => ['soldier' => 50, 'archer' => 50]]]);
        $this->assertSame(['soldier' => 10, 'archer' => 10], self::produced($r, $s), 'nothing left for gold');
        $s = $s->with(['settings' => ['forge' => ['soldier' => 50, 'archer' => 50], 'craft' => 'smith']]);
        $this->assertSame(1.5, $r->modifier($s, 'production.soldier'));
        $this->assertSame(['soldier' => 15, 'archer' => 10], self::produced($r, $s));
        $this->assertSame(0.0, $r->bonus($s, '+ops'), 'smiths have no extra ops');
        $this->assertSame(1.0, $r->bonus($s->with(['settings' => ['craft' => 'trader']]), '+ops'));
    }

    public function testThePlayerChangesSettings(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $this->game->empires->setSetting($a->id, 'forge', ['soldier' => '30', 'archer' => 25]);
        $this->assertSame(['soldier' => 30, 'archer' => 25], $this->reload($a)->state->settings['forge']);
        $this->refusal('bad_shares', fn() => $this->game->empires->setSetting($a->id, 'forge', ['soldier' => 60, 'archer' => 50]));
        $this->refusal('bad_shares', fn() => $this->game->empires->setSetting($a->id, 'forge', ['gold' => 10]));
        $this->refusal('bad_shares', fn() => $this->game->empires->setSetting($a->id, 'forge', ['soldier' => 2.5]));
        $this->game->empires->setSetting($a->id, 'forge', null);
        $this->assertSame([], $this->reload($a)->state->settings['forge'], 'all to gold');

        $this->game->empires->setSetting($a->id, 'draft', '25');
        $this->assertSame(25, $this->reload($a)->state->settings['draft']);
        $this->refusal('bad_rate', fn() => $this->game->empires->setSetting($a->id, 'draft', 31));

        $this->refusal('bad_choice', fn() => $this->game->empires->setSetting($a->id, 'craft', 'farmer'));
        $this->game->empires->setSetting($a->id, 'craft', 'smith');
        $this->refusal('already_chosen', fn() => $this->game->empires->setSetting($a->id, 'craft', 'trader'));
        $this->refusal('unknown', fn() => $this->game->empires->setSetting($a->id, 'mood', 1));

        $api = new EmpireApi($this->game);
        $state = $api->state($a->userId)['empire'];
        $this->assertSame(['forge' => [], 'draft' => 25, 'craft' => 'smith'], $state['settings']);
        $this->assertSame(0, $state['unsettled_land']);
    }

    public function testARulesetChecksASettingItsOwnWay(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            public function validateSetting(string $key, mixed $value, EmpireState $state): ?string
            {
                return $key === 'draft' && $value > 20 && $state->population < 1000 ? 'too_few' : null;
            }
        };
        $this->play($r);
        $a = $this->newEmpire('ann');
        $this->game->empires->setSetting($a->id, 'draft', 20);
        $this->refusal('too_few', fn() => $this->game->empires->setSetting($a->id, 'draft', 21));
        $this->assertSame(20, $this->reload($a)->state->settings['draft']);
    }

    // ------------------------------------------------------------------ land

    public function testCapturedLandWaitsToBeSettled(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $report = $this->game->combat->attack($a->id, $d->id, 'conquest', ['soldier' => 10]);
        $this->assertSame(['unsettled' => 6], $report['gains'], '10% of 50 plains and 10 hills');
        $after = $this->reload($a);
        $this->assertSame(6, $after->state->unsettled);
        $this->assertSame($a->state->land, $after->state->land, 'none of it typed yet');

        $this->refusal('bad_land_type', fn() => $this->game->empires->settle($a->id, ['waste' => 1]));
        $this->refusal('not_enough_unsettled', fn() => $this->game->empires->settle($a->id, ['plains' => 7]));
        $this->refusal('bad_count', fn() => $this->game->empires->settle($a->id, ['plains' => 0]));
        $this->game->empires->settle($a->id, ['plains' => 4, 'forge' => '1']);
        $after = $this->reload($a)->state;
        $this->assertSame(1, $after->unsettled);
        $this->assertSame(54, $after->land['plains']);
        $this->assertSame(1, $after->land['forge']);
    }

    public function testActionsChangeLandFromOneTypeToAnother(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $this->refusal('nothing_to_convert', fn() => $this->game->actions->perform($a->id, 'clean', null, []));
        $this->db()->execute("INSERT INTO empire_land (empire_id, item_key, amount) VALUES (:e, 'waste', 10)", ['e' => $a->id]);
        $out = $this->game->actions->perform($a->id, 'clean', null, []);
        $this->assertSame(['from' => 'waste', 'to' => 'plains', 'acres' => 2], $out['converted']);
        $land = $this->reload($a)->state->land;
        $this->assertSame([8, 52], [$land['waste'], $land['plains']]);

        $this->game->actions->perform($a->id, 'clear', null, ['item' => 'forge', 'amount' => 3]);
        $land = $this->reload($a)->state->land;
        $this->assertSame([4, 6], [$land['hills'], $land['forge']], '2 acres a use, three uses');
        $this->refusal('bad_item', fn() => $this->game->actions->perform($a->id, 'clear', null, ['item' => 'waste', 'amount' => 1]));
    }

    public function testTheSchemaChecksSettingsAndLand(): void
    {
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem('empire_settings.forge.targets', function (array &$c): void { $c['empire_settings']['forge']['targets'] = []; });
        $problem('empire_settings.forge.rest', function (array &$c): void { $c['empire_settings']['forge']['rest'] = 'soldier'; });
        $problem('empire_settings.forge.start', function (array &$c): void { $c['empire_settings']['forge']['start'] = ['soldier' => 101]; });
        $problem('empire_settings.forge.start.gold', function (array &$c): void { $c['empire_settings']['forge']['start'] = ['gold' => 1]; });
        $problem('empire_settings.draft', function (array &$c): void { $c['empire_settings']['draft']['min'] = 40; });
        $problem('empire_settings.draft.start', function (array &$c): void { $c['empire_settings']['draft']['start'] = 31; });
        $problem('empire_settings.craft.options', function (array &$c): void { $c['empire_settings']['craft']['options'] = []; });
        $problem('empire_settings.craft.options.smith.modifiers.luck', function (array &$c): void {
            $c['empire_settings']['craft']['options']['smith']['modifiers'] = ['luck' => 2];
        });
        $problem('empire_settings.mood.kind', function (array &$c): void { $c['empire_settings']['mood'] = ['kind' => 'dial']; });
        $problem('land.types.forge.mix', function (array &$c): void { $c['land']['types']['forge']['mix'] = 'draft'; });
        $problem('land.types.forge.produces.food', function (array &$c): void { $c['land']['types']['forge']['produces']['food'] = 1; });
        $problem('land.types.waste.settle', function (array &$c): void { $c['land']['types']['waste']['settle'] = 'no'; });
        $problem('attack_types.volley.captured', function (array &$c): void { $c['attack_types']['volley']['captured'] = 'unsettled'; });
        $problem('attack_types.conquest.captured', function (array &$c): void { $c['attack_types']['conquest']['captured'] = 'lost'; });
        $problem('ruleset_actions.clean.convert.from', function (array &$c): void { $c['ruleset_actions']['clean']['convert']['from'] = 'sea'; });
        $problem('ruleset_actions.clean.convert.to', function (array &$c): void { $c['ruleset_actions']['clean']['convert']['to'] = 'waste'; });
        $problem('ruleset_actions.clean.convert', function (array &$c): void { $c['ruleset_actions']['clean']['convert']['acres'] = 2; });
        $problem('ruleset_actions.clear.convert.to', function (array &$c): void { $c['ruleset_actions']['clear']['items'] = ['plains', 'gold']; });
    }
}

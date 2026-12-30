<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Round modifiers in play (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 3), against a real database, on the demo ruleset
 * (Hearthvale), which offers `harvest` (round-wide food bonus) and `lean` (half the starting silver and half the opening
 * land market) besides the engine's `fast`, `slow`, `peaceful` and `no_trade`: the choice is stored with the round, the
 * family builds the game on the modified ruleset, the game plays by it (turns, attacks, bonuses), the Round page lists it
 * and rounds that start on their own take theirs from the settings. T0 is 2027-01-15 08:00 UTC.
 */
final class RoundModifiersGameTest extends DbTestCase
{
    private const T0 = 1_800_000_000;

    private Clock $clock;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    // ------------------------------------------------------------------ helpers

    /** The game the family builds now: on the modified ruleset while a round with modifiers runs. @param array<string,mixed> $settings */
    private function family(array $settings = []): Game
    {
        $game = (new EmpireFamily())->start($this->db(), ['key' => 'hearthvale'], ['rounds' => $settings] + static::$config, $this->clock);
        $this->assertTrue($game instanceof Game);
        return $game;
    }

    private function newEmpire(Game $game, int $round, string $player): Empire
    {
        $user = $game->players->register($player, "$player@example.test", 'password-123');
        $e = $game->empires->create($round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 40 WHERE empire_id = :id', ['id' => $e->id]);
        return $game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function settings(int $round): string
    {
        return (string)$this->db()->fetchValue('SELECT settings FROM rounds WHERE round_id = :id', ['id' => $round]);
    }

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e;
    }

    // ------------------------------------------------------------------ choosing and storing

    public function testTheAdminsChoiceIsStoredWithTheRoundInTheOrderItApplies(): void
    {
        $game = $this->family();
        $this->assertSame(['harvest', 'lean', 'fast', 'slow', 'peaceful', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_column($game->roundModifiers(), 'key'),
            'the ruleset\'s own, then the built-ins that work with it');
        $this->assertSame(['A bountiful harvest', 'Fast round'], [$game->roundModifiers()[0]['name'], $game->roundModifiers()[2]['name']]);
        $this->assertSame('Every farm and field yields half again as much food.', $game->roundModifiers()[0]['description']);
        $this->assertSame('Turns come twice as often, and twice as many can be kept.', $game->roundModifiers()[2]['description']);
        $id = $game->rounds->start('Round 1', 30, ['no_trade', 'fast', 'harvest', 'fast']);
        $this->assertSame('{"modifiers":["harvest","fast","no_trade"]}', $this->settings($id));
        $this->assertSame(['harvest', 'fast', 'no_trade'], $game->rounds->modifiers($id));
        $this->assertSame(['modifiers' => ['harvest', 'fast', 'no_trade']], $game->rounds->settings($id));
        $second = $this->family();
        $this->assertSame(['harvest', 'fast', 'no_trade'], array_column($second->roundModifiersOf($id), 'key'));
    }

    public function testARoundWithNoneStoresNothingAndPlaysAsThePackageGivesIt(): void
    {
        $game = $this->family();
        $id = $game->rounds->start('Round 1', 30);
        $this->assertSame('{}', $this->settings($id));
        $this->assertSame([], $this->family()->ruleset->activeRoundModifiers());
        $this->assertSame([], $game->roundModifiersOf($id));
        $this->assertFalse(in_array('modifiers', array_column($game->roundInfo($id), 'key'), true), 'no section without a choice');
    }

    public function testABrokenChoiceIsRefusedBeforeTheRoundBegins(): void
    {
        $game = $this->family();
        $e = $this->refusal('bad_round_modifiers', fn() => $game->rounds->start('Round 1', 30, ['fast', 'slow']));
        $this->assertContains('fast and slow cancel each other out', (string)$e->params['detail']);
        $this->refusal('bad_round_modifiers', fn() => $game->rounds->start('Round 1', 30, ['unheard_of']));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM rounds'), 'no round, and no half-made set-up');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM land_market'));
        $this->assertSame(['fast', 'peaceful'], $game->rounds->checkModifiers(['peaceful', 'fast']), 'the settings page checks the same way');
        $this->refusal('bad_round_modifiers', fn() => $game->rounds->checkModifiers(['nope']));
    }

    public function testAnotherRoundCannotStartWhileOneRuns(): void
    {
        $game = $this->family();
        $game->rounds->start('Round 1', 30, ['fast']);
        $this->refusal('round_active', fn() => $this->family()->rounds->start('Round 2', 30, ['peaceful']));
    }

    // ------------------------------------------------------------------ the game plays by them

    public function testFastChangesTheTurns(): void
    {
        $plain = $this->family();
        $this->assertSame([60, 120], [$plain->turns->accrualMinutes(), $plain->turns->maxTurns()]);
        $plain->rounds->start('Round 1', 30, ['fast']);
        $fast = $this->family();
        $this->assertSame(['fast'], $fast->ruleset->activeRoundModifiers());
        $this->assertSame([30, 240], [$fast->turns->accrualMinutes(), $fast->turns->maxTurns()], 'twice as many turns a day, twice as many kept');
        $this->assertSame([48, 240, 60, 36], array_values($fast->ruleset->pace()), 'starting turns and protection stay');
    }

    public function testPeacefulBlocksAnAttackAndAnOp(): void
    {
        $plain = $this->family();
        $round = $plain->rounds->start('Round 1', 30, ['peaceful']);
        $game = $this->family();
        $a = $this->newEmpire($game, $round, 'alice');
        $b = $this->newEmpire($game, $round, 'bob');
        $this->assertSame([[], [], null], [$game->ruleset->attackTypes(), $game->ruleset->ops(), $game->ruleset->raiders()]);
        $this->assertFalse($game->raiders->enabled());
        $this->refusal('unknown', fn() => $game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 1]));
        $this->refusal('unknown', fn() => $game->ops->cast($a->id, 'scout', $b->id));
        $info = [];
        foreach ($game->roundInfo($round) as $section) {
            foreach ($section['rows'] as $row) {
                $info[$section['key']][$row['key']] = $row;
            }
        }
        $this->assertSame([false, false, false, true], [$info['features']['attacks']['data'], $info['features']['ops']['data'],
            $info['features']['raiders']['data'], $info['features']['trade']['data']], 'the Round page shows what is off');
        $this->assertFalse(isset($info['limits']['attack_types']), 'and has nothing to say about limits that are gone');
    }

    public function testWithoutThePeacefulModifierTheAttackGoesAhead(): void
    {
        $game = $this->family();
        $round = $game->rounds->start('Round 1', 30);
        $a = $this->newEmpire($game, $round, 'alice');
        $b = $this->newEmpire($game, $round, 'bob');
        // the demo's map limits an attack to five steps and spreads empires far apart: stand them side by side
        $this->db()->execute("UPDATE map_occupants SET place_key = '0_0' WHERE round_id = :r AND kind = 'empire' AND ref_id = :id", ['r' => $round, 'id' => $a->id]);
        $this->db()->execute("UPDATE map_occupants SET place_key = '1_0' WHERE round_id = :r AND kind = 'empire' AND ref_id = :id", ['r' => $round, 'id' => $b->id]);
        $report = $game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 1]);
        $this->assertTrue(is_array($report), 'a raid is fought at once');
    }

    public function testANewRoundIsSetUpOnTheModifiedRuleset(): void
    {
        $game = $this->family();
        $round = $game->rounds->start('Lean round', 30, ['lean']);
        $this->assertSame(50, $game->land->stock($round), 'the opening land market is half of the 100 acres, though this game had no modifiers');
        $lean = $this->family();
        $this->assertSame(50, $lean->ruleset->landMarket()['stock'] ?? null);
        $e = $this->newEmpire($lean, $round, 'alice');
        $this->assertSame(500, $e->state->resources['gold'], 'half the starting silver');
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :id", ['id' => $round]);
        $plain = $this->family();
        $second = $plain->rounds->start('Plain round', 30);
        $this->assertSame(100, $plain->land->stock($second), 'the next round, with none, opens as the package says');
        $this->assertSame(1000, $this->newEmpire($plain, $second, 'bob')->state->resources['gold']);
    }

    public function testARoundWideBonusIsOnTheBonusesList(): void
    {
        $game = $this->family();
        $round = $game->rounds->start('Harvest', 30, ['harvest']);
        $harvest = $this->family();
        $e = $this->newEmpire($harvest, $round, 'alice');
        $bonuses = $harvest->bonuses->of($e);
        $this->assertSame(1.5, $bonuses['totals']['production.food']);
        $this->assertSame([['kind' => 'round', 'key' => 'round:harvest', 'count' => 1, 'modifier' => 'production.food', 'value' => 1.5,
            'hostile' => false, 'expires_at' => null, 'partner' => null, 'partner_name' => null, 'name' => 'A bountiful harvest']], $bonuses['sources']);
        $now = self::T0;
        $lang = new Lang('hearthvale');
        $ui = new \RealmForge\Core\Sections();
        ob_start();
        include dirname(__DIR__, 2) . '/src/Views/partials/bonuses.php';
        $html = (string)ob_get_clean() . $ui->place('empire');
        $this->assertContains('Production (Grain)', $html);
        $this->assertContains('A bountiful harvest +50%', $html);
        // the engine's own are worded in lang; a modifier without modifiers adds nothing to the list
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :id", ['id' => $round]);
        $fast = $this->family()->rounds->start('Fast', 30, ['fast']);
        $this->assertSame([], $this->family()->bonuses->of($this->newEmpire($this->family(), $fast, 'bob'))['sources']);
    }

    public function testAChoiceThatNoLongerAppliesIsPlayedWithoutAndLogged(): void
    {
        $game = $this->family();
        $round = $game->rounds->start('Round 1', 30, ['harvest']);
        $this->db()->execute('UPDATE rounds SET settings = :s WHERE round_id = :id', ['s' => '{"modifiers":["gone"]}', 'id' => $round]);
        $log = ini_set('error_log', sys_get_temp_dir() . '/rf_modifiers_' . bin2hex(random_bytes(3)) . '.log');
        try {
            $this->assertSame([], $this->family()->ruleset->activeRoundModifiers(), 'the site stays up, with the rules as the package gives them');
            $this->assertContains("'gone' is not a round modifier", (string)file_get_contents((string)ini_get('error_log')));
        } finally {
            @unlink((string)ini_get('error_log'));
            ini_set('error_log', (string)$log);
        }
    }

    // ------------------------------------------------------------------ the Round page

    public function testTheRoundPageListsTheModifiersAfterThePace(): void
    {
        $game = $this->family();
        $round = $game->rounds->start('Round 1', 30, ['harvest', 'fast', 'no_trade']);
        $game = $this->family();
        $keys = array_column($game->roundInfo($round), 'key');
        $this->assertSame(['round', 'pace', 'modifiers', 'limits', 'features', 'events', 'join', 'defeat'], $keys);
        $section = $game->roundInfo($round)[2];
        $this->assertSame(['modifiers', 'Round modifiers'], [$section['key'], $section['title']]);
        $this->assertContains('last until the round ends', (string)$section['note']);
        $this->assertSame([['key' => 'harvest', 'label' => 'A bountiful harvest', 'value' => 'Every farm and field yields half again as much food.', 'data' => 'harvest'],
            ['key' => 'fast', 'label' => 'Fast round', 'value' => 'Turns come twice as often, and twice as many can be kept.', 'data' => 'fast'],
            ['key' => 'no_trade', 'label' => 'No trade', 'value' => 'There is no trade between players, and no market.', 'data' => 'no_trade']], $section['rows']);
        $pace = $game->roundInfo($round)[1]['rows'];
        $this->assertSame('48 a day', $pace[0]['value'], 'the other sections show the modified numbers');
        // after the round, the page for it still lists what it was played with
        $game->rounds->end($round);
        $after = $this->family();
        $this->assertSame(['harvest', 'fast', 'no_trade'], array_column($after->roundModifiersOf($round), 'key'));
        $this->assertTrue(in_array('modifiers', array_column($after->roundInfo($round), 'key'), true));
    }

    // ------------------------------------------------------------------ rounds that start on their own

    public function testARoundThatStartsOnItsOwnTakesTheConfiguredChoice(): void
    {
        foreach (['fast, peaceful', ['fast', 'peaceful'], ' peaceful  fast ', ''] as $setting) {
            $this->db()->execute('DELETE FROM rounds');
            $options = ['auto_start' => true, 'pause_hours' => 0, 'days' => 10, 'name' => 'Auto {n}', 'modifiers' => $setting];
            $game = $this->family($options);
            $first = $game->rounds->start('Round 1', 10);
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM rounds WHERE settings <> '{}'"), 'a round by hand picks its own');
            $this->clock->advance(86400 * 11);
            $this->assertSame(1, $game->rounds->endDue());
            $next = $game->rounds->startDue();
            $this->assertTrue($next !== null && $next !== $first);
            $this->assertSame($setting === '' ? [] : ['fast', 'peaceful'], $game->rounds->modifiers((int)$next), is_array($setting) ? 'a list' : "'$setting'");
            $this->assertSame($setting === '' ? [] : ['fast', 'peaceful'], $this->family()->ruleset->activeRoundModifiers());
            $this->clock->advance(86400 * 11);
            $game->rounds->endDue();
        }
    }

    public function testABrokenConfiguredChoiceStopsTheRoundFromStarting(): void
    {
        $game = $this->family(['auto_start' => true, 'pause_hours' => 0, 'days' => 10, 'modifiers' => 'fast, slow']);
        $game->rounds->start('Round 1', 10);
        $this->clock->advance(86400 * 11);
        $game->rounds->endDue();
        $this->refusal('bad_round_modifiers', fn() => $game->rounds->startDue());
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM rounds'), 'no second round');
    }

    public function testAGameBuiltOnARulesetObjectSetsUpTheModifiedRoundToo(): void
    {
        $ruleset = EmpireFamily::ruleset('hearthvale');
        $this->assertTrue($ruleset instanceof ConfigRuleset);
        $game = new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $round = $game->rounds->start('Round 1', 30, ['lean']);
        $this->assertSame(50, $game->land->stock($round));
        $this->assertSame(100, $ruleset->landMarket()['stock'] ?? null, 'the ruleset object is not changed');
    }
}

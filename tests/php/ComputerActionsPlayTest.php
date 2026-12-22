<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * The `computer.actions` hints and a focus action's own sections, played for real (docs/RULESETS.md#computer-players): a session of
 * a computer player asks the strategy for moves and plays them through the game's own actions (`Game::apiActions()`), so a focus
 * action the strategy can read nothing of is spent turns on when its hint says so, an own action that needs a target is played against
 * another empire, and a `never` action is not played, on a real database. T0 is 08:00 UTC.
 */
final class ComputerActionsPlayTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;

    private Clock $clock;
    private Game $game;

    /**
     * @param array<string,mixed> $computer
     * @return array<string,mixed>
     */
    private static function config(array $computer): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        unset($c['autoplay']);
        $c['actions'] = ['gather' => ['turns' => 2], 'tax' => ['turns' => 1, 'boost' => ['income' => 1.1]]];
        $c['meters'] = ['cheer' => ['start' => 50]];
        $c['ruleset_actions'] = [
            'envoy' => ['params' => ['target'], 'turns' => 1, 'cost' => ['gold' => 5], 'meters' => ['cheer' => 5]],
            'sulk' => ['turns' => 1, 'meters' => ['cheer' => -5]],
        ];
        $c['computer'] = $computer;
        return $c;
    }

    /** @param array<string,mixed> $computer */
    private function play(array $computer): void
    {
        $config = self::config($computer);
        $this->assertSame([], (new RulesetSchema())->validate($config), 'the test ruleset is good');
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->clock = new Clock(self::T0);
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, new SeededRandom(5));
        $this->game->rounds->start('Round 1', 30);
    }

    /**
     * Wake two players for a day's hours and collect what the first one played, and what was refused.
     * @return array{notes:list<string>, id:int, other:int}
     */
    private function day(): array
    {
        $a = $this->game->computers->add('builder', 'hard');
        $b = $this->game->computers->add('trader', 'hard');
        $this->db()->execute('UPDATE empires SET turns_used = 20');
        $this->db()->execute("UPDATE empire_resources SET amount = 1000000 WHERE item_key = 'gold'");
        $notes = [];
        for ($h = 1; $h <= 8; $h++) {
            $this->clock->set(self::T0 + $h * self::HOUR);
            $this->game->turns->accrue(1);
            $r = $this->game->computers->wake($a, true);
            $this->assertSame(null, $r['error'], "hour $h");
            array_push($notes, ...$r['notes']);
        }
        return ['notes' => $notes, 'id' => $a, 'other' => $b];
    }

    private function empireOf(int $userId): \RealmForge\Engine\Empire
    {
        $e = $this->game->store->forPlayer($this->game->rounds->current()['round_id'], $userId);
        $this->assertTrue($e !== null);
        return $e;
    }

    public function testAFocusActionTheStrategyCannotReadIsSpentTurnsOnWhenItsHintSaysSo(): void
    {
        $this->play(['actions' => ['gather' => ['weight' => 9]]]);
        $r = $this->day();
        $this->assertTrue(in_array('turns: gather', $r['notes'], true), 'it gathered: ' . json_encode($r['notes']));
        $this->assertTrue($this->empireOf($r['id'])->turnsUsed > 20, 'the turns were really spent');
        $this->assertSame([], array_values(array_filter($r['notes'], static fn(string $n): bool => preg_match('/^refused (act|turns)/', $n) === 1)), 'neither the turns nor the action were refused');
    }

    public function testWithoutTheHintItIsNotChosenOverAnActionWithAWorth(): void
    {
        $this->play([]);
        $r = $this->day();
        $this->assertFalse(in_array('turns: gather', $r['notes'], true), 'gathering reads as nothing: ' . json_encode($r['notes']));
    }

    public function testAHintedTargetActionIsPlayedAgainstAnotherEmpire(): void
    {
        $this->play(['actions' => ['envoy' => ['target' => 'any', 'weight' => 6]]]);
        $r = $this->day();
        $this->assertTrue(in_array('act: envoy', $r['notes'], true), 'it sent an envoy: ' . json_encode($r['notes']));
        $this->assertSame([], array_values(array_filter($r['notes'], static fn(string $n): bool => preg_match('/^refused (act|turns)/', $n) === 1)), 'neither the turns nor the action were refused');
        $this->assertTrue($this->empireOf($r['id'])->state->meters['cheer'] > 50, 'its cheer rose');
    }

    public function testATargetActionWithNoHintIsNeverPlayed(): void
    {
        $this->play([]);
        $r = $this->day();
        $this->assertFalse(in_array('act: envoy', $r['notes'], true), json_encode($r['notes']));
    }

    public function testANeverActionIsNeverPlayed(): void
    {
        $this->play(['actions' => ['envoy' => ['target' => 'any', 'weight' => 6, 'never' => true], 'gather' => ['weight' => 9, 'never' => true],
            'sulk' => ['weight' => 9, 'never' => true]]]);
        $r = $this->day();
        $played = array_values(array_filter($r['notes'], static fn(string $n): bool => preg_match('/^(act: (envoy|sulk)|turns: gather)/', $n) === 1));
        $this->assertSame([], $played);
        $this->assertTrue(count($r['notes']) > 0, 'it still played');
    }
}

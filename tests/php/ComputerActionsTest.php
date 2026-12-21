<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Core\Random;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\Empire;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * What the built-in computer strategy reads of a ruleset's focus actions and own actions (docs/RULESETS.md#computer-players): the
 * engine's own sections that give a focus action its worth (boost, explore, meters, timed effects, `autoplay`), and the optional
 * `computer.actions` hints (`weight`, `target`, `never`), checked on the strategy itself with the dice that always give the lowest
 * number, so it always takes the best choice; and the schema's check of the hints. No database.
 */
final class ComputerActionsTest extends TestCase
{
    /** @return array<string,mixed> the `test` ruleset with its focus actions, own actions and autoplay replaced */
    private static function config(array $actions = [], array $own = [], array $computer = [], ?array $autoplay = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['actions'] = $actions;
        $c['ruleset_actions'] = $own;
        $c['autoplay'] = $autoplay;
        $c['meters'] = ['cheer' => ['start' => 50]];
        $c['computer'] = $computer;
        if ($computer === []) {
            unset($c['computer']);
        }
        if ($autoplay === [] || $autoplay === null) {
            unset($c['autoplay']);
        }
        return $c;
    }

    /**
     * Ask the strategy for a step.
     * @param array<string,mixed> $config @param array<string,mixed> $empire what differs in the empire's view
     * @param list<array<string,mixed>> $targets
     * @return list<ComputerMove>
     */
    private function decide(array $config, array $empire = [], array $targets = []): array
    {
        $view = ['empire' => $empire + ['status' => Empire::ACTIVE, 'turns' => 50, 'resources' => ['gold' => 1000, 'food' => 500],
            'meters' => ['cheer' => 50], 'protected_turns' => 0, 'score' => 100, 'population' => 100, 'units' => []]];
        $actions = ['turns' => ['action', 'times'], 'act' => ['action', 'target', 'item', 'amount']];
        $c = new ComputerContext(1, 'builder', 'hard', $view, $actions, 1_800_000_000, 30, 0, [], new LowestDice(), static fn(): array => $targets);
        return (new EmpireStrategy(new ConfigRuleset($config)))->decide($c);
    }

    /** The action the strategy spent its turns on ('' for the plain turn), or null when it spent none. @param list<ComputerMove> $moves */
    private function focus(array $moves): ?string
    {
        foreach ($moves as $m) {
            if ($m->action === 'turns') {
                return (string)$m->params['action'];
            }
        }
        return null;
    }

    /** @param list<ComputerMove> $moves @return list<array<string,mixed>> the own actions it played */
    private function acts(array $moves): array
    {
        return array_values(array_map(static fn(ComputerMove $m): array => $m->params, array_filter($moves, static fn(ComputerMove $m): bool => $m->action === 'act')));
    }

    /** @return array<string,mixed> */
    private static function rival(int $id, array $more = []): array
    {
        return $more + ['empire_id' => $id, 'name' => "Rival$id", 'rank' => $id, 'score' => 100, 'land' => 50, 'protected' => false, 'range' => false,
            'friend' => false, 'distance' => null, 'reach' => true];
    }

    // ------------------------------------------------------------------ what the engine's sections give a focus action

    public function testATimedEffectGivesAFocusActionItsWorth(): void
    {
        $effect = ['modifier' => 'income', 'value' => 1.5, 'minutes' => 240];
        $this->assertSame('rally', $this->focus($this->decide(self::config(['rally' => ['turns' => 1, 'effects' => [$effect]], 'idle' => ['turns' => 1]]))));
        $this->assertSame('', $this->focus($this->decide(self::config(['idle' => ['turns' => 1]]))), 'with nothing to read, the plain turn');
    }

    public function testAMeterGivesAFocusActionItsWorthUntilTheMeterIsFull(): void
    {
        $config = self::config(['rest' => ['turns' => 1, 'meters' => ['cheer' => 30]]]);
        $this->assertSame('rest', $this->focus($this->decide($config, ['meters' => ['cheer' => 40]])));
        $this->assertSame('', $this->focus($this->decide($config, ['meters' => ['cheer' => 100]])), 'a full meter gains nothing');
        $costly = self::config(['sulk' => ['turns' => 1, 'meters' => ['cheer' => -30]]]);
        $this->assertSame('', $this->focus($this->decide($costly)), 'an action that lowers a meter is not a gain');
    }

    public function testTheRulesetsOwnAutoplayNamesTheActionToPlay(): void
    {
        $config = self::config(['gather' => ['turns' => 1], 'other' => ['turns' => 1]], [], [], [['action' => 'gather', 'below' => ['food' => 300]]]);
        $this->assertSame('gather', $this->focus($this->decide($config, ['resources' => ['gold' => 1000, 'food' => 100]])), 'food is short');
        $this->assertSame('', $this->focus($this->decide($config, ['resources' => ['gold' => 1000, 'food' => 900]])), 'it is not');
    }

    public function testBoostsOfEveryKindCount(): void
    {
        foreach (['upkeep.gold' => 0.5, 'growth' => 1.5, 'food_consumption' => 0.5, 'decay.food' => 0.5, '+attacks' => 2] as $name => $value) {
            $config = self::config(['edge' => ['turns' => 1, 'boost' => [$name => $value]]]);
            $this->assertSame('edge', $this->focus($this->decide($config)), "a boost of $name");
        }
    }

    // ------------------------------------------------------------------ the hints on a focus action

    public function testAWeightGivesAnActionTheStrategyCannotReadAWorthOfAPlainTurnsTimesIt(): void
    {
        $focus = ['harvest' => ['turns' => 1]];
        $this->assertSame('', $this->focus($this->decide(self::config($focus))), 'no hint: a plain turn');
        $this->assertSame('harvest', $this->focus($this->decide(self::config($focus, [], ['actions' => ['harvest' => ['weight' => 3]]]))));
        $this->assertSame('', $this->focus($this->decide(self::config($focus, [], ['actions' => ['harvest' => ['weight' => 0.5]]]))), 'half a plain turn is less');
        $this->assertSame('', $this->focus($this->decide(self::config($focus, [], ['actions' => ['harvest' => ['weight' => 3, 'never' => true]]]))));
    }

    public function testAWeightScalesWhatAnActionGives(): void
    {
        $focus = ['tax' => ['turns' => 1, 'boost' => ['income' => 1.2]], 'dig' => ['turns' => 1, 'boost' => ['income' => 1.5]]];
        $this->assertSame('dig', $this->focus($this->decide(self::config($focus))));
        $this->assertSame('tax', $this->focus($this->decide(self::config($focus, [], ['actions' => ['tax' => ['weight' => 4]]]))));
    }

    public function testANeverActionIsNotPlayedWhateverItsWorth(): void
    {
        $focus = ['tax' => ['turns' => 1, 'boost' => ['income' => 2]]];
        $this->assertSame('tax', $this->focus($this->decide(self::config($focus))));
        $this->assertSame('', $this->focus($this->decide(self::config($focus, [], ['actions' => ['tax' => ['never' => true]]]))));
        $this->assertSame('', $this->focus($this->decide(self::config($focus, [], ['actions' => ['tax' => ['weight' => 0]]]))), 'a weight of 0 is never');
    }

    // ------------------------------------------------------------------ the ruleset's own actions

    public function testAnActionThatNeedsATargetIsSkippedWithoutAHint(): void
    {
        $own = ['envoy' => ['params' => ['target'], 'turns' => 1, 'cost' => ['gold' => 5], 'meters' => ['cheer' => 5]]];
        $this->assertSame([], $this->acts($this->decide(self::config([], $own), [], [self::rival(9)])));
    }

    public function testAHintedTargetActionIsPlayedAgainstAnAllowedTarget(): void
    {
        $own = ['envoy' => ['params' => ['target'], 'turns' => 1, 'cost' => ['gold' => 5], 'meters' => ['cheer' => 5]]];
        $hint = static fn(string $who): array => ['actions' => ['envoy' => ['target' => $who]]];
        $rivals = [self::rival(7, ['protected' => true]), self::rival(8, ['friend' => true]), self::rival(9)];

        $this->assertSame([['action' => 'envoy', 'target' => 9]], $this->acts($this->decide(self::config([], $own, $hint('rival')), [], $rivals)),
            'a rival: not the protected one, not the friend');
        $this->assertSame([['action' => 'envoy', 'target' => 8]], $this->acts($this->decide(self::config([], $own, $hint('ally')), [], $rivals)), 'an ally');
        $any = $this->acts($this->decide(self::config([], $own, $hint('any')), [], $rivals));
        $this->assertTrue($any === [['action' => 'envoy', 'target' => 8]] || $any === [['action' => 'envoy', 'target' => 9]], 'any but the protected one');

        $this->assertSame([], $this->acts($this->decide(self::config([], $own, $hint('ally')), [], [self::rival(9)])), 'no ally to be found');
        $this->assertSame([], $this->acts($this->decide(self::config([], $own, $hint('rival')), [], [self::rival(7, ['protected' => true])])), 'only a protected rival');
        $this->assertSame([], $this->acts($this->decide(self::config([], $own, $hint('any')), [], [self::rival(6, ['reach' => false])])), 'out of reach');
        $this->assertSame([], $this->acts($this->decide(self::config([], $own, $hint('rival')), ['protected_turns' => 5], $rivals)),
            'the actor is under protection and the action may not be used then');
    }

    public function testATargetActionThatMayBeUsedUnderProtectionIsPlayedAgainstAProtectedEmpire(): void
    {
        $own = ['greet' => ['params' => ['target'], 'turns' => 1, 'in_protection' => true, 'gives' => ['food' => 40]]];
        $config = self::config([], $own, ['actions' => ['greet' => ['target' => 'any']]]);
        $this->assertSame([['action' => 'greet', 'target' => 3]], $this->acts($this->decide($config, ['protected_turns' => 4], [self::rival(3, ['protected' => true])])));
    }

    public function testAWeightGivesAnOwnActionWithNothingToReadAWorth(): void
    {
        $own = ['bow' => ['turns' => 1]];
        $this->assertSame([], $this->acts($this->decide(self::config([], $own))), 'no hint: nothing to gain');
        $this->assertSame([['action' => 'bow']], $this->acts($this->decide(self::config([], $own, ['actions' => ['bow' => ['weight' => 1]]]))));
        $this->assertSame([], $this->acts($this->decide(self::config([], $own, ['actions' => ['bow' => ['weight' => 1, 'never' => true]]]))));
    }

    public function testANeverOwnActionIsNotPlayedEvenWhenItGivesALot(): void
    {
        $own = ['forage' => ['turns' => 1, 'gives' => ['food' => 80]]];
        $this->assertSame([['action' => 'forage']], $this->acts($this->decide(self::config([], $own))));
        $this->assertSame([], $this->acts($this->decide(self::config([], $own, ['actions' => ['forage' => ['never' => true]]]))));
    }

    public function testAnOwnActionWithAnAmountAsksOnlyForWhatItCanPayFor(): void
    {
        $own = ['alms' => ['params' => ['amount'], 'max_amount' => 20, 'turns' => 0, 'cost' => ['gold' => 20]]];
        $config = self::config([], $own, ['actions' => ['alms' => ['weight' => 1]]]);
        $played = $this->acts($this->decide($config, ['resources' => ['gold' => 1000, 'food' => 500]]));
        $this->assertSame([['action' => 'alms', 'amount' => 12]], $played, 'a quarter of 1000 gold at 20 each');
    }

    // ------------------------------------------------------------------ the schema

    public function testTheActionHintsAreChecked(): void
    {
        $schema = new RulesetSchema();
        $own = ['envoy' => ['params' => ['target'], 'turns' => 1, 'meters' => ['cheer' => 5]], 'bow' => ['turns' => 1]];
        $focus = ['harvest' => ['turns' => 1], 'dig' => ['turns' => 1]];
        $good = ['actions' => ['harvest' => ['weight' => 3], 'dig' => ['never' => true], 'envoy' => ['target' => 'rival', 'weight' => 2.5], 'bow' => []]];
        $this->assertSame([], $schema->validate(self::config($focus, $own, $good)));
        $cases = [
            'an unknown action' => ['actions' => ['fly' => ['weight' => 1]]],
            'a list of hints' => ['actions' => [['weight' => 1]]],
            'a hint that is not a list' => ['actions' => ['harvest' => 3]],
            'a weight that is not a number' => ['actions' => ['harvest' => ['weight' => 'high']]],
            'a weight too big' => ['actions' => ['harvest' => ['weight' => 11]]],
            'a negative weight' => ['actions' => ['harvest' => ['weight' => -1]]],
            'a never that is not true or false' => ['actions' => ['harvest' => ['never' => 1]]],
            'an unknown target' => ['actions' => ['envoy' => ['target' => 'enemy']]],
            'a target that is not a name' => ['actions' => ['envoy' => ['target' => true]]],
            'a target for a focus action' => ['actions' => ['harvest' => ['target' => 'any']]],
            'a target for an action that takes none' => ['actions' => ['bow' => ['target' => 'any']]],
            'an unknown hint key' => ['actions' => ['harvest' => ['often' => 2]]],
            'actions that are not a list' => ['actions' => 'all'],
        ];
        foreach ($cases as $what => $computer) {
            $this->assertTrue($schema->validate(self::config($focus, $own, $computer)) !== [], "$what is refused");
        }
    }

    public function testTheHintsReachTheStrategyThroughTheRuleset(): void
    {
        $config = self::config(['harvest' => ['turns' => 1]], [], ['actions' => ['harvest' => ['weight' => 2]]]);
        $this->assertSame(['harvest' => ['weight' => 2.0, 'target' => null, 'never' => false]], (new ConfigRuleset($config))->computer()['actions']);
        $this->assertSame([], (new ConfigRuleset(self::config()))->computer()['actions'], 'none by default');
    }
}

/** Dice that always give the lowest number, so the strategy always takes its best choice and the first of any list. */
final class LowestDice implements Random
{
    public function between(float $min, float $max): float
    {
        return $min;
    }
}

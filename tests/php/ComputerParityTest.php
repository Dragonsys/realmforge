<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Core\Random;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TickReport;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/** Dice that always give the middle of the range: a chance of p is played when p is more than a half. */
final class MidDice implements Random
{
    public function between(float $min, float $max): float
    {
        return ($min + $max) / 2;
    }
}

/**
 * The `test` ruleset with a tax that has a cost of its own: riots (the unrest level worsens one step) above one rate, and slower growth
 * above another, as the add-on rulesets' own classes do. Nothing in its config says so: only a tick of it shows.
 */
final class TaxyRuleset extends ConfigRuleset
{
    /** @param array<string,mixed> $config */
    public function __construct(array $config, private int $riotAbove = 1000, private int $dragAbove = 1000)
    {
        parent::__construct($config);
    }

    public function modifier(EmpireState $state, string $name, ?string $action = null): float
    {
        $m = parent::modifier($state, $name, $action);
        return $name === 'growth' && $state->taxRate > $this->dragAbove ? $m * 0.5 : $m;
    }

    protected function unrest(EmpireState $s, TickContext $c, TickReport $r, array &$flags): EmpireState
    {
        $s = parent::unrest($s, $c, $r, $flags);
        return $s->taxRate > $this->riotAbove ? $s->with(['unrest' => $this->unrestLevels()[1]]) : $s;
    }
}

/**
 * The built-in computer strategy plays like a regular player (#225): it declares war where the ruleset wants one before an attack,
 * casts ops with the unit or job the op names, trades every good of the world market by what it holds against what it needs, sets the
 * tax rate and its settings, settles and pulls down, puts idle people to work, banks surplus silver, answers and offers trade deals and
 * joins and founds alliances, each of them ruled out or scaled by a `computer.actions` hint; and the context carries the ruleset's own
 * state of the empire. Checked on the strategy itself with dice that always give the lowest number (so it always takes the best
 * choice), and the schema's check of the new keys. No database.
 */
final class ComputerParityTest extends TestCase
{
    /** Every action a game of the `test` ruleset's kind has, as the strategy asks for one. */
    private const ACTIONS = ['turns', 'act', 'build', 'train', 'buy_land', 'attack', 'raid', 'cast', 'learn_group', 'declare_war', 'market_buy',
        'market_sell', 'tax', 'set_setting', 'settle', 'demolish', 'hire', 'fire', 'deposit', 'withdraw', 'invest', 'cash_in', 'offer_deal',
        'accept_deal', 'decline_deal', 'create_alliance', 'invite', 'join_alliance', 'decline_invite', 'accept_treaty', 'decline_treaty',
        'stand_for_leader', 'vote_leader', 'declare_alliance_war', 'propose_alliance_treaty', 'accept_alliance_treaty', 'decline_alliance_treaty',
        'propose_treaty', 'accept_offer', 'pay_debt', 'auto_pay', 'open_group_attack', 'join_group_attack', 'launch_group_attack'];

    /** Makes the ruleset a check plays on from its config, instead of the plain config ruleset. */
    private ?\Closure $make = null;

    /**
     * The `test` ruleset with what the checks need, and the changes of the one check.
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        unset($c['autoplay']);
        $c['actions'] = [];
        $c['resources'] += ['wood' => ['start' => 0], 'deposits' => ['start' => 0, 'safe' => true]];
        $c['market'] += ['wood' => ['price' => 4, 'stock' => 500, 'max_stock' => 1000, 'refill_per_day' => 100, 'sell_share' => 0.5]];
        return array_replace($c, $changes);
    }

    /**
     * Ask the strategy for a step and keep the moves by their action.
     * @param array<string,mixed> $config @param array<string,mixed> $empire what differs in the empire's state @param array<string,mixed> $more
     *     what differs in the rest of the view @param list<array<string,mixed>> $targets
     * @return array<string,list<array<string,mixed>>> action => the parameters of each move
     */
    private function played(array $config, array $empire = [], array $more = [], array $targets = [], string $personality = 'builder',
        int $step = 0, ?Random $dice = null, string $difficulty = 'hard', array $extra = []): array
    {
        $moves = $this->decide($config, $empire, $more, $targets, $personality, $step, $dice, $difficulty, $extra);
        $out = [];
        foreach ($moves as $m) {
            $out[$m->action][] = $m->params;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $config @param array<string,mixed> $empire @param array<string,mixed> $more @param list<array<string,mixed>> $targets
     * @return list<ComputerMove>
     */
    private function decide(array $config, array $empire = [], array $more = [], array $targets = [], string $personality = 'builder',
        int $step = 0, ?Random $dice = null, string $difficulty = 'hard', array $extra = []): array
    {
        $view = $more + ['empire' => $empire + ['status' => 'active', 'empire_id' => 1, 'name' => 'Mine', 'turns' => 50, 'protected_turns' => 0,
            'score' => 100, 'population' => 100, 'race' => 'human', 'unrest' => 'calm', 'tax_rate' => 20, 'resources' => ['gold' => 1000, 'food' => 500],
            'units' => ['soldier' => 10], 'buildings' => [], 'land' => ['plains' => 50, 'hills' => 10], 'workers' => [], 'idle' => 0,
            'settings' => [], 'unsettled_land' => 0, 'free_land' => null, 'meters' => [], 'op_groups' => []]];
        $c = new ComputerContext(1, $personality, $difficulty, $view, array_fill_keys(self::ACTIONS, []), 1_800_000_000, 30, $step, [],
            $dice ?? new LowestDice(), static fn(): array => $targets, $extra);
        return (new EmpireStrategy($this->make === null ? new ConfigRuleset($config) : ($this->make)($config)))->decide($c);
    }

    /** @return array<string,mixed> */
    private static function rival(int $id, array $more = []): array
    {
        return $more + ['empire_id' => $id, 'name' => "Rival$id", 'rank' => $id, 'score' => 100, 'land' => 50, 'protected' => false, 'range' => false,
            'friend' => false, 'distance' => null, 'reach' => true, 'war' => false];
    }

    // ------------------------------------------------------------------ group attacks

    /**
     * What the view's `group_attacks` holds for an alliance with open groups.
     * @param list<array<string,mixed>> $open @param array<string,mixed> $more
     * @return array<string,mixed>
     */
    private static function groups(array $open = [], ?int $mine = null, int $mates = 2, array $more = []): array
    {
        return ['group_attacks' => $more + ['types' => ['raid', 'volley'], 'settings' => ['min_members' => 2, 'turns' => null, 'share' => 0.8, 'launch_early' => true],
            'mine' => $mine, 'mates' => $mates, 'open' => $open]];
    }

    /** @return array<string,mixed> */
    private static function open(int $id, int $target, array $more = []): array
    {
        return $more + ['group_id' => $id, 'opener_id' => 9, 'opener' => 'Ally', 'type' => 'raid', 'target' => ['kind' => 'empire', 'id' => $target, 'name' => "Rival$target"],
            'launch_at' => 1_800_000_900, 'seconds_left' => 900, 'members' => [], 'pooled' => ['soldier' => 5], 'strength' => 10.0, 'joined' => false,
            'mine' => false, 'can_join' => true, 'blocked' => null, 'can_launch' => false, 'can_cancel' => false, 'cost' => 2];
    }

    private static function groupConfig(array $changes = []): array
    {
        $c = self::config($changes);
        $c['combat']['group'] = ['enabled' => true, 'min_members' => 2];
        return $c;
    }

    public function testItJoinsAnAlliesGroupAttackOnARivalItWouldAttackAnyway(): void
    {
        $played = $this->played(self::groupConfig(), [], self::groups([self::open(7, 2)]), [self::rival(2)], 'raider');
        $this->assertSame(1, count($played['join_group_attack'] ?? []), 'it joined');
        $this->assertSame(7, $played['join_group_attack'][0]['group']);
        $this->assertSame(['soldier' => 7], $played['join_group_attack'][0]['units'], 'with what it can spare: 70% of its soldiers');
        $this->assertFalse(isset($played['attack']), 'its turns went to the group, not to an attack of its own');
    }

    public function testItJoinsNoGroupThatIsNotOneItWouldAttack(): void
    {
        $open = self::groups([self::open(7, 2)]);
        $this->assertFalse(isset($this->played(self::groupConfig(), [], $open, [self::rival(2, ['protected' => true])], 'raider')['join_group_attack']), 'a protected target');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], $open, [self::rival(2, ['friend' => true])], 'raider')['join_group_attack']), 'a friend');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], $open, [self::rival(2, ['range' => true])], 'raider')['join_group_attack']), 'out of range');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], $open, [self::rival(3)], 'raider')['join_group_attack']), 'not on its list at all');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], self::groups([self::open(7, 2, ['can_join' => false])]), [self::rival(2)], 'raider')['join_group_attack']), 'one it may not join');
        $this->assertFalse(isset($this->played(self::groupConfig(), ['units' => []], $open, [self::rival(2)], 'raider')['join_group_attack']), 'no units to spare');
        $this->assertFalse(isset($this->played(self::groupConfig(), ['protected_turns' => 10], $open, [self::rival(2)], 'raider')['join_group_attack']), 'itself protected');
        $war = self::groupConfig(['diplomacy' => ['require_war' => true, 'alliance_size' => 3]]);
        $this->assertFalse(isset($this->played($war, [], $open, [self::rival(2)], 'raider')['join_group_attack']), 'not at war with it');
        $this->assertTrue(isset($this->played($war, [], $open, [self::rival(2, ['war' => true])], 'raider')['join_group_attack']), 'at war with it');
    }

    public function testItLaunchesItsOwnGroupOnceItMayAndKeepsToTheHints(): void
    {
        $mine = self::groups([self::open(7, 2, ['mine' => true, 'joined' => true, 'can_launch' => true, 'can_cancel' => true])], 7);
        $played = $this->played(self::groupConfig(), [], $mine, [self::rival(2)], 'raider');
        $this->assertSame([['group' => 7]], $played['launch_group_attack'] ?? []);
        $this->assertFalse(isset($played['join_group_attack']) || isset($played['open_group_attack']), 'one group at a time');
        $waiting = self::groups([self::open(7, 2, ['mine' => true, 'joined' => true])], 7);
        $this->assertFalse(isset($this->played(self::groupConfig(), [], $waiting, [self::rival(2)], 'raider')['launch_group_attack']), 'not before it may');
        foreach (['launch_group_attack' => 'launch_group_attack', 'join_group_attack' => 'join_group_attack'] as $hint => $move) {
            $view = $hint === 'launch_group_attack' ? $mine : self::groups([self::open(7, 2)]);
            $never = $this->played(self::groupConfig(['computer' => ['actions' => [$hint => ['never' => true]]]]), [], $view, [self::rival(2)], 'raider');
            $this->assertFalse(isset($never[$move]), "never $move");
        }
    }

    public function testItOpensAGroupAttackOnAStrongerRivalOnlyWhenEnoughAlliesCouldJoin(): void
    {
        $strong = [self::rival(2, ['score' => 200])];
        $opened = $this->played(self::groupConfig(), [], self::groups([], null, 2), $strong, 'raider');
        $this->assertSame(1, count($opened['open_group_attack'] ?? []), 'it opened one');
        $this->assertSame(2, $opened['open_group_attack'][0]['target']);
        $this->assertSame('raid', $opened['open_group_attack'][0]['type']);
        $this->assertSame(['soldier' => 7], $opened['open_group_attack'][0]['units']);
        $this->assertFalse(isset($this->played(self::groupConfig(), [], self::groups([], null, 0), $strong, 'raider')['open_group_attack']), 'no ally to join');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], self::groups([], null, 2), [self::rival(2, ['score' => 90])], 'raider')['open_group_attack']), 'a rival it can beat alone is not worth it');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], self::groups([], null, 2), [self::rival(2, ['score' => 900])], 'raider')['open_group_attack']), 'nor one far beyond them');
        $this->assertFalse(isset($this->played(self::groupConfig(), [], [], $strong, 'raider')['open_group_attack']), 'a game with no group attacks');
        $never = $this->played(self::groupConfig(['computer' => ['actions' => ['open_group_attack' => ['never' => true]]]]), [], self::groups([], null, 2), $strong, 'raider');
        $this->assertFalse(isset($never['open_group_attack']));
        $this->assertFalse(isset($this->played(self::groupConfig(), [], self::groups([], null, 2), $strong, 'builder')['open_group_attack']), 'a builder keeps to its land');
    }

    public function testTheModelIsNeverOfferedAGroupAttack(): void
    {
        foreach (['open_group_attack', 'join_group_attack', 'launch_group_attack'] as $a) {
            $this->assertFalse(in_array($a, EmpireStrategy::LLM_ACTIONS, true), "$a stays out of the model's hands");
            $this->assertTrue(in_array($a, EmpireStrategy::MOVES, true), "$a is a move of the built-in strategy");
        }
    }

    // ------------------------------------------------------------------ war

    public function testItDeclaresWarBeforeItAttacksWhereTheRulesetRequiresIt(): void
    {
        $config = self::config(['diplomacy' => ['require_war' => true, 'alliance_size' => 3]]);
        $moves = $this->decide($config, [], [], [self::rival(2)], 'raider');
        $names = array_map(static fn(ComputerMove $m): string => $m->action, $moves);
        $first = array_search('declare_war', $names, true);
        $this->assertTrue($first !== false, 'it declared war: ' . implode(',', $names));
        $this->assertSame(['target' => 2], $moves[$first]->params);
        $this->assertSame('attack', $moves[$first + 1]->action, 'and attacked at once');
        $this->assertSame(2, $moves[$first + 1]->params['target']);
        $this->assertSame(1, count(array_filter($names, static fn(string $n): bool => $n === 'declare_war')), 'one declaration, though it attacks twice');
    }

    public function testItDoesNotDeclareWarWhenNoneIsRequiredOrItIsAtWarAlready(): void
    {
        $this->assertFalse(isset($this->played(self::config(), [], [], [self::rival(2)], 'raider')['declare_war']), 'the test ruleset needs no war');
        $config = self::config(['diplomacy' => ['require_war' => true, 'alliance_size' => 3]]);
        $at = $this->played($config, [], ['wars' => [['war_id' => 1, 'other_id' => 2, 'other' => 'Rival2', 'declared_by_me' => false, 'declared_at' => 1]]],
            [self::rival(2)], 'raider');
        $this->assertFalse(isset($at['declare_war']), 'a war the other side declared counts');
        $this->assertSame(2, $at['attack'][0]['target']);
        $flag = $this->played($config, [], [], [self::rival(2, ['war' => true])], 'raider');
        $this->assertFalse(isset($flag['declare_war']), 'so does the war flag of the target list');
        $this->assertTrue(isset($flag['attack']));
    }

    public function testItNeverDeclaresAWarOnARivalAlreadyAtWarWithIt(): void
    {
        $config = self::config(['diplomacy' => ['require_war' => true, 'alliance_size' => 3]]);
        // rival 2 (the stronger, which a hard player picks first) declared war on it; rival 3 is at peace
        $targets = [self::rival(2, ['score' => 105]), self::rival(3)];
        $theirs = ['wars' => [['war_id' => 1, 'other_id' => 2, 'other' => 'Rival2', 'declared_by_me' => false, 'declared_at' => 1]]];
        $moves = $this->decide($config, [], $theirs, $targets, 'raider');
        foreach ($moves as $m) {
            $this->assertFalse($m->action === 'declare_war' && $m->params['target'] === 2, 'no second war on the empire that declared one');
        }
        $this->assertSame(2, array_values(array_filter($moves, static fn(ComputerMove $m): bool => $m->action === 'attack'))[0]->params['target'],
            'it attacks the one it is at war with');
        // its own declaration counts the same, and so does the flag of the target list alone
        $mine = ['wars' => [['war_id' => 1, 'other_id' => 2, 'other' => 'Rival2', 'declared_by_me' => true, 'declared_at' => 1]]];
        $this->assertFalse(isset($this->played($config, [], $mine, [self::rival(2)], 'raider')['declare_war']));
        $this->assertFalse(isset($this->played($config, [], [], [self::rival(2, ['war' => true])], 'raider')['declare_war']));
    }

    public function testWarIsKeptToTheHintsAndTheWarLimit(): void
    {
        $war = ['require_war' => true, 'alliance_size' => 3];
        $never = $this->played(self::config(['diplomacy' => $war, 'computer' => ['actions' => ['declare_war' => ['never' => true]]]]), [], [],
            [self::rival(2)], 'raider');
        $this->assertFalse(isset($never['declare_war']) || isset($never['attack']), 'no declaration, so no attack on an empire it is not at war with');
        $limited = $this->played(self::config(['diplomacy' => $war + ['max_wars' => 1]]), [],
            ['wars' => [['war_id' => 1, 'other_id' => 3, 'other' => 'Rival3', 'declared_by_me' => true, 'declared_at' => 1]]],
            [self::rival(2), self::rival(3)], 'raider');
        $this->assertFalse(isset($limited['declare_war']), 'at its limit of wars it declares no more');
        $this->assertSame(3, $limited['attack'][0]['target'], 'and attacks the empire it is at war with');
    }

    // ------------------------------------------------------------------ ops

    public function testItCastsOpsWithTheUnitTheOpNames(): void
    {
        // the test ruleset's ops name their agents by unit key (`spy`, `mage`), whose roles are `agent` and `mage`
        $cast = $this->played(self::config(), ['units' => ['soldier' => 10, 'spy' => 5]], [], [self::rival(2)], 'raider')['cast'] ?? [];
        $this->assertTrue($cast !== [], 'it cast with its spies');
        $this->assertTrue(in_array($cast[0]['op'], ['scout', 'pilfer'], true), 'a covert op: ' . json_encode($cast));
        $this->assertSame(2, $cast[0]['target']);
        $bless = $this->played(self::config(), ['units' => ['soldier' => 10, 'mage' => 3]], [], [self::rival(2)], 'builder')['cast'] ?? [];
        $this->assertSame([['op' => 'bless']], $bless, 'a mage blesses its own realm');
        $none = $this->played(self::config(), ['units' => ['soldier' => 10]], [], [self::rival(2)], 'raider');
        $this->assertFalse(isset($none['cast']), 'with no spy and no mage there is nothing to cast with');
    }

    public function testAnAgentThatIsAJobIsReadToo(): void
    {
        $job = self::config(['ops' => ['watch' => ['family' => 'covert', 'agent' => 'miner', 'difficulty' => 1, 'target' => 'enemy', 'effect' => 'reveal']]]);
        $this->assertSame('watch', $this->played($job, ['workers' => ['miner' => 4]], [], [self::rival(2)], 'raider')['cast'][0]['op'], 'workers carry it out');
        $this->assertFalse(isset($this->played($job, ['workers' => []], [], [self::rival(2)], 'raider')['cast']));
    }

    public function testItTrainsTheAgentsItsOpsNeed(): void
    {
        $afford = ['units' => ['spy' => ['each' => ['gold' => 30], 'max' => 20, 'short' => []], 'mage' => ['each' => ['gold' => 100], 'max' => 10, 'short' => []]]];
        $trained = array_column($this->played(self::config(), [], ['afford' => $afford], [], 'raider')['train'] ?? [], 'unit');
        $this->assertTrue(in_array('spy', $trained, true) && in_array('mage', $trained, true), 'spies and mages: ' . json_encode($trained));
    }

    // ------------------------------------------------------------------ the world market

    /** @return array<string,mixed> */
    private static function prices(): array
    {
        return ['food' => ['stock' => 1000, 'max_stock' => 2000, 'buy' => 3, 'sell' => 1], 'ore' => ['stock' => 100, 'max_stock' => 100, 'buy' => 5, 'sell' => 0],
            'wood' => ['stock' => 500, 'max_stock' => 1000, 'buy' => 5, 'sell' => 2]];
    }

    public function testItBuysWhatItIsShortOfFromTheWorldMarket(): void
    {
        $goods = ['food' => ['each' => ['gold' => 3], 'max' => 900, 'short' => []], 'ore' => ['each' => ['gold' => 5], 'max' => 100, 'short' => []]];
        $buys = $this->played(self::config(), ['resources' => ['gold' => 1000, 'food' => 20, 'ore' => 0, 'wood' => 0]],
            ['market' => self::prices(), 'afford' => ['goods' => $goods]], [], 'trader')['market_buy'] ?? [];
        $by = array_column($buys, 'amount', 'resource');
        $this->assertTrue(($by['food'] ?? 0) > 0, 'it buys food it is about to run out of: ' . json_encode($buys));
        $this->assertTrue(($by['ore'] ?? 0) > 0 && $by['ore'] * 5 <= 1000, 'and the ore its temples cost, within its silver: ' . json_encode($buys));
        $this->assertFalse(isset($by['wood']), 'nothing the market has but that no building or upkeep needs');
        $this->assertFalse(isset($this->played(self::config(['computer' => ['actions' => ['market_buy' => ['never' => true]]]]),
            ['resources' => ['gold' => 1000, 'food' => 20]], ['market' => self::prices(), 'afford' => ['goods' => $goods]], [], 'trader')['market_buy']), 'never');
    }

    public function testItSellsASurplusOfEveryGoodTheMarketTakesAndNeverBelowWhatItKeeps(): void
    {
        $rich = ['resources' => ['gold' => 1000, 'food' => 30000, 'ore' => 5000, 'wood' => 4000]];
        $sells = array_column($this->played(self::config(), $rich, ['market' => self::prices()], [], 'trader')['market_sell'] ?? [], 'amount', 'resource');
        $this->assertTrue(isset($sells['food']) && isset($sells['wood']), 'food and wood, each sold: ' . json_encode($sells));
        $this->assertFalse(isset($sells['ore']), 'the market does not buy ore');
        $this->assertTrue($sells['food'] <= 1000, 'no more than the market takes (room for 1000)');
        $this->assertTrue(4000 - $sells['wood'] >= 400, 'it keeps what it means to hold');
        $poor = $this->played(self::config(), ['resources' => ['gold' => 1000, 'food' => 600, 'wood' => 500]], ['market' => self::prices()], [], 'trader');
        $this->assertFalse(isset($poor['market_sell']), 'no surplus, nothing sold');
        $never = $this->played(self::config(['computer' => ['actions' => ['market_sell' => ['never' => true]]]]), $rich, ['market' => self::prices()], [], 'trader');
        $this->assertFalse(isset($never['market_sell']), 'never');
    }

    // ------------------------------------------------------------------ tax and settings

    public function testTheTaxRateMovesTowardItsTarget(): void
    {
        $rate = fn(array $config, array $empire = []): ?int => $this->played($config, $empire)['tax'][0]['rate'] ?? null;
        $this->assertSame(null, $rate(self::config()), 'calm people and silver in hand: the usual rate stays');
        $this->assertSame(10, $rate(self::config(), ['unrest' => 'angry']), 'unhappy people get a lower rate, a step at a time');
        $this->assertSame(30, $rate(self::config(), ['resources' => ['gold' => 0, 'food' => 500]]), 'silver running short raises it');
        $this->assertSame(30, $rate(self::config(['computer' => ['tax' => 40]])), 'the ruleset names its own: a step toward 40');
        $this->assertSame(null, $rate(self::config(['computer' => ['tax' => 20]])), 'there already');
        $this->assertSame(null, $rate(self::config(['computer' => ['tax' => 40, 'actions' => ['tax_rate' => ['never' => true]]]])), 'never');
        $this->assertSame(30, $rate(self::config(['computer' => ['tax' => 40, 'actions' => ['tax_rate' => ['weight' => 1]]]])), 'a low weight only makes it rarer');
    }

    public function testAWeightScalesHowOftenAMoveIsPlayed(): void
    {
        $angry = ['unrest' => 'angry'];
        $mid = new MidDice();   // a chance of one half is not enough, a larger one is
        $this->assertFalse(isset($this->played(self::config(), $angry, [], [], 'builder', 0, $mid)['tax']), 'weight 5: a chance of a half');
        $this->assertTrue(isset($this->played(self::config(['computer' => ['actions' => ['tax_rate' => ['weight' => 10]]]]), $angry, [], [], 'builder', 0, $mid)['tax']),
            'weight 10: twice that');
    }

    /** @return array<string,mixed> */
    private static function withSettings(array $computer = []): array
    {
        return self::config(['computer' => $computer, 'empire_settings' => [
            'drill' => ['kind' => 'shares', 'targets' => ['soldier'], 'rest' => 'gold', 'start' => ['soldier' => 100]],
            'calling' => ['kind' => 'choice', 'options' => ['warlike' => ['modifiers' => ['attack' => 1.1]], 'pious' => ['modifiers' => ['growth' => 1.1]]]],
            'levy' => ['kind' => 'rate', 'min' => 0, 'max' => 30, 'start' => 10],
        ]]);
    }

    public function testItSetsItsSettingsAsAPlayerWould(): void
    {
        $sets = fn(array $config, string $personality, array $settings = []): array => array_column(
            $this->played($config, ['settings' => $settings], [], [], $personality)['set_setting'] ?? [], 'value', 'setting');
        $builder = $sets(self::withSettings(), 'builder', ['drill' => ['soldier' => 100], 'calling' => null]);
        $this->assertSame(['soldier' => 15], $builder['drill'], 'a builder keeps few of its soldiers');
        $this->assertSame('pious', $builder['calling'], 'and takes the calling that suits it');
        $this->assertSame('warlike', $sets(self::withSettings(), 'raider', ['drill' => ['soldier' => 90]])['calling'], 'a raider the other');
        $this->assertFalse(isset($sets(self::withSettings(), 'raider', ['drill' => ['soldier' => 90], 'calling' => 'pious'])['drill']), 'a share close to the aim is left');
        $this->assertFalse(isset($sets(self::withSettings(), 'builder', ['drill' => ['soldier' => 15], 'calling' => 'pious'])['calling']), 'a choice is made once');
        $this->assertFalse(isset($builder['levy']), 'a rate has no aim of the strategy\'s own');
        $declared = $sets(self::withSettings(['settings' => ['levy' => 12, 'drill' => ['soldier' => 40], 'calling' => 'warlike']]), 'builder',
            ['drill' => ['soldier' => 100], 'calling' => 'warlike']);
        $this->assertSame(['drill' => ['soldier' => 40], 'levy' => 12], array_intersect_key($declared, ['levy' => 1, 'drill' => 1]), 'the ruleset names what to set');
        $none = $this->played(self::withSettings(['actions' => ['set_setting' => ['never' => true]]]), ['settings' => ['drill' => ['soldier' => 100]]]);
        $this->assertFalse(isset($none['set_setting']), 'never');
    }

    // ------------------------------------------------------------------ land, buildings, people

    public function testItSettlesUnsettledAcres(): void
    {
        $settle = $this->played(self::config(), ['unsettled_land' => 8])['settle'][0]['land'] ?? [];
        $this->assertSame(8, array_sum($settle), 'all of them');
        $this->assertSame([], array_diff(array_keys($settle), ['plains', 'hills']), 'on land types of the ruleset');
        $big = $this->played(self::config(), ['unsettled_land' => 20])['settle'][0]['land'];
        $this->assertSame(20, array_sum($big));
        $this->assertTrue(count($big) === 2, 'a large lot is split between two types');
        $this->assertFalse(isset($this->played(self::config(), ['unsettled_land' => 0])['settle']), 'nothing to settle');
        $this->assertFalse(isset($this->played(self::config(['computer' => ['actions' => ['settle' => ['never' => true]]]]), ['unsettled_land' => 8])['settle']));
    }

    public function testItPullsDownABuildingThatCostsMoreThanItGives(): void
    {
        $config = self::config(['buildings' => ['ruin' => ['cost' => ['gold' => 100], 'upkeep' => ['gold' => 20], 'start' => 0]] + self::config()['buildings']]);
        $moves = $this->played($config, ['buildings' => ['ruin' => 8, 'house' => 3]])['demolish'] ?? [];
        $this->assertSame([['building' => 'ruin', 'count' => 2]], $moves, 'a quarter of the ruins, none of the houses');
        $this->assertFalse(isset($this->played($config, ['buildings' => ['house' => 3]])['demolish']), 'a useful building stays');
        $this->assertFalse(isset($this->played($config, ['buildings' => ['ruin' => 8], 'free_land' => null], [], [], 'builder', 2)['demolish']), 'only on the first step of a session');
        $never = $this->played(array_replace($config, ['computer' => ['actions' => ['demolish' => ['never' => true]]]]), ['buildings' => ['ruin' => 8]]);
        $this->assertFalse(isset($never['demolish']), 'never');
    }

    public function testItPullsDownTheLeastUsefulBuildingToMakeRoomForABetterOne(): void
    {
        $config = self::config(['buildings' => [
            'shack' => ['cost' => ['gold' => 10], 'housing' => 1, 'acres' => 1, 'start' => 0],
            'mill' => ['cost' => ['gold' => 100], 'produces' => ['gold' => 30], 'acres' => 1, 'start' => 0],
        ] + self::config()['buildings']]);
        $full = ['buildings' => ['shack' => 40], 'free_land' => ['total' => 0, 'types' => []]];
        $afford = ['buildings' => ['mill' => ['each' => ['gold' => 100], 'max' => 0, 'short' => []], 'shack' => ['each' => ['gold' => 10], 'max' => 0, 'short' => []]]];
        $this->assertSame([['building' => 'shack', 'count' => 1]], $this->played($config, $full, ['afford' => $afford])['demolish'] ?? [], 'a shack goes for a mill');
        $room = ['buildings' => ['shack' => 40], 'free_land' => ['total' => 5, 'types' => []]];
        $this->assertFalse(isset($this->played($config, $room, ['afford' => $afford])['demolish']), 'with room to spare nothing is pulled down');
        $short = $afford;
        $short['buildings']['mill']['short'] = ['gold' => 50];
        $this->assertFalse(isset($this->played($config, $full, ['afford' => $short])['demolish']), 'nor when the better one is out of its means anyway');
    }

    public function testItPutsIdlePeopleToWorkAndLaysOffThoseItCannotUse(): void
    {
        $hire = $this->played(self::config(), ['idle' => 50])['hire'] ?? [];
        $this->assertSame([['job' => 'miner', 'count' => 37]], $hire, 'eight turns of wages from a third of its silver bound it');
        $this->assertFalse(isset($this->played(self::config(), ['idle' => 0])['hire']), 'nobody idle');
        $this->assertFalse(isset($this->played(self::config(['computer' => ['actions' => ['hire' => ['never' => true]]]]), ['idle' => 50])['hire']));
        $config = self::config(['jobs' => ['miner' => ['produces' => ['ore' => 2], 'wage' => ['gold' => 1]], 'sweeper' => ['produces' => [], 'wage' => ['gold' => 2]]]]);
        $fire = $this->played($config, ['workers' => ['miner' => 5, 'sweeper' => 10]])['fire'] ?? [];
        $this->assertSame([['job' => 'sweeper', 'count' => 2]], $fire, 'a job that makes nothing for its wage');
        $broke = $this->played(self::config(), ['workers' => ['miner' => 40], 'resources' => ['gold' => 5, 'food' => 500]])['fire'] ?? [];
        $this->assertSame([['job' => 'miner', 'count' => 10]], $broke, 'wages it cannot pay');
    }

    // ------------------------------------------------------------------ the bank

    /** @return array<string,mixed> */
    private static function banked(): array
    {
        return self::config(['bank' => [
            'accounts' => ['strongbox' => ['from' => 'gold', 'to' => 'deposits', 'fee' => 0.05]],
            'interest' => ['deposits' => ['rate' => 0.02, 'every' => 24, 'cap' => 200]],
            'holdings' => ['charter' => ['resource' => 'gold', 'term' => 3, 'rate' => 0.15]],
        ]]);
    }

    public function testItBanksSurplusSilverAndTakesItBackWhenShort(): void
    {
        $bank = ['holdings' => [], 'rates' => ['charter' => 0.15]];
        $rich = $this->played(self::banked(), ['resources' => ['gold' => 5000, 'food' => 500, 'deposits' => 0]], ['bank' => $bank]);
        $this->assertSame('strongbox', $rich['deposit'][0]['account'] ?? null, 'a surplus goes where interest pays');
        $this->assertTrue($rich['deposit'][0]['amount'] <= 10000 && $rich['deposit'][0]['amount'] >= 100);
        $this->assertSame('charter', $rich['invest'][0]['holding'] ?? null, 'and into a holding');
        $this->assertFalse(isset($this->played(self::banked(), ['resources' => ['gold' => 300, 'food' => 500]], ['bank' => $bank])['deposit']), 'no surplus, no deposit');
        $full = $this->played(self::banked(), ['resources' => ['gold' => 5000, 'food' => 500, 'deposits' => 10000]], ['bank' => $bank]);
        $this->assertFalse(isset($full['deposit']), 'the interest cap is reached: more would earn nothing');
        $open = $this->played(self::banked(), ['resources' => ['gold' => 5000, 'food' => 500]], ['bank' => ['holdings' => [['id' => 3, 'holding' => 'charter',
            'resource' => 'gold', 'amount' => 400, 'rate' => 0.15, 'started_at' => 1, 'due_at' => 2_000_000_000]], 'rates' => ['charter' => 0.15]]]);
        $this->assertFalse(isset($open['invest']), 'one holding of a kind at a time');
        $due = $this->played(self::banked(), ['resources' => ['gold' => 100, 'food' => 500]], ['bank' => ['holdings' => [['id' => 3, 'holding' => 'charter',
            'resource' => 'gold', 'amount' => 400, 'rate' => 0.15, 'started_at' => 1, 'due_at' => 1_700_000_000]], 'rates' => []]]);
        $this->assertSame([['holding' => 3]], $due['cash_in'] ?? [], 'a holding past its term is cashed in');
        $short = $this->played(self::banked(), ['resources' => ['gold' => 10, 'food' => 500, 'deposits' => 600]], ['bank' => $bank]);
        $this->assertSame('strongbox', $short['withdraw'][0]['account'] ?? null, 'short of silver it draws on its savings');
        $this->assertTrue($short['withdraw'][0]['amount'] <= 600);
        $no = $this->played(self::config(['bank' => self::banked()['bank'], 'computer' => ['actions' => ['deposit' => ['never' => true], 'invest' => ['never' => true],
            'withdraw' => ['never' => true], 'cash_in' => ['never' => true]]]]), ['resources' => ['gold' => 5000, 'food' => 500, 'deposits' => 600]], ['bank' => $bank]);
        $this->assertSame([], array_values(array_intersect(array_keys($no), ['deposit', 'invest', 'withdraw', 'cash_in'])), 'never');
    }

    // ------------------------------------------------------------------ deals and alliances

    public function testItAnswersTradeDeals(): void
    {
        $deal = static fn(array $gives, array $wants): array => ['deals' => [['deal_id' => 5, 'from_id' => 9, 'to_id' => 1, 'other' => 'Rival9',
            'mine' => false, 'gives' => $gives, 'wants' => $wants, 'expires_at' => 2_000_000_000]]];
        $this->assertSame([['deal' => 5]], $this->played(self::config(), [], $deal(['food' => 100], ['gold' => 50]))['accept_deal'] ?? [], 'a fair deal is taken');
        $this->assertSame([['deal' => 5]], $this->played(self::config(), [], $deal(['gold' => 10], ['food' => 100]))['decline_deal'] ?? [], 'a bad one is not');
        $this->assertSame([['deal' => 5]], $this->played(self::config(), [], $deal(['food' => 100], ['gold' => 5000]))['decline_deal'] ?? [], 'nor one it cannot pay');
        $never = $this->played(self::config(['computer' => ['actions' => ['accept_deal' => ['never' => true]]]]), [], $deal(['food' => 100], ['gold' => 50]));
        $this->assertFalse(isset($never['accept_deal']), 'never');
        $this->assertSame([['deal' => 5]], $never['decline_deal'] ?? [], 'it turns the offer down');
        $carry = self::config(['trade' => ['fee' => 0.1, 'listing_hours' => 24, 'max_listings' => 3, 'deal_hours' => 12, 'max_deals' => 2, 'transport' => ['soldier' => 5]]]);
        $this->assertSame([['deal' => 5]], $this->played($carry, [], $deal(['food' => 100], ['gold' => 80]))['decline_deal'] ?? [], 'it must be able to carry what it sends (50)');
        $this->assertSame([['deal' => 5]], $this->played($carry, [], $deal(['food' => 100], ['gold' => 40]))['accept_deal'] ?? [], 'it can carry 40');
    }

    public function testItOffersADealToAFriendOfWhatItHasTooMuchOf(): void
    {
        $friend = self::rival(7, ['friend' => true]);
        $surplus = ['resources' => ['gold' => 1000, 'food' => 30000, 'wood' => 0]];
        $offer = $this->played(self::config(), $surplus, ['market' => self::prices()], [self::rival(2), $friend], 'trader')['offer_deal'][0] ?? null;
        $this->assertTrue($offer !== null, 'it offered a deal');
        $this->assertSame(7, $offer['target'], 'to a friend, not to a rival');
        $this->assertSame(['food'], array_keys($offer['gives']));
        $this->assertTrue($offer['gives']['food'] > 0 && $offer['gives']['food'] <= 30000);
        $this->assertTrue(count($offer['wants']) === 1 && !isset($offer['wants']['food']), 'for something else, what it is short of or silver');
        $this->assertFalse(isset($this->played(self::config(), $surplus, ['market' => self::prices()], [self::rival(2)], 'trader')['offer_deal']), 'with no friend there is no one to offer');
        $full = ['deals' => [['deal_id' => 1, 'from_id' => 1, 'to_id' => 7, 'other' => 'F', 'mine' => true, 'gives' => ['food' => 1], 'wants' => ['gold' => 1], 'expires_at' => 1],
            ['deal_id' => 2, 'from_id' => 1, 'to_id' => 7, 'other' => 'F', 'mine' => true, 'gives' => ['food' => 1], 'wants' => ['gold' => 1], 'expires_at' => 1]],
            'market' => self::prices()];
        $this->assertFalse(isset($this->played(self::config(), $surplus, $full, [$friend], 'trader')['offer_deal']), 'at its limit of open deals');
        $never = $this->played(self::config(['computer' => ['actions' => ['offer_deal' => ['never' => true]]]]), $surplus, ['market' => self::prices()], [$friend], 'trader');
        $this->assertFalse(isset($never['offer_deal']), 'never');
    }

    public function testItAnswersAndFoundsAlliances(): void
    {
        $invite = ['invitations' => [['alliance_id' => 4, 'name' => 'The Axis', 'tag' => 'AX', 'invited_at' => 1], ['alliance_id' => 5, 'name' => 'Other', 'tag' => 'OT', 'invited_at' => 2]]];
        $answered = $this->played(self::config(), [], $invite);
        $this->assertSame([['alliance' => 4]], $answered['join_alliance'] ?? [], 'it joins the first');
        $this->assertSame([['alliance' => 5]], $answered['decline_invite'] ?? [], 'and turns the other down');
        $never = $this->played(self::config(['computer' => ['actions' => ['join_alliance' => ['never' => true]]]]), [], $invite);
        $this->assertFalse(isset($never['join_alliance']));
        $this->assertSame(2, count($never['decline_invite'] ?? []), 'it turns both down');
        $found = $this->played(self::config(), ['name' => 'Northreach'])['create_alliance'][0] ?? null;
        $this->assertTrue($found !== null && str_ends_with($found['name'], ' League') && str_starts_with($found['tag'], 'NOR'), json_encode($found));
        $this->assertTrue(preg_match(\RealmForge\Engine\AllianceService::NAME_PATTERN, $found['name']) === 1
            && preg_match(\RealmForge\Engine\AllianceService::TAG_PATTERN, $found['tag']) === 1, 'a name and a tag the game takes');
        $mine = ['alliance' => ['alliance_id' => 9, 'round_id' => 1, 'name' => 'Mine', 'tag' => 'MN', 'leader_id' => 1]];
        $this->assertFalse(isset($this->played(self::config(), [], $mine)['create_alliance']), 'one alliance is enough');
        $asks = $this->played(self::config(), [], $mine, [self::rival(2), self::rival(3, ['friend' => true])])['invite'] ?? [];
        $this->assertSame([['empire' => 3]], $asks, 'its leader asks a friend in');
        $member = ['alliance' => ['alliance_id' => 9, 'round_id' => 1, 'name' => 'Mine', 'tag' => 'MN', 'leader_id' => 77]];
        $this->assertFalse(isset($this->played(self::config(), [], $member, [self::rival(3, ['friend' => true])])['invite']), 'a member is not its leader');
        $off = self::config(['diplomacy' => ['require_war' => false, 'alliances' => false]]);
        $this->assertFalse(isset($this->played($off, [], $invite)['join_alliance']), 'alliances switched off');
    }

    // ------------------------------------------------------------------ nations (#228)

    /** @return array<string,mixed> */
    private static function nationsConfig(array $nations = [], array $changes = []): array
    {
        return self::config(['diplomacy' => ['require_war' => false, 'alliance_size' => 3,
            'nations' => $nations + ['enabled' => true, 'election' => 'vote']]] + $changes);
    }

    /** @return array<string,mixed> the view of a member of an alliance led by empire 77, in an election */
    private static function election(array $election = [], int $leader = 77): array
    {
        return ['alliance' => ['alliance_id' => 9, 'round_id' => 1, 'name' => 'Mine', 'tag' => 'MN', 'leader_id' => $leader],
            'members' => [['empire_id' => 77, 'name' => 'Old', 'score' => 50, 'joined_at' => 1], ['empire_id' => 5, 'name' => 'Strong', 'score' => 300, 'joined_at' => 2],
                ['empire_id' => 1, 'name' => 'Mine', 'score' => 100, 'joined_at' => 3]],
            'nation' => ['enabled' => true, 'voting' => true, 'title' => 'leader', 'leader_id' => $leader, 'leader_since' => 1, 'term_ends' => null,
                'motions' => null, 'election' => $election + ['election_id' => 4, 'kind' => 'term', 'opened_at' => 1, 'closes_at' => 99,
                    'candidates' => [['empire_id' => 77, 'name' => 'Old', 'votes' => 0], ['empire_id' => 5, 'name' => 'Strong', 'votes' => 0]],
                    'voted' => 0, 'members' => 3, 'my_vote' => null, 'standing' => false]]];
    }

    public function testItVotesInItsAlliancesElectionByItsPersonality(): void
    {
        $never = ['computer' => ['actions' => ['stand_for_leader' => ['never' => true]]]];
        $vote = fn(string $who, array $view = [], array $config = []) => $this->played(self::nationsConfig([], $never + $config), [], $view + self::election(), [], $who)['vote_leader'] ?? [];
        $this->assertSame([['empire' => 77]], $vote('builder'), 'a loyal one keeps its leader, who stands');
        $this->assertSame([['empire' => 77]], $vote('turtle'));
        $this->assertSame([['empire' => 5]], $vote('raider'), 'one that stands for nothing backs the strongest');
        $this->assertSame([], $vote('builder', self::election(['my_vote' => 5])), 'it votes once');
        $this->assertSame([['empire' => 5]], $vote('builder', self::election(['candidates' => [['empire_id' => 5, 'name' => 'Strong', 'votes' => 1]]])),
            'the strongest when the leader does not stand');
        $this->assertSame([], $vote('builder', self::election(['candidates' => []])), 'no one to vote for');
        $this->assertSame([], $this->played(self::nationsConfig(['election' => 'founder']), [], self::election(), [], 'builder')['vote_leader'] ?? [], 'a founder rule has no vote');
        $this->assertSame([], $this->played(self::config(), [], self::election(), [], 'builder')['vote_leader'] ?? [], 'nor a game without nations');
        $off = $this->played(self::nationsConfig([], ['computer' => ['actions' => ['vote_leader' => ['never' => true]]]]), [], self::election(), [], 'builder');
        $this->assertFalse(isset($off['vote_leader']), 'a ruleset may rule it out');
    }

    public function testItStandsNowAndThenAndAPlayerForItselfVotesForItself(): void
    {
        $played = $this->played(self::nationsConfig(), [], self::election(), [], 'raider');
        $this->assertSame([[]], $played['stand_for_leader'] ?? [], 'it stands');
        $this->assertSame([['empire' => 1]], $played['vote_leader'] ?? [], 'and a raider votes for itself');
        $standing = $this->played(self::nationsConfig(), [], self::election(['standing' => true]), [], 'raider');
        $this->assertFalse(isset($standing['stand_for_leader']), 'it stands once');
        $this->assertSame([['empire' => 1]], $standing['vote_leader'] ?? [], 'a raider already standing votes for itself');
        $kept = $this->played(self::nationsConfig(), [], self::election(), [], 'builder');
        $this->assertSame([['empire' => 77]], $kept['vote_leader'] ?? [], 'a builder who stands still backs the leader');
        $dice = new class implements Random {
            public function between(float $min, float $max): float { return $max; }
        };
        $this->assertFalse(isset($this->played(self::nationsConfig(), [], self::election(), [], 'raider', 0, $dice)['stand_for_leader']), 'only now and then');
    }

    public function testAsLeaderItAnswersOffersAndDealsWithOtherAlliances(): void
    {
        $mine = ['alliance' => ['alliance_id' => 9, 'round_id' => 1, 'name' => 'Mine', 'tag' => 'MN', 'leader_id' => 1], 'nation' => null,
            'alliances' => [['alliance_id' => 9, 'name' => 'Mine', 'tag' => 'MN', 'members' => 2, 'score' => 1], ['alliance_id' => 20, 'name' => 'Other', 'tag' => 'OT', 'members' => 2, 'score' => 1]],
            'alliance_relations' => [['relation_id' => 3, 'kind' => 'treaty', 'type' => 'peace', 'other_id' => 30, 'other' => 'Third', 'other_tag' => 'TH',
                'proposed_by_me' => false, 'status' => 'pending', 'proposed_at' => 1, 'started_at' => null, 'binding_until' => null]]];
        $played = $this->played(self::nationsConfig(), [], $mine, [], 'builder');
        $this->assertSame([['relation' => 3]], $played['accept_alliance_treaty'] ?? [], 'it signs a peace offered to its alliance');
        $this->assertSame([['alliance' => 20, 'type' => 'peace']], $played['propose_alliance_treaty'] ?? [], 'and offers one to the one it has no dealings with');
        $this->assertFalse(isset($played['declare_alliance_war']));
        $war = $this->played(self::nationsConfig(), [], $mine, [], 'raider');
        $this->assertSame([['alliance' => 20]], $war['declare_alliance_war'] ?? [], 'a fighter declares war instead');
        $this->assertFalse(isset($war['propose_alliance_treaty']));
        $never = $this->played(self::nationsConfig([], ['computer' => ['actions' => ['accept_alliance_treaty' => ['never' => true], 'propose_alliance_treaty' => ['never' => true],
            'declare_alliance_war' => ['never' => true]]]]), [], $mine, [], 'builder');
        $this->assertSame([['relation' => 3]], $never['decline_alliance_treaty'] ?? [], 'ruled out, it declines the offer');
        $this->assertFalse(isset($never['accept_alliance_treaty']) || isset($never['propose_alliance_treaty']));
        $member = ['alliance' => $mine['alliance'] + [], 'alliance_relations' => $mine['alliance_relations'], 'alliances' => $mine['alliances']];
        $member['alliance']['leader_id'] = 77;
        $this->assertSame([], array_intersect_key($this->played(self::nationsConfig(), [], $member, [], 'builder'),
            ['accept_alliance_treaty' => 1, 'propose_alliance_treaty' => 1, 'decline_alliance_treaty' => 1, 'declare_alliance_war' => 1]), 'only its leader deals');
        $offGame = $this->played(self::config(), [], $mine, [], 'raider');
        $this->assertFalse(isset($offGame['declare_alliance_war']) || isset($offGame['accept_alliance_treaty']), 'a game without nations');
    }

    public function testWhereAlliancesHaveRelationsItHitsTheEnemiesOfItsAllianceFirst(): void
    {
        $targets = [self::rival(2, ['score' => 110]), self::rival(3, ['score' => 90, 'war' => true]), self::rival(4, ['score' => 105, 'friend' => true])];
        $plain = $this->played(self::config(), [], [], $targets, 'raider')['attack'][0]['target'] ?? null;
        $this->assertSame(2, $plain, 'the strongest it may beat, as ever');
        $this->assertSame(3, $this->played(self::nationsConfig(), [], [], $targets, 'raider')['attack'][0]['target'] ?? null,
            'with nations, the empire at war with its alliance comes first');
        $quiet = $this->played(self::nationsConfig(['relations' => false]), [], [], $targets, 'raider')['attack'][0]['target'] ?? null;
        $this->assertSame(2, $quiet, 'without relations between alliances there is no such war');
        $moves = $this->decide(self::nationsConfig(), [], [], $targets, 'raider');
        foreach ($moves as $m) {
            $this->assertFalse(in_array($m->params['target'] ?? 0, [4], true), 'never an ally or a treaty partner');
        }
    }

    // ------------------------------------------------------------------ what it sees, and the schema

    public function testTheContextCarriesTheRulesetsOwnStateOfTheEmpire(): void
    {
        $c = new ComputerContext(1, 'builder', 'normal', [], [], 1, 0, 0, [], new LowestDice(), static fn(): array => [], ['street' => 'main']);
        $this->assertSame(['street' => 'main'], $c->extra);
        $this->assertSame([], (new ComputerContext(1, 'builder', 'normal', [], [], 1, 0, 0, [], new LowestDice(), static fn(): array => []))->extra, 'none by default');
    }

    public function testTheSchemaChecksTheNewComputerKeysAndHints(): void
    {

        $good = ['tax' => 25, 'settings' => ['levy' => 12, 'calling' => 'pious', 'drill' => ['soldier' => 50]],
            'actions' => ['declare_war' => ['never' => true], 'market_sell' => ['weight' => 2], 'tax_rate' => ['weight' => 7], 'join_alliance' => ['weight' => 0]]];
        $c = self::withSettings($good);
        $this->assertSame([], (new RulesetSchema())->validate($c), 'a good section');
        $this->assertSame(25, (new ConfigRuleset($c))->computer()['tax']);
        $this->assertSame(['levy' => 12, 'calling' => 'pious', 'drill' => ['soldier' => 50]], (new ConfigRuleset($c))->computer()['settings']);
        $this->assertSame([null, []], [(new ConfigRuleset(self::config()))->computer()['tax'], (new ConfigRuleset(self::config())) ->computer()['settings']], 'none by default');
        foreach ([
            ['tax' => 99], ['tax' => 'high'], ['settings' => ['nope' => 1]], ['settings' => ['levy' => 99]], ['settings' => ['calling' => 'nope']],
            ['settings' => ['drill' => ['archer' => 10]]], ['settings' => ['drill' => ['soldier' => 120]]], ['settings' => [1, 2]],
            ['actions' => ['bogus' => ['never' => true]]], ['actions' => ['declare_war' => ['target' => 'rival']]], ['actions' => ['tax_rate' => ['weight' => 11]]],
        ] as $bad) {
            $found = (new RulesetSchema())->validate(array_replace(self::withSettings(), ['computer' => $bad]));
            $this->assertTrue($found !== [], 'refused: ' . json_encode($bad));
        }
    }

    // ------------------------------------------------------------------ the tax follows the ruleset's own limits (#225)

    public function testTheDefaultTaxStaysBelowTheRulesetsRiotLevel(): void
    {
        $short = ['resources' => ['gold' => 0, 'food' => 500]];
        $rate = function (array $empire) use ($short): ?int {
            return $this->played(self::config(), $empire + $short)['tax'][0]['rate'] ?? null;
        };
        $this->make = static fn(array $c): ConfigRuleset => new TaxyRuleset($c, riotAbove: 30);   // default 20, up to 50: riots above 30
        $this->assertSame(30, $rate(['tax_rate' => 20]), 'silver is short: it raises the tax, but only to where the riots start');
        $this->assertSame(null, $rate(['tax_rate' => 30]), 'and no further, so it does not climb into riots and cut back again');
        $this->assertSame(40, $rate(['tax_rate' => 50]), 'a rate above is brought back down, a step at a time');
        $this->make = static fn(array $c): ConfigRuleset => new TaxyRuleset($c, riotAbove: 15);   // riots start below the usual rate
        $this->assertSame(15, $rate(['tax_rate' => 20]), 'where even the usual rate riots, it aims below it');
        $this->make = null;
        $this->assertSame(30, $rate(['tax_rate' => 20]), 'a ruleset with no riots and no drag: the old step up');
    }

    public function testTheDefaultTaxDoesNotRaiseIntoSlowerGrowth(): void
    {
        $short = ['resources' => ['gold' => 0, 'food' => 500]];
        $this->make = static fn(array $c): ConfigRuleset => new TaxyRuleset($c, dragAbove: 20);   // growth halves above the usual rate
        $played = $this->played(self::config(), ['tax_rate' => 20] + $short);
        $this->assertFalse(isset($played['tax']), 'short of silver, it keeps the rate where the people still grow');
        $this->make = static fn(array $c): ConfigRuleset => new TaxyRuleset($c, dragAbove: 25);
        $this->assertSame(25, $this->played(self::config(), ['tax_rate' => 20] + $short)['tax'][0]['rate'], 'up to where the drag starts');
        $this->make = null;
    }

    public function testTheRulesetsOwnTaxIsNotSecondGuessed(): void
    {
        $this->make = static fn(array $c): ConfigRuleset => new TaxyRuleset($c, riotAbove: 30);
        $this->assertSame(40, $this->played(self::config(['computer' => ['tax' => 50]]), ['tax_rate' => 30])['tax'][0]['rate'], 'a declared tax is followed');
        $this->make = null;
    }

    // ------------------------------------------------------------------ shares

    /** @return array<string,mixed> */
    private static function foundry(array $targets = ['infantry', 'jet', 'turret', 'tank'], array $start = []): array
    {
        $units = [];
        foreach (['infantry', 'jet', 'turret', 'tank'] as $u) {
            $units[$u] = ['cost' => ['gold' => 50], 'attack' => 2, 'defence' => 1];
        }
        $config = self::config(['units' => $units + (require __DIR__ . '/../rulesets/test.php')['units'],
            'empire_settings' => ['foundry_mix' => ['kind' => 'shares', 'targets' => $targets, 'rest' => 'gold', 'start' => $start]]]);
        return $config;
    }

    public function testSharesAreWholePercentsThatTheGameAccepts(): void
    {
        $mix = static function (array $played): array {
            return $played['set_setting'][0]['value'] ?? [];
        };
        foreach (['builder', 'raider', 'trader', 'turtle'] as $personality) {
            $empire = ['settings' => ['foundry_mix' => ['infantry' => 15, 'jet' => 15, 'turret' => 15, 'tank' => 15]]];
            $value = $mix($this->played(self::foundry(start: ['infantry' => 15, 'jet' => 15, 'turret' => 15, 'tank' => 15]), $empire, [], [], $personality));
            $this->assertTrue(array_sum($value) <= 100, "$personality: at most 100 in all: " . json_encode($value));
            foreach ($value as $target => $percent) {
                $this->assertTrue(is_int($percent) && $percent > 0 && $percent <= 100, "$personality: $target is a whole percent from 1 to 100: " . json_encode($value));
            }
        }
        $raider = $mix($this->played(self::foundry(), ['settings' => ['foundry_mix' => []]], [], [], 'raider'));
        $this->assertSame(['infantry', 'jet', 'turret', 'tank'], array_keys($raider), 'a raider puts every kind of troop in');
        $this->assertSame(100, array_sum($raider), 'and shares the whole of it');
        $this->assertTrue(max($raider) - min($raider) <= 1, 'in equal parts but for the rounding');
    }

    public function testSharesKeepWhatAreNotTroopsAndLeaveTheRoomThatIsLeft(): void
    {
        $config = self::foundry(['food', 'infantry', 'jet'], ['food' => 30]);
        $config['resources']['food']['start'] = 500;
        $value = $this->played($config, ['settings' => ['foundry_mix' => ['food' => 30]]], [], [], 'raider')['set_setting'][0]['value'] ?? [];
        $this->assertSame(30, $value['food'] ?? null, 'the share of food stays');
        $this->assertTrue(array_sum($value) <= 100 && min($value) > 0, 'and the troops fit in what is left: ' . json_encode($value));
    }}

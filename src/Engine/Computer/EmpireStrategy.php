<?php

declare(strict_types=1);

namespace RealmForge\Engine\Computer;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Core\ComputerStrategy;
use RealmForge\Engine\DayClock;
use RealmForge\Core\Random;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\TickContext;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * The empire family's own computer strategy (docs/CORE_SPEC.md#computer-players). It reads whatever ruleset it is given (its
 * resources, buildings, units, land types, focus actions, ops, treaties, attack types and markets), looks at what the player has
 * and what the game says it can afford (the `afford` part of the state), and names moves. It plays nothing itself: the service
 * plays each move through the game's own actions, and a refused move is simply not made again in the session.
 *
 * A personality sets what it cares about (weights for each activity); a difficulty sets how often it makes the sensible choice
 * rather than a random one and how much of its stores it risks. A ruleset may tune both (`computer`), hint at single actions
 * (`computer.actions`: a weight, whom an action that needs a target may go to, and actions never to play), or replace the whole class.
 *
 * An activity is one of: build (construction), land (the land market), army (training units), market (the world market),
 * ops (covert ops and spells), attack (battles and raids) and diplomacy (treaties and offers).
 *
 * It plays what a regular player has: it declares war where the ruleset wants a war before an attack, casts ops with the unit (or job)
 * the op names as its agent, buys and sells every good the world market trades by what it holds against what it spends, sets its tax
 * rate and its settings, settles and pulls down land and buildings, puts idle people to work, banks surplus silver, answers and offers
 * trade deals and joins and founds alliances. Each of these may be ruled out or scaled by a `computer.actions` hint (MOVES). A move
 * that would end the round is never played: the game refuses it (ComputerHost::computerPlay()).
 */
final class EmpireStrategy implements ComputerStrategy
{
    public const ACTIVITIES = ['build', 'land', 'army', 'market', 'ops', 'attack', 'diplomacy'];

    /**
     * The engine's own actions a `computer.actions` hint may name besides the ruleset's focus and own actions (`never`, or a `weight` from
     * 0 to 10 that scales how readily it is played; 5 is as the strategy would). The hint for the `tax` action is `tax_rate`, since a
     * ruleset may have a focus action called `tax`; `create_alliance` also covers `invite`, `join_alliance` also `decline_invite`, `accept_deal` also `decline_deal` and
     * `accept_alliance_treaty` also `decline_alliance_treaty`.
     */
    public const MOVES = ['declare_war', 'market_buy', 'market_sell', 'tax_rate', 'set_setting', 'settle', 'demolish', 'hire', 'fire',
        'deposit', 'withdraw', 'invest', 'cash_in', 'offer_deal', 'accept_deal', 'create_alliance', 'join_alliance', 'stand_for_leader', 'vote_leader', 'declare_alliance_war',
        'propose_alliance_treaty', 'accept_alliance_treaty', 'open_group_attack', 'join_group_attack', 'launch_group_attack'];

    /** Whom an action that needs a target may be played on (`computer.actions.<action>.target`). */
    public const TARGETS = ['rival', 'ally', 'any'];

    /** @var array<string,array<string,int>> what each personality cares about, 0 to 10 */
    public const WEIGHTS = [
        'builder' => ['build' => 5, 'land' => 3, 'army' => 1, 'market' => 2, 'ops' => 1, 'attack' => 0, 'diplomacy' => 3],
        'raider' => ['build' => 2, 'land' => 2, 'army' => 5, 'market' => 1, 'ops' => 3, 'attack' => 5, 'diplomacy' => 0],
        'trader' => ['build' => 3, 'land' => 2, 'army' => 1, 'market' => 5, 'ops' => 1, 'attack' => 1, 'diplomacy' => 4],
        'turtle' => ['build' => 4, 'land' => 2, 'army' => 4, 'market' => 2, 'ops' => 1, 'attack' => 0, 'diplomacy' => 4],
    ];

    /** How often a difficulty takes the best choice rather than any allowed one. */
    public const SKILL = ['easy' => 0.5, 'normal' => 0.8, 'hard' => 0.95];

    /** How much of its stores a difficulty is willing to spend in one go, against a normal player's 0.7. */
    private const THRIFT = ['easy' => 0.5, 'normal' => 0.7, 'hard' => 0.85];

    /** A session plays its turn budget in about this many slices, so building and buying come between them. */
    private const SLICES = 3;

    /**
     * The actions a language model may call for an empire (the optional driver), the ones this strategy plays itself: what each does and
     * the parameters it must give. Gifts, aid, deals, messages, alliances (but the vote for a leader) and abdication are not here.
     * @var array<string,array{description:string, required:list<string>}>
     */
    public const LLM_ACTIONS = [
        'turns' => ['description' => 'Spend turns: `times` turns of the plain turn, or of the focus action named in `action` (leave it out for the plain turn).', 'required' => ['times']],
        'build' => ['description' => 'Start building `count` of the building `building` (its key from the state).', 'required' => ['building', 'count']],
        'buy_land' => ['description' => 'Buy `acres` of the land type `land_type`.', 'required' => ['land_type', 'acres']],
        'train' => ['description' => 'Train `count` of the unit `unit`.', 'required' => ['unit', 'count']],
        'market_buy' => ['description' => 'Buy `amount` of `resource` on the world market.', 'required' => ['resource', 'amount']],
        'market_sell' => ['description' => 'Sell `amount` of `resource` on the world market.', 'required' => ['resource', 'amount']],
        'pay_debt' => ['description' => 'Pay `amount` of what you owe in `resource`.', 'required' => ['resource', 'amount']],
        'auto_pay' => ['description' => 'Set `on` to 1 so debts are paid automatically, or 0 to stop.', 'required' => ['on']],
        'accept_offer' => ['description' => 'Take the open offer with the id `offer`.', 'required' => ['offer']],
        'learn_group' => ['description' => 'Learn the group of ops or spells `group`.', 'required' => ['group']],
        'cast' => ['description' => 'Cast the op or spell `op`; give `target` (an empire id) when it needs one.', 'required' => ['op']],
        'attack' => ['description' => 'Attack the empire `target` with the attack type `type`, sending `units` (unit key => count).', 'required' => ['target', 'type', 'units']],
        'raid' => ['description' => 'Raid the raider camp `camp` with the attack type `type`, sending `units` (unit key => count).', 'required' => ['camp', 'type', 'units']],
        'act' => ['description' => 'Do the focus action `action` (a key from the state); give `target`, `item` or `amount` only when it asks for them.', 'required' => ['action']],
        'declare_war' => ['description' => 'Declare war on the empire `target` (some games let you attack only an empire you are at war with).', 'required' => ['target']],
        'tax' => ['description' => 'Set your tax rate to `rate` (a whole number within the range the state shows).', 'required' => ['rate']],
        'settle' => ['description' => 'Give your unsettled acres a land type: `land` maps land type => acres.', 'required' => ['land']],
        'demolish' => ['description' => 'Pull down `count` of the building `building`, for part of its cost back.', 'required' => ['building', 'count']],
        'hire' => ['description' => 'Put `count` idle people to work in the job `job`.', 'required' => ['job', 'count']],
        'fire' => ['description' => 'Send `count` workers of the job `job` back to the idle people.', 'required' => ['job', 'count']],
        'deposit' => ['description' => 'Put `amount` into the bank account `account` (see the bank in the state).', 'required' => ['account', 'amount']],
        'withdraw' => ['description' => 'Take `amount` out of the bank account `account`.', 'required' => ['account', 'amount']],
        'invest' => ['description' => 'Put `amount` into the bank holding `holding` for its term.', 'required' => ['holding', 'amount']],
        'cash_in' => ['description' => 'Cash in the bank holding with the id `holding` (its interest is paid once its term is over).', 'required' => ['holding']],
        'propose_treaty' => ['description' => 'Offer the empire `target` a treaty of the type `type`.', 'required' => ['target', 'type']],
        'accept_treaty' => ['description' => 'Accept the treaty with the id `treaty` that was offered to you.', 'required' => ['treaty']],
        'decline_treaty' => ['description' => 'Decline the treaty with the id `treaty` that was offered to you.', 'required' => ['treaty']],
        'stand_for_leader' => ['description' => 'Stand in the open election for your alliance leader (see `nation` in the state).', 'required' => []],
        'vote_leader' => ['description' => 'Vote in the open election for your alliance leader, for the member `empire` (an empire id) who stands.', 'required' => ['empire']],
    ];

    /** @var array{strategy:?string, aggression:float, tax:?int, settings:array<string,mixed>, personalities:array<string,array{aggression:?float, priorities:array<string,float>}>, build_order:list<string>, unit_order:list<string>, names:array{players:list<string>, empires:list<string>}, actions:array<string,array{weight:?float, target:?string, never:bool}>} */
    private array $tuning;

    /** @var array<int,?array{unrest:int, people:int}> what a tick does to a fresh empire at a tax rate, by rate (see taxProbe()) */
    private array $taxProbes = [];

    private EmpireState|false|null $probeState = null;

    public function __construct(private RulesetInterface $ruleset)
    {
        $this->tuning = $ruleset->computer();
    }

    /** The personalities this strategy knows. @return list<string> */
    public static function personalities(): array
    {
        return array_keys(self::WEIGHTS);
    }

    public function decide(ComputerContext $c): array
    {
        $e = $c->view['empire'] ?? null;
        if (!is_array($e)) {
            return [];
        }
        if (($e['status'] ?? Empire::ACTIVE) !== Empire::ACTIVE) {
            return $this->startAgain($c, $e);
        }
        $e['afford'] = (array)($c->view['afford'] ?? []);   // what it can buy, from the state's `afford` part
        $w = $this->weights($c->personality);
        $skill = self::SKILL[$c->difficulty] ?? 0.8;
        $moves = [];
        $budget = $c->turnBudget;
        // the economy comes on every other step, and only while turns are left, so a session does not spend all it has at once
        if ($c->step === 0 || ($c->step % 2 === 0 && $budget > 0)) {
            array_push($moves, ...$this->housekeeping($c, $e), ...$this->bankCollect($c, $e), ...$this->settleLand($c, $e, $skill),
                ...$this->diplomacy($c, $e, $w), ...$this->alliances($c, $e, $w), ...$this->nations($c, $e, $w), ...$this->deals($c, $e, $w),
                ...$this->market($c, $e, $w, $skill), ...$this->build($c, $e, $w, $skill), ...$this->land($c, $e, $w, $skill),
                ...$this->army($c, $e, $w, $skill), ...$this->learn($c, $e, $w), ...$this->jobs($c, $e, $w, $skill),
                ...$this->policy($c, $e, $w), ...$this->demolish($c, $e, $w, $skill), ...$this->bankSave($c, $e));
        }
        // what costs turns: attacks and ops first, while the budget allows, then the ordinary turns
        if ($budget > 0 && $c->step === 0) {
            // a group attack first: what it commits is gone from home, so an attack of its own would count those units twice
            [$group, $spentGroup] = $this->groupAttacks($c, $e, $w, $skill, $budget);
            $budget -= $spentGroup;
            $committed = array_filter($group, static fn(ComputerMove $m): bool => $m->action !== 'launch_group_attack') !== [];
            [$fight, $spent] = $committed ? [[], 0] : $this->attacks($c, $e, $w, $skill, $budget);
            $budget -= $spent;
            [$ops, $spentOps] = $this->ops($c, $e, $w, $skill, $budget);
            $budget -= $spentOps;
            array_push($moves, ...$fight, ...$group, ...$ops, ...$this->ownActions($c, $e, $skill, $budget));
        }
        if ($budget > 0) {
            array_push($moves, ...$this->turns($c, $e, $w, $skill, $budget));
        }
        return $moves;
    }

    // ------------------------------------------------------------------ the personality and the ruleset's tuning

    /** @return array<string,float|int> activity => weight */
    private function weights(string $personality): array
    {
        $base = self::WEIGHTS[$personality] ?? self::WEIGHTS['builder'];
        return array_merge($base, $this->tuning['personalities'][$personality]['priorities'] ?? []);
    }

    private function aggression(string $personality): float
    {
        return max(0.0, $this->tuning['personalities'][$personality]['aggression'] ?? $this->tuning['aggression']);
    }

    /** A random whole number from $low to $high, both included. */
    private function dice(ComputerContext $c, int $low, int $high): int
    {
        return (int)floor($c->random->between($low, $high + 0.999));
    }

    /** True with the given chance (0 to 1). */
    private function chance(ComputerContext $c, float $p): bool
    {
        return $c->random->between(0, 1) < $p;
    }

    /**
     * One of the options (key => score): the best with the skill's chance, otherwise any of them.
     * @param array<string,float> $scores
     */
    private function choose(ComputerContext $c, array $scores, float $skill): ?string
    {
        if ($scores === []) {
            return null;
        }
        if ($this->chance($c, $skill)) {
            arsort($scores);
            return (string)array_key_first($scores);
        }
        $keys = array_keys($scores);
        return (string)$keys[$this->dice($c, 0, count($keys) - 1)];
    }

    // ------------------------------------------------------------------ reading the ruleset

    private function money(): ?string
    {
        return $this->ruleset->resourceWithRole('money');
    }

    private function food(): ?string
    {
        return $this->ruleset->resourceWithRole('food');
    }

    /**
     * How much the empire wants a resource now: money counts 1, food counts more as its stores run low, anything else a
     * little, more when something it wants to build or train costs it and it has none.
     * @param array<string,mixed> $e
     */
    private function worth(string $resource, array $e): float
    {
        if ($resource === $this->money()) {
            return 1.0;
        }
        if ($resource === $this->food()) {
            $left = $this->foodTurns($e);
            return $left < 6 ? 3.0 : ($left < 20 ? 1.2 : 0.3);
        }
        return (int)($e['resources'][$resource] ?? 0) < 50 && $this->isNeeded($resource) ? 0.9 : 0.4;
    }

    /** Whether a building or unit of the ruleset costs this resource. */
    private function isNeeded(string $resource): bool
    {
        foreach ([...array_values($this->ruleset->buildings()), ...array_values($this->ruleset->units())] as $def) {
            if (isset($def['cost'][$resource])) {
                return true;
            }
        }
        return false;
    }

    /** What the empire's people and units eat in a turn. @param array<string,mixed> $e */
    private function foodNeed(array $e): float
    {
        $need = (float)($e['population'] ?? 0) * (float)($this->ruleset->population()['food_per_person'] ?? 1);
        foreach ($this->ruleset->units() as $k => $def) {
            $need += (float)($def['food'] ?? 0) * (int)($e['units'][$k] ?? 0);
        }
        return $need;
    }

    /** About how many turns the empire's food lasts. @param array<string,mixed> $e */
    private function foodTurns(array $e): float
    {
        $food = $this->food();
        if ($food === null) {
            return 999.0;
        }
        $need = $this->foodNeed($e);
        return $need <= 0 ? 999.0 : (int)($e['resources'][$food] ?? 0) / $need;
    }

    /**
     * What the empire pays out of a resource each turn: the upkeep of its buildings, units and land, its workers' wages and, for food,
     * what its people and units eat.
     * @param array<string,mixed> $e
     */
    private function burn(string $resource, array $e): float
    {
        $sum = $resource === $this->food() ? $this->foodNeed($e) : 0.0;
        foreach ([['buildings', $this->ruleset->buildings(), 'upkeep'], ['units', $this->ruleset->units(), 'upkeep'],
            ['land', $this->ruleset->landTypes(), 'upkeep'], ['workers', $this->ruleset->jobs(), 'wage']] as [$field, $defs, $part]) {
            foreach ((array)($e[$field] ?? []) as $k => $n) {
                $sum += (float)($defs[$k][$part][$resource] ?? 0) * (int)$n;
            }
        }
        return $sum;
    }

    /** The most one building or unit costs of a resource. */
    private function priciest(string $resource): float
    {
        $most = 0.0;
        foreach ([...array_values($this->ruleset->buildings()), ...array_values($this->ruleset->units())] as $def) {
            $most = max($most, (float)($def['cost'][$resource] ?? 0));
        }
        return $most;
    }

    /**
     * What a unit of something is worth in money's terms: money itself 1, a good of the world market at the price the ruleset sets for
     * it, a unit at what it costs, anything else at what the strategy makes of it.
     * @param array<string,mixed> $e
     */
    private function unitValue(string $key, array $e): float
    {
        if ($key === $this->money()) {
            return 1.0;
        }
        $market = $this->ruleset->worldMarket()[$key] ?? null;
        if ($market !== null) {
            return max(0.1, (float)$market['price'] * 0.75);
        }
        if (isset($this->ruleset->units()[$key])) {
            return $this->priceOf((array)$this->ruleset->units()[$key]['cost']);
        }
        return max(0.1, $this->worth($key, $e));
    }

    /** What something costs, in money's terms (any other resource counts double). @param array<string,int|float> $cost */
    private function priceOf(array $cost): float
    {
        $sum = 0.0;
        foreach ($cost as $resource => $amount) {
            $sum += (float)$amount * ($resource === $this->money() ? 1.0 : 2.0);
        }
        return max(1.0, $sum);
    }

    /** @param array<string,mixed> $e */
    private function cash(array $e): int
    {
        $money = $this->money();
        return $money === null ? 0 : (int)($e['resources'][$money] ?? 0);
    }

    /** The unit keys of a role. @return list<string> */
    private function unitsOfRole(string $role): array
    {
        $out = [];
        foreach ($this->ruleset->units() as $k => $def) {
            if (($def['role'] ?? 'military') === $role) {
                $out[] = (string)$k;
            }
        }
        return $out;
    }

    /**
     * The units that carry out an op for its `agent`. A ruleset names the agent as a unit key (or, for a job, a job key, which no unit
     * is); a name that is neither is read as a unit role, for a ruleset written to that.
     * @return list<string>
     */
    private function agentUnits(string $agent): array
    {
        if (isset($this->ruleset->units()[$agent])) {
            return [$agent];
        }
        return isset($this->ruleset->jobs()[$agent]) ? [] : $this->unitsOfRole($agent);
    }

    /** How many agents of an op's `agent` the empire has: its units of that key, or its workers in that job. @param array<string,mixed> $e */
    private function agentCount(array $e, string $agent): int
    {
        if (isset($this->ruleset->jobs()[$agent]) && !isset($this->ruleset->units()[$agent])) {
            return (int)($e['workers'][$agent] ?? 0);
        }
        $have = 0;
        foreach ($this->agentUnits($agent) as $k) {
            $have += (int)($e['units'][$k] ?? 0);
        }
        return $have;
    }

    /** @return list<string> the agents (unit keys, or job keys) of the ops the empire may cast on its own account or on a rival */
    private function opAgents(): array
    {
        $out = [];
        foreach ($this->ruleset->ops() as $def) {
            if (($def['target'] ?? 'enemy') !== 'raiders') {
                $out[(string)$def['agent']] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    // ------------------------------------------------------------------ starting again

    /**
     * An empire that fell: start again when the ruleset allows it now.
     * @param array<string,mixed> $e
     * @return list<ComputerMove>
     */
    private function startAgain(ComputerContext $c, array $e): array
    {
        $restart = $e['restart'] ?? null;
        if (!$c->has('restart') || !is_array($restart) || !($restart['allowed'] ?? false) || (int)($restart['at'] ?? 0) > $c->now) {
            return [];
        }
        $choices = [];
        foreach ($this->ruleset->newEmpireChoices() as $key => $options) {
            $options = array_values($options);   // options may be keyed by name; one with none to offer asks nothing
            if ($options !== []) {
                $choices[$key] = (string)$options[$this->dice($c, 0, count($options) - 1)];
            }
        }
        return [new ComputerMove('restart', ['choices' => $choices], 'started again')];
    }

    // ------------------------------------------------------------------ housekeeping: debt, offers

    /**
     * @param array<string,mixed> $e
     * @return list<ComputerMove>
     */
    private function housekeeping(ComputerContext $c, array $e): array
    {
        $moves = [];
        if ($this->ruleset->debtRules() !== null && $c->has('auto_pay') && !($e['auto_pay_debt'] ?? false)) {
            $moves[] = new ComputerMove('auto_pay', ['on' => 1], 'pays its debt itself');
        }
        if ($c->has('pay_debt')) {
            foreach ((array)($e['debt'] ?? []) as $resource => $owed) {
                $have = (int)($e['resources'][$resource] ?? 0);
                if ($owed > 0 && $have > 0) {
                    $moves[] = new ComputerMove('pay_debt', ['resource' => (string)$resource, 'amount' => (int)min($owed, $have)], 'pays debt');
                }
            }
        }
        // an offer it can easily afford and that gives something
        if ($c->has('accept_offer')) {
            foreach ((array)($c->view['offers'] ?? []) as $offer) {
                $cheap = true;
                foreach ((array)($offer['price'] ?? []) as $resource => $amount) {
                    $cheap = $cheap && (int)$amount <= (int)((int)($e['resources'][$resource] ?? 0) * 0.25);
                }
                if ($cheap && (array)($offer['gives'] ?? []) !== []) {
                    $moves[] = new ComputerMove('accept_offer', ['offer' => (int)$offer['offer_id']], 'takes an offer');
                    break;
                }
            }
        }
        return $moves;
    }

    // ------------------------------------------------------------------ diplomacy

    /**
     * Answer treaty proposals, and now and then propose a peaceful one.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function diplomacy(ComputerContext $c, array $e, array $w): array
    {
        $moves = [];
        $types = $this->ruleset->treaties();
        $held = 0;
        foreach ((array)($c->view['treaties'] ?? []) as $t) {
            if (($t['status'] ?? '') === 'active') {
                $held++;
            }
            if (($t['status'] ?? '') === 'pending' && !($t['proposed_by_me'] ?? true)) {
                $peaceful = (bool)(($types[$t['type'] ?? '']['peace'] ?? false));
                $accept = $peaceful && $w['diplomacy'] > 0 && $this->chance($c, min(0.9, 0.3 + 0.12 * $w['diplomacy']));
                $name = $accept ? 'accept_treaty' : 'decline_treaty';
                if ($c->has($name)) {
                    $moves[] = new ComputerMove($name, ['treaty' => (int)$t['treaty_id']], $accept ? 'agrees to a ' . ($t['type'] ?? 'treaty') : 'declines a treaty');
                }
            }
        }
        $peace = [];
        foreach ($types as $key => $def) {
            if (($def['peace'] ?? false) && !isset($def['custom'], $def['requires'], $def['proposer'], $def['acceptor'], $def['group'])) {
                $peace[] = (string)$key;
            }
        }
        if ($c->step === 0 && $c->has('propose_treaty') && $peace !== [] && $held < 2 && $w['diplomacy'] >= 3
            && $this->chance($c, 0.12 * $w['diplomacy'])) {
            $candidates = array_values(array_filter($c->targets(), static fn(array $t): bool => !($t['protected'] ?? false) && !($t['friend'] ?? false)));
            if ($candidates !== []) {
                $t = $candidates[$this->dice($c, 0, count($candidates) - 1)];
                $moves[] = new ComputerMove('propose_treaty', ['target' => (int)$t['empire_id'], 'type' => $peace[$this->dice($c, 0, count($peace) - 1)],
                    'terms' => []], 'proposes peace to ' . ($t['name'] ?? ''));
            }
        }
        return $moves;
    }

    // ------------------------------------------------------------------ building

    /**
     * What a building is worth, in money's terms a turn, from what it makes, houses, saves and changes.
     * @param array<string,mixed> $def @param array<string,mixed> $e @param array<string,float|int> $w
     */
    private function buildingValue(array $def, array $e, array $w, string $personality): float
    {
        $v = 0.0;
        foreach ((array)($def['produces'] ?? []) as $what => $amount) {
            $isUnit = isset($this->ruleset->units()[$what]);
            $v += (float)$amount * ($isUnit ? 4.0 * max(0.3, $w['army'] / 4) : $this->worth((string)$what, $e));
        }
        $v += (float)($def['housing'] ?? 0) * 0.3;
        foreach ((array)($def['upkeep'] ?? []) as $what => $amount) {
            $v -= (float)$amount * $this->worth((string)$what, $e);
        }
        foreach ((array)($def['modifiers'] ?? []) as $name => $m) {
            $name = (string)$name;
            $m = (float)$m;
            if ($name[0] === '+') {
                $v += 3.0 * $m;
            } elseif (str_starts_with($name, 'production.')) {
                $v += ($m - 1) * 8 * $this->worth(substr($name, 11), $e);
            } elseif (str_starts_with($name, 'decay.') || in_array($name, ['build_cost', 'unit_cost', 'wage', 'exposure'], true)) {
                $v += (1 - $m) * 6;
            } elseif (str_starts_with($name, 'against.') || str_starts_with($name, 'defence') || $name === 'covert_defence' || $name === 'magic_defence') {
                $v += ($m - 1) * ($personality === 'turtle' ? 14 : 5);
            } elseif (str_starts_with($name, 'attack')) {
                $v += ($m - 1) * ($personality === 'raider' ? 14 : 3);
            } else {
                $v += ($m - 1) * ($name === 'income' ? 14 : ($name === 'growth' ? 7 : 4));
            }
        }
        return $v;
    }

    /**
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function build(ComputerContext $c, array $e, array $w, float $skill): array
    {
        if (!$c->has('build') || $w['build'] <= 0) {
            return [];
        }
        $afford = (array)($e['afford']['buildings'] ?? []);
        $scores = [];
        foreach ($this->ruleset->buildings() as $key => $def) {
            if ((int)($afford[$key]['max'] ?? 0) < 1) {
                continue;
            }
            $at = array_search((string)$key, $this->tuning['build_order'], true);
            $scores[(string)$key] = $this->buildingValue($def, $e, $w, $c->personality) / $this->priceOf((array)$def['cost']) * 100
                + ($at === false ? 0.0 : 25.0 / (1 + (int)$at));
        }
        $moves = [];
        $share = $this->share($c, 0.25 + 0.07 * $w['build']);
        for ($i = 0; $i < 2 && $scores !== []; $i++) {
            $key = (string)$this->choose($c, $scores, $skill);
            unset($scores[$key]);
            $count = $this->howMany((array)$this->ruleset->buildings()[$key]['cost'], (int)$afford[$key]['max'], $e, $share / 2);
            if ($count > 0) {
                $moves[] = new ComputerMove('build', ['building' => $key, 'count' => $count], 'builds ' . $key);
            }
        }
        return $moves;
    }

    /** The share of its stores a difficulty is willing to spend now: $base, scaled by how thrifty it is. */
    private function share(ComputerContext $c, float $base): float
    {
        return min(0.9, $base * (self::THRIFT[$c->difficulty] ?? 0.7) / 0.7);
    }

    /**
     * How many of something costing $cost each the empire buys: at most $max, spending only a $share of what it holds of each
     * resource the cost names.
     * @param array<string,int|float> $cost @param array<string,mixed> $e
     */
    private function howMany(array $cost, int $max, array $e, float $share): int
    {
        $n = $max;
        foreach ($cost as $resource => $amount) {
            if ($amount > 0) {
                $n = min($n, (int)floor((float)($e['resources'][$resource] ?? 0) * $share / (float)$amount));
            }
        }
        return max(0, $n);
    }

    // ------------------------------------------------------------------ land

    /**
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function land(ComputerContext $c, array $e, array $w, float $skill): array
    {
        $afford = $e['afford']['land'] ?? null;
        if (!$c->has('buy_land') || !is_array($afford) || (int)$afford['max'] < 1 || $w['land'] <= 0) {
            return [];
        }
        // with building room to spare there is no hurry
        $free = $e['free_land']['total'] ?? null;
        if ($free !== null && (int)$free > 6 && !$this->chance($c, 0.1 * $w['land'])) {
            return [];
        }
        $type = $this->choose($c, $this->landScores($e), $skill);
        $price = max(1, (int)(array_values((array)$afford['each'])[0] ?? 1));
        $acres = min((int)$afford['max'], (int)floor($this->cash($e) * $this->share($c, 0.1 + 0.05 * $w['land']) / $price));
        return $type === null || $acres < 1 ? [] : [new ComputerMove('buy_land', ['land_type' => $type, 'acres' => $acres], 'buys land')];
    }

    /**
     * What an acre of each land type that may be settled is worth to the empire: what it houses and makes less what it costs, and a
     * little more for a type the buildings it wants need and it has no room for.
     * @param array<string,mixed> $e
     * @return array<string,float>
     */
    private function landScores(array $e): array
    {
        $scores = [];
        foreach ($this->ruleset->landTypes() as $type => $def) {
            if (($def['settle'] ?? true) === false) {
                continue;
            }
            $v = (float)($def['housing'] ?? 0) * 0.3;
            foreach ((array)($def['produces'] ?? []) as $what => $amount) {
                $v += (float)$amount * $this->worth((string)$what, $e);
            }
            foreach ((array)($def['upkeep'] ?? []) as $what => $amount) {
                $v -= (float)$amount * $this->worth((string)$what, $e);
            }
            foreach ($this->ruleset->buildings() as $b) {
                if (($b['land'] ?? null) === $type && (int)($e['free_land']['types'][$type] ?? 0) < (int)($b['acres'] ?? 1)) {
                    $v += 1.5;
                }
            }
            $scores[(string)$type] = $v;
        }
        return $scores;
    }

    /**
     * Give acres that came unsettled (a march, an exploring party) their land types, so they hold buildings and people: the type that
     * suits the empire best, and a second one for a large lot.
     * @param array<string,mixed> $e
     * @return list<ComputerMove>
     */
    private function settleLand(ComputerContext $c, array $e, float $skill): array
    {
        $acres = (int)($e['unsettled_land'] ?? 0);
        $scores = $this->landScores($e);
        if ($acres < 1 || $scores === [] || !$this->can($c, 'settle')) {
            return [];
        }
        $first = (string)$this->choose($c, $scores, $skill);
        $lot = [$first => $acres];
        if ($acres >= 10 && count($scores) > 1) {
            unset($scores[$first]);
            $second = (string)$this->choose($c, $scores, $skill);
            $lot = [$first => $acres - intdiv($acres, 4), $second => intdiv($acres, 4)];
        }
        return [new ComputerMove('settle', ['land' => $lot], "settles $acres acres")];
    }

    // ------------------------------------------------------------------ army

    /**
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function army(ComputerContext $c, array $e, array $w, float $skill): array
    {
        if (!$c->has('train') || !$this->ruleset->military()['buy']) {
            return [];
        }
        $afford = (array)($e['afford']['units'] ?? []);
        $moves = [];
        $want = $w['army'] + ($c->personality === 'raider' ? 1 : 0);
        // a few of the agents (spies, mages) of the ops it means to cast: the units its ops name
        if ($w['ops'] > 0 && $this->ruleset->ops() !== []) {
            foreach ($this->opAgents() as $agent) {
                $keys = $this->agentUnits($agent);
                $have = $this->agentCount($e, $agent);
                if ($keys !== [] && $have < 3) {
                    $k = $keys[0];
                    $n = min(3 - $have, (int)($afford[$k]['max'] ?? 0), $this->howMany((array)$this->ruleset->units()[$k]['cost'], 3, $e, 0.1));
                    if ($n > 0) {
                        $moves[] = new ComputerMove('train', ['unit' => $k, 'count' => $n], "trains a $k for its ops");
                    }
                }
            }
        }
        if ($want <= 0) {
            return $moves;
        }
        // soldiers, as many as it can keep fed and paid for
        $army = 0;
        foreach ($this->unitsOfRole('military') as $k) {
            $army += (int)($e['units'][$k] ?? 0);
        }
        if ($army >= max(10, (int)floor((float)($e['population'] ?? 0) * (0.12 + 0.05 * $want)))) {
            return $moves;
        }
        $scores = [];
        foreach ($this->unitsOfRole('military') as $k) {
            if ((int)($afford[$k]['max'] ?? 0) < 1) {
                continue;
            }
            $def = $this->ruleset->units()[$k];
            $attack = (float)($def['attack'] ?? 0);
            $defence = (float)($def['defence'] ?? 0);
            $power = match ($c->personality) {
                'raider' => $attack + 0.3 * $defence,
                'turtle' => $defence + 0.3 * $attack,
                default => 0.5 * ($attack + $defence),
            };
            $at = array_search($k, $this->tuning['unit_order'], true);
            $scores[$k] = $power / $this->priceOf((array)$def['cost']) * 100 + ($at === false ? 0.0 : 10.0 / (1 + (int)$at));
        }
        $k = $this->choose($c, $scores, $skill);
        if ($k !== null) {
            $n = $this->howMany((array)$this->ruleset->units()[$k]['cost'], (int)$afford[$k]['max'], $e, $this->share($c, 0.06 * $want));
            if ($n > 0) {
                $moves[] = new ComputerMove('train', ['unit' => $k, 'count' => $n], "trains $k");
            }
        }
        return $moves;
    }

    // ------------------------------------------------------------------ the world market

    /**
     * What the empire means to hold of a resource, from what it spends and what it builds with: `low` is the stock below which it buys
     * (a few turns of upkeep, or one of the dearest thing that costs it the resource), `target` what it buys up to, and `keep` what it
     * holds on to: only what is past that is surplus for sale.
     * @param array<string,mixed> $e
     * @return array{low:float, target:float, keep:float}
     */
    private function stock(string $resource, array $e): array
    {
        $burn = $this->burn($resource, $e);
        $dear = $this->priciest($resource);
        return ['low' => max($burn * 8, $dear), 'target' => max($burn * 16, $dear * 3), 'keep' => max($burn * 30, $dear * 6, 400.0)];
    }

    /**
     * Trade on the world market, from what its prices say (they come from the ruleset's `market`): buy what it is short of (food it
     * eats, what its upkeep and its building need) with a share of its silver, and sell what it holds far past what it needs, never below
     * what it means to keep and never more than the market takes.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function market(ComputerContext $c, array $e, array $w, float $skill): array
    {
        $prices = $c->view['market'] ?? null;
        if (!is_array($prices) || $prices === [] || $w['market'] <= 0) {
            return [];
        }
        $moves = [];
        $money = $this->money();
        $goods = (array)($e['afford']['goods'] ?? []);
        $cash = $this->cash($e);
        $food = $this->food();
        $buys = 0;
        foreach ($prices as $resource => $p) {
            $resource = (string)$resource;
            if ($resource === $money || !$this->can($c, 'market_buy') || $buys >= 3) {
                continue;
            }
            $stock = $this->stock($resource, $e);
            $held = (int)($e['resources'][$resource] ?? 0);
            $each = max(1, (int)($p['buy'] ?? 1));
            $most = (int)($goods[$resource]['max'] ?? 0);
            // food that runs short is bought at once; anything else only when it has a use (upkeep, or a thing it builds) and the shortfall bites
            $needed = $stock['low'] > 0 && $held < $stock['low'] && ($resource === $food || $this->isNeeded($resource) || $this->burn($resource, $e) > 0);
            if (!$needed || $most < 1 || !$this->chance($c, $this->eager('market_buy', $resource === $food && $this->foodTurns($e) < 8 ? 1.0 : 0.6))) {
                continue;
            }
            // as much as it lacks to reach its target, in a share of its silver
            $amount = min($most, (int)ceil($stock['target'] - $held), (int)floor($cash * $this->share($c, 0.3) / $each));
            if ($resource === $food && $held < $stock['low'] * 0.5) {
                $amount = min($most, (int)ceil($stock['target'] - $held), (int)floor($cash * 0.8 / $each));   // hunger comes first
            }
            if ($amount > 0) {
                $moves[] = new ComputerMove('market_buy', ['resource' => $resource, 'amount' => $amount], "buys $resource");
                $cash -= $amount * $each;
                $buys++;
            }
        }
        // sell a surplus, a good at a time: only what is past what it means to keep, as far as the market takes it
        if ($this->can($c, 'market_sell') && $this->chance($c, $this->eager('market_sell', 0.08 * $w['market'] * $skill + 0.05))) {
            $sells = 0;
            foreach ($prices as $resource => $p) {
                $resource = (string)$resource;
                $held = (int)($e['resources'][$resource] ?? 0);
                $keep = $this->stock($resource, $e)['keep'];
                $room = (int)($p['max_stock'] ?? 0) - (int)($p['stock'] ?? 0);
                if ($resource === $money || (int)($p['sell'] ?? 0) < 1 || $held <= $keep * 1.5 || $room < 1 || $sells >= 2) {
                    continue;
                }
                $amount = (int)min(floor(($held - $keep) * 0.5), $room);
                if ($amount > 0) {
                    $moves[] = new ComputerMove('market_sell', ['resource' => $resource, 'amount' => $amount], "sells surplus $resource");
                    $sells++;
                }
            }
        }
        return $moves;
    }

    // ------------------------------------------------------------------ ops

    /**
     * Learn a book of spells when the ruleset has them and the empire has learned none.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function learn(ComputerContext $c, array $e, array $w): array
    {
        $groups = $this->ruleset->opGroups();
        $known = array_values((array)($e['op_groups'] ?? []));
        if (!$c->has('learn_group') || $groups === null || $w['ops'] <= 0 || count($known) >= $groups['max']) {
            return [];
        }
        $keys = [];
        foreach ($groups['groups'] as $key => $def) {
            if (!in_array($key, $known, true) && ($def['races'] === [] || in_array($e['race'] ?? '', $def['races'], true))) {
                $keys[] = (string)$key;
            }
        }
        return $keys === [] ? [] : [new ComputerMove('learn_group', ['group' => $keys[$this->dice($c, 0, count($keys) - 1)]], 'learns a book')];
    }

    /** The turns an op costs (the most a range may), 1 when it names none. @param array<string,mixed> $def */
    private static function opTurns(array $def): int
    {
        $turns = $def['turns'] ?? 1;
        return is_array($turns) ? (int)max($turns) : (int)$turns;
    }

    /**
     * Cast ops: a blessing on itself now and then, and spying or sabotage on a rival, as the personality likes.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return array{0:list<ComputerMove>, 1:int} the moves and the turns they may cost
     */
    private function ops(ComputerContext $c, array $e, array $w, float $skill, int $budget): array
    {
        $ops = $this->ruleset->ops();
        if (!$c->has('cast') || $ops === [] || $w['ops'] <= 0 || $budget < 1 || (int)($e['protected_turns'] ?? 0) > 0
            || !$this->chance($c, min(0.9, 0.12 * $w['ops'] + 0.1))) {
            return [[], 0];
        }
        $scores = [];
        $groups = $this->ruleset->opGroups() === null ? null : array_values((array)($e['op_groups'] ?? []));
        foreach ($ops as $key => $def) {
            $agents = $this->agentCount($e, (string)($def['agent'] ?? ''));
            $affordable = true;
            foreach ((array)($def['cost'] ?? []) as $resource => $amount) {
                $affordable = $affordable && (int)($e['resources'][$resource] ?? 0) >= (int)$amount * 2;
            }
            if ($agents < 1 || !$affordable || self::opTurns($def) > $budget || ($def['target'] ?? 'enemy') === 'raiders'
                || ($groups !== null && isset($def['group']) && !in_array($def['group'], $groups, true))) {
                continue;
            }
            $effect = (string)($def['effect'] ?? '');
            $own = ($def['target'] ?? 'enemy') === 'self';
            $scores[(string)$key] = match (true) {
                $own && in_array($effect, ['modifier', 'grant'], true) => 2.0 + 0.3 * $w['build'],
                $own => 0.5,
                $effect === 'reveal' => 1.0 + 0.2 * $w['attack'],
                $effect === 'steal' => 0.5 + 0.5 * $w['attack'] + 0.3 * $w['market'],
                default => 0.3 + 0.7 * $w['attack'],
            };
        }
        $key = $this->choose($c, $scores, $skill);
        if ($key === null) {
            return [[], 0];
        }
        $turns = self::opTurns($ops[$key]);
        if (($ops[$key]['target'] ?? 'enemy') === 'self') {
            return [[new ComputerMove('cast', ['op' => $key], "casts $key")], $turns];
        }
        $target = $this->pickTarget($c, $e, false);
        return $target === null ? [[], 0]
            : [[new ComputerMove('cast', ['op' => $key, 'target' => (int)$target['empire_id']], "$key on " . ($target['name'] ?? ''))], $turns];
    }

    /**
     * A rival to act on: one that is not under protection or out of range, not a friend and within reach. A hard player picks
     * the strongest it may beat, a normal one any it may beat, an easy one anyone at all.
     * @param array<string,mixed> $e
     * @param ?array<int,true> $only when given, the empires (by id) it may be picked from
     * @return ?array<string,mixed>
     */
    private function pickTarget(ComputerContext $c, array $e, bool $attack, ?array $only = null): ?array
    {
        $mine = max(1, (int)($e['score'] ?? 1));
        $options = [];
        foreach ($c->targets() as $t) {
            if (!($t['protected'] ?? false) && !($t['range'] ?? false) && !($t['friend'] ?? false) && ($t['reach'] ?? true) !== false
                && ($only === null || isset($only[(int)$t['empire_id']]))) {
                $options[] = $t;
            }
        }
        if ($options === []) {
            return null;
        }
        $limit = $attack ? match ($c->difficulty) { 'hard' => 1.1, 'normal' => 1.3, default => 2.0 } : 2.0;
        $pool = array_values(array_filter($options, static fn(array $t): bool => (int)$t['score'] <= $mine * $limit));
        if ($pool === []) {
            return $c->difficulty === 'easy' ? $options[$this->dice($c, 0, count($options) - 1)] : null;
        }
        // where alliances have relations, the empires its own alliance is at war with come first (an ally or a treaty partner is a `friend`, never here)
        $nations = $this->ruleset->nations();
        if ($nations['enabled'] && $nations['relations']) {
            $war = array_values(array_filter($pool, static fn(array $t): bool => (bool)($t['war'] ?? false)));
            $pool = $war !== [] ? $war : $pool;
        }
        if ($c->difficulty === 'hard') {
            usort($pool, static fn(array $a, array $b): int => (int)$b['score'] <=> (int)$a['score']);
            return $pool[0];
        }
        return $pool[$this->dice($c, 0, count($pool) - 1)];
    }

    // ------------------------------------------------------------------ attacks

    /**
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return array{0:list<ComputerMove>, 1:int} the moves and the turns they may cost
     */
    private function attacks(ComputerContext $c, array $e, array $w, float $skill, int $budget): array
    {
        $weight = $w['attack'] * $this->aggression($c->personality);
        $default = $this->ruleset->combat()['turns'];
        if (!$c->has('attack') || $weight <= 0 || (int)($e['protected_turns'] ?? 0) > 0 || $this->ruleset->attackTypes() === []) {
            return [[], 0];
        }
        $moves = [];
        $spent = 0;
        // an attack needs a war first where the ruleset says so: it declares one on the rival it means to hit, within the wars it may have
        $needsWar = $this->ruleset->diplomacy()['require_war'];
        $atWar = $this->warsOf($c);
        $maxWars = $this->ruleset->diplomacy()['max_wars'];
        $declared = count(array_filter((array)($c->view['wars'] ?? []), static fn(array $war): bool => (bool)($war['declared_by_me'] ?? false)));
        for ($i = 0; $i < ($weight >= 4 ? 2 : 1); $i++) {
            if (!$this->chance($c, min(0.95, 0.18 * $weight))) {
                continue;
            }
            $types = [];
            foreach ($this->ruleset->attackTypes() as $key => $def) {
                if (($def['target'] ?? 'empires') !== 'empires' || $spent + (int)($def['turns'] ?? $default) > $budget
                    || (($def['battle'] ?? true) !== false && $this->sendable($def, $e) === [])) {
                    continue;
                }
                $types[(string)$key] = (float)($def['share'] ?? 0.1) * 10 + (($def['takes'] ?? '') === 'land' ? 1.0 : 0.5);
            }
            $type = $this->choose($c, $types, $skill);
            $mayDeclare = $needsWar && $this->can($c, 'declare_war') && ($maxWars === null || $declared < $maxWars);
            $target = $type === null ? null : $this->pickTarget($c, $e, true, $needsWar && !$mayDeclare ? $atWar : null);
            if ($type === null || $target === null) {
                break;
            }
            if ($needsWar && !isset($atWar[(int)$target['empire_id']])) {
                $moves[] = new ComputerMove('declare_war', ['target' => (int)$target['empire_id']], 'declares war on ' . ($target['name'] ?? ''));
                $atWar[(int)$target['empire_id']] = true;
                $declared++;
            }
            $def = $this->ruleset->attackTypes()[$type];
            $moves[] = new ComputerMove('attack', ['target' => (int)$target['empire_id'], 'type' => $type, 'units' => $this->sendable($def, $e)],
                'attacks ' . ($target['name'] ?? ''));
            $spent += (int)($def['turns'] ?? $default);
        }
        // raider camps, when the ruleset has them
        if ($c->has('raid') && $this->ruleset->raiders() !== null && $weight >= 2 && $this->chance($c, 0.4)) {
            $camps = array_values((array)($c->view['raiders']['camps'] ?? []));
            foreach ($this->ruleset->attackTypes() as $key => $def) {
                $cost = (int)($def['turns'] ?? $default);
                if (($def['target'] ?? '') === 'raiders' && $camps !== [] && $spent + $cost <= $budget && $this->sendable($def, $e) !== []) {
                    $moves[] = new ComputerMove('raid', ['camp' => (string)$camps[$this->dice($c, 0, count($camps) - 1)], 'type' => (string)$key,
                        'units' => $this->sendable($def, $e)], 'raids a camp');
                    $spent += $cost;
                    break;
                }
            }
        }
        return [$moves, $spent];
    }

    // ------------------------------------------------------------------ group attacks

    /**
     * Group attacks (`combat.group`), for a player that fights: it launches its own early once enough allies are in, joins an ally's open
     * one when it may and has units to spare, and now and then opens one on a rival stronger than itself (one it could not beat alone) when
     * its alliance has enough members to join. Hints (`computer.actions`): `open_group_attack`, `join_group_attack` and `launch_group_attack`.
     * A launch is a move like any, so a computer player never launches one that would end the round (ComputerHost::computerPlay()); one the
     * scheduler launches at the end of its window is fought as any attack that arrives.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return array{0:list<ComputerMove>, 1:int} the moves and the turns they may cost
     */
    private function groupAttacks(ComputerContext $c, array $e, array $w, float $skill, int $budget): array
    {
        $g = $c->view['group_attacks'] ?? null;
        $weight = $w['attack'] * $this->aggression($c->personality);
        if (!is_array($g) || $weight <= 0 || (int)($e['protected_turns'] ?? 0) > 0) {
            return [[], 0];
        }
        $open = array_values((array)($g['open'] ?? []));
        $moves = [];
        if (($g['mine'] ?? null) !== null) {
            foreach ($open as $x) {
                if (($x['mine'] ?? false) && ($x['can_launch'] ?? false) && $this->can($c, 'launch_group_attack')
                    && $this->chance($c, $this->eager('launch_group_attack', 0.5))) {
                    $moves[] = new ComputerMove('launch_group_attack', ['group' => (int)$x['group_id']], 'launches its group attack');
                }
            }
            return [$moves, 0];
        }
        $cost = static fn(mixed $turns): int => is_array($turns) ? (int)max($turns) : (int)$turns;
        $attackTypes = $this->ruleset->attackTypes();
        if ($this->can($c, 'join_group_attack')) {
            // the empires it would attack anyway: not protected, in range, a friend or out of reach, and at war where a war is needed
            $needsWar = $this->ruleset->diplomacy()['require_war'];
            $atWar = $needsWar ? $this->warsOf($c) : [];
            $fair = [];
            foreach ($c->targets() as $t) {
                if (!($t['protected'] ?? false) && !($t['range'] ?? false) && !($t['friend'] ?? false) && ($t['reach'] ?? true) !== false
                    && (!$needsWar || isset($atWar[(int)$t['empire_id']]))) {
                    $fair[(int)$t['empire_id']] = true;
                }
            }
            foreach ($open as $x) {
                $def = $attackTypes[(string)$x['type']] ?? null;
                $units = $def === null ? [] : $this->sendable($def, $e);
                $wanted = ($x['target']['kind'] ?? '') === 'empire' ? isset($fair[(int)($x['target']['id'] ?? 0)]) : $fair !== [];
                if (!$wanted || !($x['can_join'] ?? false) || $units === [] || $cost($x['cost'] ?? 0) > $budget
                    || !$this->chance($c, $this->eager('join_group_attack', min(0.9, 0.2 * $weight)))) {
                    continue;
                }
                $moves[] = new ComputerMove('join_group_attack', ['group' => (int)$x['group_id'], 'units' => $units],
                    'joins the group attack on ' . ($x['target']['name'] ?? ''));
                return [$moves, $cost($x['cost'] ?? 0)];
            }
        }
        // it opens one itself now and then, on a rival stronger than itself, when enough of its alliance could join
        $min = (int)($g['settings']['min_members'] ?? 2);
        if (!$this->can($c, 'open_group_attack') || (int)($g['mates'] ?? 0) < $min - 1 || $weight < 2
            || !$this->chance($c, $this->eager('open_group_attack', 0.05 * $weight))) {
            return [[], 0];
        }
        $mine = max(1, (int)($e['score'] ?? 1));
        $needsWar = $this->ruleset->diplomacy()['require_war'];
        $atWar = $needsWar ? $this->warsOf($c) : [];
        $strong = [];
        foreach ($c->targets() as $t) {
            if (!($t['protected'] ?? false) && !($t['range'] ?? false) && !($t['friend'] ?? false) && ($t['reach'] ?? true) !== false
                && (int)$t['score'] > $mine * 1.15 && (int)$t['score'] <= $mine * 3 && (!$needsWar || isset($atWar[(int)$t['empire_id']]))) {
                $strong[] = $t;
            }
        }
        $types = [];
        foreach ((array)($g['types'] ?? []) as $key) {
            $def = $attackTypes[(string)$key] ?? null;
            $turns = $g['settings']['turns'] ?? ($def['turns'] ?? $this->ruleset->combat()['turns']);
            if ($def !== null && $this->sendable($def, $e) !== [] && $cost($turns) <= $budget) {
                $types[(string)$key] = (float)($def['share'] ?? 0.1) * 10 + (($def['takes'] ?? '') === 'land' ? 1.0 : 0.5);
            }
        }
        $type = $strong === [] ? null : $this->choose($c, $types, $skill);
        if ($type === null) {
            return [[], 0];
        }
        usort($strong, static fn(array $a, array $b): int => [(int)$a['score'], (int)$a['empire_id']] <=> [(int)$b['score'], (int)$b['empire_id']]);
        $target = $c->difficulty === 'hard' ? $strong[count($strong) - 1] : $strong[$this->dice($c, 0, count($strong) - 1)];
        $turns = $g['settings']['turns'] ?? ($attackTypes[$type]['turns'] ?? $this->ruleset->combat()['turns']);
        return [[new ComputerMove('open_group_attack', ['target' => (int)$target['empire_id'], 'type' => $type, 'units' => $this->sendable($attackTypes[$type], $e)],
            'opens a group attack on ' . ($target['name'] ?? ''))], $cost($turns)];
    }

    /** @return array<int,true> the empires the player is at war with, by id (from its state and the target list) */
    private function warsOf(ComputerContext $c): array
    {
        $out = [];
        foreach ((array)($c->view['wars'] ?? []) as $war) {
            $out[(int)$war['other_id']] = true;
        }
        foreach ($c->targets() as $t) {
            if ($t['war'] ?? false) {
                $out[(int)$t['empire_id']] = true;
            }
        }
        return $out;
    }

    /**
     * The units an attack of this type sends, most of those that may take part (keeping some home); none for an attack that
     * needs no battle. An attack that needs units and finds none sends an empty list too, which the caller treats as nothing to send.
     * @param array<string,mixed> $def @param array<string,mixed> $e
     * @return array<string,int>
     */
    private function sendable(array $def, array $e): array
    {
        if (($def['battle'] ?? true) === false) {
            return [];
        }
        $may = ($def['attackers'] ?? 'all') === 'all' ? $this->unitsOfRole('military') : (array)$def['attackers'];
        $out = [];
        foreach ($may as $k) {
            $have = (int)($e['units'][$k] ?? 0);
            if ($have > 0 && (float)($this->ruleset->units()[$k]['attack'] ?? 0) > 0) {
                $out[(string)$k] = max(1, (int)floor($have * 0.7));
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ people at work, tax and settings, pulling down

    /**
     * What one worker of a job is worth a turn in money's terms: what it makes (each good at the dearer of what the strategy makes of it
     * and its price on the world market) less its wage.
     * @param array<string,mixed> $def @param array<string,mixed> $e
     */
    private function jobValue(array $def, array $e): float
    {
        $v = 0.0;
        foreach ((array)($def['produces'] ?? []) as $what => $amount) {
            $v += (float)$amount * max($this->worth((string)$what, $e), $this->unitValue((string)$what, $e));
        }
        foreach ((array)($def['wage'] ?? []) as $what => $amount) {
            $v -= (float)$amount * $this->unitValue((string)$what, $e);
        }
        return $v;
    }

    /**
     * Put idle people to work in the job that pays (or that its ops need hands for), and lay workers off from a job that costs more than
     * it makes or whose wages it cannot pay.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function jobs(ComputerContext $c, array $e, array $w, float $skill): array
    {
        $jobs = $this->ruleset->jobs();
        $money = $this->money();
        if ($jobs === [] || $money === null) {
            return [];
        }
        $agents = $w['ops'] > 0 ? array_flip($this->opAgents()) : [];
        $cash = $this->cash($e);
        $moves = [];
        if ($this->can($c, 'fire') && $this->chance($c, $this->eager('fire', 0.4))) {
            foreach ($jobs as $key => $def) {
                $n = (int)($e['workers'][$key] ?? 0);
                if ($n < 1 || isset($agents[$key])) {
                    continue;
                }
                // a job that costs more than it makes, or whose wages for a turn it cannot pay
                $unpaid = (float)($def['wage'][$money] ?? 0) * $n > $cash;
                if ($this->jobValue($def, $e) < 0 || $unpaid) {
                    $moves[] = new ComputerMove('fire', ['job' => (string)$key, 'count' => max(1, intdiv($n, 4))], "lays off $key workers");
                    break;
                }
            }
        }
        $idle = (int)($e['idle'] ?? 0);
        if ($idle > 0 && $this->can($c, 'hire') && $this->chance($c, $this->eager('hire', 0.7))) {
            $scores = [];
            foreach ($jobs as $key => $def) {
                $v = $this->jobValue($def, $e);
                if (isset($agents[$key]) && $this->agentCount($e, (string)$key) < 3) {
                    $v = max($v, 0.0) + 5.0;   // the hands its ops need
                }
                if ($v > 0) {
                    $scores[(string)$key] = $v;
                }
            }
            $key = $this->choose($c, $scores, $skill);
            if ($key !== null) {
                $count = max(1, (int)floor($idle * 0.8));
                $wage = (float)($jobs[$key]['wage'][$money] ?? 0);
                if ($wage > 0) {
                    $count = min($count, (int)floor($cash * 0.3 / ($wage * 8)));   // eight turns of wages, from a third of its silver
                }
                if ($count > 0) {
                    $moves[] = new ComputerMove('hire', ['job' => $key, 'count' => $count], "puts $count to work as $key");
                }
            }
        }
        return $moves;
    }

    /**
     * The tax rate the empire aims for: the ruleset's own (`computer.tax`), else the usual rate, lower while the people are unhappy
     * (the unrest level is not the best one) and higher while silver runs short, but never above the rate where the ruleset's own
     * tick shows the tax doing harm (see safeTax()).
     * @param array{min:int, default:int, max:int} $range @param array<string,mixed> $e
     */
    private function taxTarget(array $range, array $e): int
    {
        if ($this->tuning['tax'] !== null) {
            return max($range['min'], min($range['max'], $this->tuning['tax']));
        }
        $levels = $this->ruleset->unrestLevels();
        $worse = $levels === [] ? false : array_search((string)($e['unrest'] ?? ''), $levels, true);
        $money = $this->money();
        if ($worse !== false && $worse > 0) {
            return $range['min'] + (int)floor(($range['default'] - $range['min']) / 2);
        }
        $want = $range['default'];
        if ($money !== null && $this->cash($e) < $this->burn($money, $e) * 6 + 100) {
            $want = $range['default'] + (int)ceil(($range['max'] - $range['default']) / 2);
        }
        return $this->safeTax($range, $want);
    }

    /**
     * The rate nearest $want (and no higher) that does the empire no harm by the ruleset's own rules: it brings no worse unrest than the
     * lowest rate does and, above the usual rate, no slower growth than the usual rate. Read from the ruleset's tick on a new empire of it
     * at each rate, so a threshold of a ruleset class (riots above a rate, a drag on growth) counts as well as a config's own; when
     * the usual rate itself brings unrest the nearest rate below that does not. Without a tick to read it stays at the usual rate.
     * @param array{min:int, default:int, max:int} $range
     */
    private function safeTax(array $range, int $want): int
    {
        $base = $this->taxProbe($range['min']);
        $usual = $this->taxProbe($range['default']);
        if ($base === null || $usual === null) {
            return min($want, $range['default']);
        }
        if ($usual['unrest'] > $base['unrest']) {
            for ($rate = $range['default'] - 1; $rate > $range['min']; $rate--) {
                if (($this->taxProbe($rate)['unrest'] ?? PHP_INT_MAX) <= $base['unrest']) {
                    return $rate;
                }
            }
            return $range['min'];
        }
        for ($rate = $range['default'] + 1; $rate <= $want; $rate++) {
            $probe = $this->taxProbe($rate);
            if ($probe === null || $probe['unrest'] > $base['unrest'] || $probe['people'] < $usual['people']) {
                return $rate - 1;
            }
        }
        return $want;
    }

    /**
     * One tick of the ruleset on a new empire of it with the tax rate set: the level of unrest it ends at (its place in the ladder) and its
     * people. Null when the ruleset cannot start such an empire or tick it. A tick that needs nothing but the state, so the numbers
     * that count are the ruleset's own.
     * @return ?array{unrest:int, people:int}
     */
    private function taxProbe(int $rate): ?array
    {
        if (array_key_exists($rate, $this->taxProbes) || $this->probeState === false) {
            return $this->taxProbes[$rate] ?? null;
        }
        try {
            if ($this->probeState === null) {
                $choices = [];
                foreach ($this->ruleset->newEmpireChoices() as $name => $allowed) {
                    $choices[$name] = (string)(array_is_list($allowed) ? $allowed[0] : array_key_first($allowed));
                }
                $this->probeState = $this->ruleset->newEmpire($choices);
            }
            $levels = $this->ruleset->unrestLevels();
            $state = $this->probeState->with(['taxRate' => $rate]);
            $after = $this->ruleset->tick($state, new TickContext(random: new class implements Random {
                public function between(float $min, float $max): float
                {
                    return ($min + $max) / 2;
                }
            }))->state;
            $level = $levels === [] ? 0 : array_search($after->unrest, $levels, true);
            return $this->taxProbes[$rate] = ['unrest' => $level === false ? 0 : $level, 'people' => $after->population];
        } catch (\Throwable) {
            $this->probeState = false;
            return $this->taxProbes[$rate] = null;
        }
    }

    /**
     * What the empire sets a setting to: the ruleset's own choice for it (`computer.settings`), else, for a choice made once, the option
     * whose modifiers the personality values most and, for shares, the military units' share set by how much it cares for an army. A
     * rate has no default to aim for. Null when there is nothing to change.
     * @param array<string,mixed> $def @param array<string,mixed> $e @param array<string,float|int> $w
     */
    private function settingTarget(string $key, array $def, array $e, array $w, string $personality): mixed
    {
        $now = $e['settings'][$key] ?? null;
        if (array_key_exists($key, $this->tuning['settings'])) {
            return $this->tuning['settings'][$key];
        }
        if ($def['kind'] === 'choice' && $now === null) {
            $best = null;
            $top = -INF;
            foreach ((array)$def['options'] as $option => $o) {
                $v = $this->buildingValue(['modifiers' => (array)($o['modifiers'] ?? [])], $e, $w, $personality);
                if ($v > $top) {
                    $top = $v;
                    $best = (string)$option;
                }
            }
            return $best;
        }
        if ($def['kind'] !== 'shares') {
            return null;
        }
        // each kind of troop aims for the same share, 15 percent a point of how much the personality cares for an army; the other targets
        // keep theirs. What is wanted in all is cut back evenly (whole percents, rounded down) to the room the other shares leave out of 100
        $want = $w['army'] + ($personality === 'raider' ? 1 : 0);
        $aim = $keep = [];
        foreach ((array)$def['targets'] as $target) {
            $isArmy = isset($this->ruleset->units()[$target]) && ($this->ruleset->units()[$target]['role'] ?? 'military') === 'military';
            if ($isArmy) {
                $aim[(string)$target] = (int)min(100, max(0, round(15 * $want / 5) * 5));
            } else {
                $keep[(string)$target] = (int)max(0, min(100, (int)($now[$target] ?? 0)));
            }
        }
        $room = max(0, 100 - array_sum($keep));
        $total = array_sum($aim);
        if ($total > $room) {
            $aim = array_map(static fn(int $share): int => (int)floor($share * $room / $total), $aim);
        }
        return array_filter($aim + $keep);
    }

    /** Whether two values of a setting differ enough to bother: shares by 15 points or more, anything else at all. */
    private static function differs(mixed $now, mixed $want): bool
    {
        if (!is_array($want)) {
            return $now != $want;
        }
        $now = is_array($now) ? $now : [];
        foreach (array_keys($now + $want) as $k) {
            if (abs((int)($now[$k] ?? 0) - (int)($want[$k] ?? 0)) >= 15) {
                return true;
            }
        }
        return false;
    }

    /**
     * Set the tax rate toward its target, a step at a time, and the empire's settings (drills, a calling).
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function policy(ComputerContext $c, array $e, array $w): array
    {
        if ($c->step !== 0) {
            return [];
        }
        $moves = [];
        $range = $this->ruleset->population()['tax_rate'] ?? null;
        if (is_array($range) && $this->can($c, 'tax', 'tax_rate') && $this->chance($c, $this->eager('tax_rate', 0.5))) {
            $now = (int)($e['tax_rate'] ?? $range['default']);
            $target = $this->taxTarget($range, $e);
            if ($target !== $now) {
                $step = max(1, (int)ceil(($range['max'] - $range['min']) / 5));
                $rate = $now < $target ? min($target, $now + $step) : max($target, $now - $step);
                $moves[] = new ComputerMove('tax', ['rate' => $rate], "sets the tax to $rate");
            }
        }
        if ($this->can($c, 'set_setting') && $this->chance($c, $this->eager('set_setting', 0.5))) {
            foreach ($this->ruleset->empireSettings() as $key => $def) {
                $now = $e['settings'][$key] ?? null;
                $want = $this->settingTarget((string)$key, $def, $e, $w, $c->personality);
                if ($want === null || ($def['kind'] === 'choice' && $now !== null) || !self::differs($now, $want)) {
                    continue;
                }
                $moves[] = new ComputerMove('set_setting', ['setting' => (string)$key, 'value' => $want], "sets $key");
                if (count($moves) >= 2) {
                    break;
                }
            }
        }
        return $moves;
    }

    /**
     * Pull down a building that costs more than it gives, or, when every acre is built on and something much better is wanted and
     * paid for but has no room, the least useful building that stands in the way, for part of its cost back.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function demolish(ComputerContext $c, array $e, array $w, float $skill): array
    {
        $owned = array_filter((array)($e['buildings'] ?? []), static fn(mixed $n): bool => (int)$n > 0);
        if ($owned === [] || $c->step !== 0 || !$this->can($c, 'demolish') || !$this->chance($c, $this->eager('demolish', 0.2))) {
            return [];
        }
        $defs = $this->ruleset->buildings();
        $needed = [];   // what a building that stands needs: it may not go while another one needs it
        foreach ($owned as $key => $n) {
            foreach ((array)($defs[$key]['requires'] ?? []) as $need) {
                $needed[(string)$need] = true;
            }
        }
        $value = [];
        foreach ($owned as $key => $n) {
            if (isset($defs[$key]) && !isset($needed[(string)$key])) {
                $value[(string)$key] = $this->buildingValue($defs[$key], $e, $w, $c->personality);
            }
        }
        asort($value);
        foreach ($value as $key => $v) {
            if ($v < -0.5) {
                return [new ComputerMove('demolish', ['building' => $key, 'count' => max(1, intdiv((int)$owned[$key], 4))], "pulls down $key")];
            }
        }
        $free = $e['free_land']['total'] ?? null;
        if ($free === null || (int)$free > 0 || $value === []) {
            return [];
        }
        $afford = (array)($e['afford']['buildings'] ?? []);
        $slots = $this->ruleset->construction()['slots'];
        if ($slots !== null && count((array)($e['construction'] ?? [])) >= $slots) {
            return [];   // it is the queue that is full, not the land
        }
        $best = null;
        $top = 0.0;
        foreach ($defs as $key => $def) {
            $held = (int)($e['buildings'][$key] ?? 0);
            $blocked = isset($afford[$key]) && (int)$afford[$key]['max'] === 0 && (array)$afford[$key]['short'] === []
                && (!isset($def['max']) || $held < (int)$def['max']) && $this->mayHave($def, $e);
            $per = $this->buildingValue($def, $e, $w, $c->personality) / max(1, (int)($def['acres'] ?? 1));
            if ($blocked && $per > $top) {
                $top = $per;
                $best = (string)$key;
            }
        }
        if ($best === null) {
            return [];
        }
        foreach ($value as $key => $v) {
            $acres = max(1, (int)($defs[$key]['acres'] ?? 1));
            $sameLand = !isset($defs[$best]['land']) || ($defs[$key]['land'] ?? $defs[$best]['land']) === $defs[$best]['land'];
            if ($key !== $best && $sameLand && (int)($defs[$key]['acres'] ?? 0) > 0 && $top > 2 * max(0.0, $v / $acres) + 0.5) {
                $need = (int)ceil(max(1, (int)($defs[$best]['acres'] ?? 1)) / $acres);
                return [new ComputerMove('demolish', ['building' => $key, 'count' => min((int)$owned[$key], max(1, $need), 3)],
                    "pulls down $key to make room for $best")];
            }
        }
        return [];
    }

    /** Whether the empire's race, its buildings and the ones that exclude it allow a building at all. @param array<string,mixed> $def @param array<string,mixed> $e */
    private function mayHave(array $def, array $e): bool
    {
        $races = (array)($def['races'] ?? []);
        if ($races !== [] && !in_array((string)($e['race'] ?? ''), $races, true)) {
            return false;
        }
        foreach ((array)($def['requires'] ?? []) as $need) {
            if ((int)($e['buildings'][$need] ?? 0) < 1) {
                return false;
            }
        }
        foreach ((array)($def['excludes'] ?? []) as $out) {
            if ((int)($e['buildings'][$out] ?? 0) > 0) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ the bank

    /**
     * Cash in the holdings whose term is over and, when silver runs short, take some back out of an account.
     * @param array<string,mixed> $e
     * @return list<ComputerMove>
     */
    private function bankCollect(ComputerContext $c, array $e): array
    {
        $bank = $c->view['bank'] ?? null;
        $config = $this->ruleset->feature('bank');
        $money = $this->money();
        if (!is_array($bank) || !is_array($config) || $money === null) {
            return [];
        }
        $moves = [];
        foreach ((array)($bank['holdings'] ?? []) as $h) {
            if ((int)$h['due_at'] <= $c->now && $this->can($c, 'cash_in')) {
                $moves[] = new ComputerMove('cash_in', ['holding' => (int)$h['id']], 'cashes in a ' . $h['holding']);
            }
        }
        $short = $this->burn($money, $e) * 6 + 100 - $this->cash($e);
        if ($short > 0 && $this->can($c, 'withdraw')) {
            foreach ((array)($config['accounts'] ?? []) as $key => $a) {
                $held = (int)($e['resources'][$a['to']] ?? 0);
                if ($a['from'] === $money && $held > 0) {
                    $moves[] = new ComputerMove('withdraw', ['account' => (string)$key, 'amount' => (int)min($held, ceil($short * 2))], 'draws on its savings');
                    break;
                }
            }
        }
        return $moves;
    }

    /**
     * Bank silver it has no use for: into an account whose interest pays for the fees within a week (no more than the interest cap
     * takes), and into a short holding that pays its rate at the end of its term.
     * @param array<string,mixed> $e
     * @return list<ComputerMove>
     */
    private function bankSave(ComputerContext $c, array $e): array
    {
        $bank = $c->view['bank'] ?? null;
        $config = $this->ruleset->feature('bank');
        $money = $this->money();
        if (!is_array($bank) || !is_array($config) || $money === null || $c->step !== 0) {
            return [];
        }
        $surplus = $this->cash($e) - ($this->burn($money, $e) * 12 + 500);
        $moves = [];
        if ($surplus >= 200 && $this->can($c, 'deposit') && $this->chance($c, $this->eager('deposit', 0.5))) {
            foreach ((array)($config['accounts'] ?? []) as $key => $a) {
                $i = $config['interest'][$a['to']] ?? null;
                if ($a['from'] !== $money || $i === null || (float)$i['rate'] <= 0) {
                    continue;
                }
                $perDay = (float)$i['rate'] * 24 / max(1, (int)$i['every']);
                if ($perDay * 7 <= 2 * (float)($a['fee'] ?? 0)) {
                    continue;   // a week's interest does not pay the fees both ways
                }
                $room = isset($i['cap']) ? (int)floor((float)$i['cap'] / (float)$i['rate']) - (int)($e['resources'][$a['to']] ?? 0) : PHP_INT_MAX;
                $amount = (int)min(floor($surplus * 0.5), $room);
                if ($amount >= 100) {
                    $moves[] = new ComputerMove('deposit', ['account' => (string)$key, 'amount' => $amount], 'banks a surplus');
                    $surplus -= $amount;
                    break;
                }
            }
        }
        if ($surplus >= 300 && $this->can($c, 'invest') && $this->chance($c, $this->eager('invest', 0.3))) {
            $open = array_flip(array_map('strval', array_column((array)($bank['holdings'] ?? []), 'holding')));
            $best = null;
            $top = 0.0;
            foreach ((array)($config['holdings'] ?? []) as $key => $h) {
                $rate = (float)($bank['rates'][$key] ?? $h['rate']);
                if ($h['resource'] === $money && !isset($open[(string)$key]) && (int)$h['term'] <= 7 && $rate > $top) {
                    $top = $rate;
                    $best = (string)$key;
                }
            }
            if ($best !== null) {
                $moves[] = new ComputerMove('invest', ['holding' => $best, 'amount' => (int)floor($surplus * 0.5)], "invests in $best");
            }
        }
        return $moves;
    }

    // ------------------------------------------------------------------ alliances and trade deals

    /**
     * Answer the invitations to an alliance, found one now and then and, as its leader, ask a friend in.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function alliances(ComputerContext $c, array $e, array $w): array
    {
        if ($c->step !== 0 || !$this->ruleset->diplomacy()['alliances'] || $w['diplomacy'] <= 0) {
            return [];
        }
        $mine = $c->view['alliance'] ?? null;
        $moves = [];
        if (is_array($mine)) {
            if ((int)$mine['leader_id'] === (int)($e['empire_id'] ?? 0) && $this->can($c, 'invite', 'create_alliance')
                && $this->chance($c, $this->eager('create_alliance', 0.08 * $w['diplomacy']))) {
                $friends = array_values(array_filter($c->targets(), static fn(array $t): bool => ($t['friend'] ?? false) && !($t['protected'] ?? false)));
                if ($friends !== []) {
                    $t = $friends[$this->dice($c, 0, count($friends) - 1)];
                    $moves[] = new ComputerMove('invite', ['empire' => (int)$t['empire_id']], 'asks ' . ($t['name'] ?? '') . ' into its alliance');
                }
            }
            return $moves;
        }
        $joined = false;
        $invites = array_values((array)($c->view['invitations'] ?? []));
        foreach ($invites as $inv) {
            if (!$joined && $this->can($c, 'join_alliance') && $this->chance($c, $this->eager('join_alliance', min(0.9, 0.3 + 0.1 * $w['diplomacy'])))) {
                $moves[] = new ComputerMove('join_alliance', ['alliance' => (int)$inv['alliance_id']], 'joins ' . ($inv['name'] ?? 'an alliance'));
                $joined = true;
            } elseif ($c->has('decline_invite') && $this->chance($c, 0.5)) {
                $moves[] = new ComputerMove('decline_invite', ['alliance' => (int)$inv['alliance_id']], 'declines an invitation');
            }
        }
        if (!$joined && $invites === [] && $this->can($c, 'create_alliance') && $this->chance($c, $this->eager('create_alliance', 0.03 * $w['diplomacy']))) {
            $base = trim((string)preg_replace('/[^A-Za-z0-9 ]+/', '', (string)($e['name'] ?? '')));
            $letters = (string)preg_replace('/[^A-Za-z0-9]/', '', $base);
            if (strlen($letters) >= 2) {
                $moves[] = new ComputerMove('create_alliance', ['name' => substr(rtrim(substr($base, 0, 22)), 0, 22) . ' League',
                    'tag' => strtoupper(substr($letters, 0, 3)) . $this->dice($c, 0, 9)], 'founds an alliance');
            }
        }
        return $moves;
    }

    // ------------------------------------------------------------------ nations: the leader's election and relations between alliances

    /**
     * In an alliance whose members vote (`diplomacy.nations`): stand now and then, and vote once in an open election (for itself
     * when it stands and is a raider or a trader, for the leader when the leader stands and it is loyal, else for the strongest of
     * the candidates, lowest id first). As its alliance's leader: answer the offers of treaties from other alliances, offer a peaceful
     * one now and then and, when it is fighting minded, declare war on another alliance. Motions of no confidence are left to people.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function nations(ComputerContext $c, array $e, array $w): array
    {
        $mine = $c->view['alliance'] ?? null;
        if ($c->step !== 0 || !$this->ruleset->nations()['enabled'] || !is_array($mine)) {
            return [];
        }
        $me = (int)($e['empire_id'] ?? 0);
        $moves = [];
        $nation = $c->view['nation'] ?? null;
        $election = is_array($nation) ? ($nation['election'] ?? null) : null;
        if (is_array($election) && !empty($nation['voting']) && $this->ruleset->nations()['election'] === 'vote') {
            $standing = (bool)($election['standing'] ?? false);
            if (!$standing && $this->can($c, 'stand_for_leader') && $this->chance($c, $this->eager('stand_for_leader', 0.08 + 0.03 * ($w['diplomacy'] + $w['attack'])))) {
                $moves[] = new ComputerMove('stand_for_leader', [], 'stands for ' . ($nation['title'] ?? 'leader'));
                $standing = true;
            }
            $candidates = array_values((array)($election['candidates'] ?? []));
            if (($election['my_vote'] ?? null) === null && $this->can($c, 'vote_leader') && $this->chance($c, $this->eager('vote_leader', 0.9))
                && ($candidates !== [] || $standing)) {
                $vote = $this->leaderVote($c, $me, $standing, (int)$mine['leader_id'], $candidates);
                if ($vote !== null) {
                    $moves[] = new ComputerMove('vote_leader', ['empire' => $vote], 'votes for its ' . ($nation['title'] ?? 'leader'));
                }
            }
        }
        if ((int)$mine['leader_id'] === $me && is_array($c->view['alliance_relations'] ?? null)) {
            array_push($moves, ...$this->relations($c, $e, $w, $mine));
        }
        return $moves;
    }

    /**
     * Who a computer player votes for: itself when it stands and plays for itself, the leader when it is loyal and the leader stands,
     * else the strongest candidate (by score; the members' scores are in the view's `members`).
     * @param list<array<string,mixed>> $candidates
     */
    private function leaderVote(ComputerContext $c, int $me, bool $standing, int $leader, array $candidates): ?int
    {
        $ids = array_map(static fn(array $x): int => (int)$x['empire_id'], $candidates);
        if ($standing && !in_array($me, $ids, true)) {
            $ids[] = $me;   // it has just stood
        }
        if ($ids === []) {
            return null;
        }
        if ($standing && in_array($c->personality, ['raider', 'trader'], true)) {
            return $me;
        }
        if (in_array($c->personality, ['builder', 'turtle'], true) && in_array($leader, $ids, true)) {
            return $leader;
        }
        $score = [];
        foreach ((array)($c->view['members'] ?? []) as $m) {
            $score[(int)$m['empire_id']] = (int)($m['score'] ?? 0);
        }
        usort($ids, static fn(int $a, int $b): int => [$score[$b] ?? 0, $a] <=> [$score[$a] ?? 0, $b]);
        return $ids[0];
    }

    /**
     * The leader's dealings with other alliances.
     * @param array<string,mixed> $e @param array<string,float|int> $w @param array<string,mixed> $mine
     * @return list<ComputerMove>
     */
    private function relations(ComputerContext $c, array $e, array $w, array $mine): array
    {
        $moves = [];
        $types = $this->ruleset->treaties();
        $related = [];
        $declared = 0;
        foreach ((array)$c->view['alliance_relations'] as $r) {
            $related[(int)$r['other_id']] = true;
            if (($r['kind'] ?? '') === 'war' && ($r['proposed_by_me'] ?? false)) {
                $declared++;
            }
            if (($r['kind'] ?? '') === 'treaty' && ($r['status'] ?? '') === 'pending' && !($r['proposed_by_me'] ?? true)) {
                $peaceful = (bool)($types[$r['type'] ?? '']['peace'] ?? false);
                $accept = $peaceful && $w['diplomacy'] > 0 && $this->can($c, 'accept_alliance_treaty')
                    && $this->chance($c, min(0.9, 0.3 + 0.12 * $w['diplomacy']));
                $name = $accept ? 'accept_alliance_treaty' : 'decline_alliance_treaty';
                if ($c->has($name)) {
                    $moves[] = new ComputerMove($name, ['relation' => (int)$r['relation_id']], $accept ? 'signs a treaty for its alliance' : 'turns a treaty down');
                }
            }
        }
        $others = array_values(array_filter((array)($c->view['alliances'] ?? []), static fn(array $a): bool =>
            (int)$a['alliance_id'] !== (int)$mine['alliance_id'] && !isset($related[(int)$a['alliance_id']])));
        if ($others === []) {
            return $moves;
        }
        $peace = [];
        foreach ($types as $key => $def) {
            if (($def['peace'] ?? false) && !isset($def['requires'])) {
                $peace[] = (string)$key;
            }
        }
        $fight = $w['attack'] * $this->aggression($c->personality);
        $maxWars = $this->ruleset->diplomacy()['max_wars'];
        if ($fight >= 4 && $this->can($c, 'declare_alliance_war') && ($maxWars === null || $declared < $maxWars)
            && $this->chance($c, $this->eager('declare_alliance_war', 0.03 * $fight))) {
            $t = $others[$this->dice($c, 0, count($others) - 1)];
            $moves[] = new ComputerMove('declare_alliance_war', ['alliance' => (int)$t['alliance_id']], 'declares war on ' . ($t['name'] ?? 'an alliance'));
        } elseif ($peace !== [] && $w['diplomacy'] >= 3 && $this->can($c, 'propose_alliance_treaty') && $this->chance($c, $this->eager('propose_alliance_treaty', 0.1 * $w['diplomacy']))) {
            $t = $others[$this->dice($c, 0, count($others) - 1)];
            $moves[] = new ComputerMove('propose_alliance_treaty', ['alliance' => (int)$t['alliance_id'], 'type' => $peace[$this->dice($c, 0, count($peace) - 1)]],
                'offers peace to ' . ($t['name'] ?? 'an alliance'));
        }
        return $moves;
    }

    /** What the empire holds of a resource or a unit. @param array<string,mixed> $e */
    private function held(array $e, string $key): int
    {
        return (int)($e['resources'][$key] ?? $e['units'][$key] ?? 0);
    }

    /** What goods are worth in money's terms. @param array<string,int|float> $goods @param array<string,mixed> $e */
    private function goodsValue(array $goods, array $e): float
    {
        $sum = 0.0;
        foreach ($goods as $key => $n) {
            $sum += (float)$n * $this->unitValue((string)$key, $e);
        }
        return $sum;
    }

    /**
     * Answer the trade deals offered to it (take one that is fair and that it can pay, decline the rest) and now and then offer a
     * friend (an ally or a treaty partner) some of what it has too much of for what it is short of, or for silver.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function deals(ComputerContext $c, array $e, array $w): array
    {
        $trade = $this->ruleset->trade();
        if ($trade === null) {
            return [];
        }
        $moves = [];
        $open = 0;
        foreach ((array)($c->view['deals'] ?? []) as $d) {
            if ($d['mine'] ?? false) {
                $open++;
                continue;
            }
            $pays = (array)$d['wants'];
            $able = true;
            foreach ($pays as $k => $n) {
                $able = $able && $this->held($e, (string)$k) >= (int)$n;
            }
            if ($trade['transport'] !== []) {
                $room = 0;
                foreach ($trade['transport'] as $unit => $carries) {
                    $room += (int)floor(((int)($e['units'][$unit] ?? 0)) * (float)$carries);
                }
                $able = $able && array_sum($pays) <= $room;   // it must carry what it sends
            }
            $fair = $this->goodsValue((array)$d['gives'], $e) >= $this->goodsValue($pays, $e) * 0.95;
            $yes = $able && $fair && $this->can($c, 'accept_deal') && $this->chance($c, 0.85);
            $name = $yes ? 'accept_deal' : 'decline_deal';
            if ($c->has($name)) {
                $moves[] = new ComputerMove($name, ['deal' => (int)$d['deal_id']], $yes ? 'takes a deal' : 'turns a deal down');
            }
        }
        if ($c->step !== 0 || !$this->can($c, 'offer_deal') || $open >= $trade['max_deals']
            || !$this->chance($c, $this->eager('offer_deal', 0.04 + 0.03 * $w['diplomacy']))) {
            return $moves;
        }
        $partners = array_values(array_filter($c->targets(), static fn(array $t): bool => ($t['friend'] ?? false) && !($t['protected'] ?? false)
            && ($t['reach'] ?? true) !== false));
        $give = null;
        $want = null;
        $surplus = 0.0;
        $lack = 0.0;
        foreach ((array)($c->view['market'] ?? []) as $resource => $p) {
            $resource = (string)$resource;
            if ($resource === $this->money()) {
                continue;
            }
            $held = (int)($e['resources'][$resource] ?? 0);
            $stock = $this->stock($resource, $e);
            if ($held > $stock['keep'] * 1.5 && ($held - $stock['keep']) * $this->unitValue($resource, $e) > $surplus) {
                $give = $resource;
                $surplus = ($held - $stock['keep']) * $this->unitValue($resource, $e);
            } elseif ($held < $stock['low'] && ($stock['target'] - $held) * $this->unitValue($resource, $e) > $lack
                && ($resource === $this->food() || $this->isNeeded($resource) || $this->burn($resource, $e) > 0)) {
                $want = $resource;
                $lack = ($stock['target'] - $held) * $this->unitValue($resource, $e);
            }
        }
        if ($give === null || $partners === []) {
            return $moves;
        }
        $count = (int)floor(($this->held($e, $give) - $this->stock($give, $e)['keep']) * 0.3);
        if ($trade['transport'] !== []) {
            $room = 0;
            foreach ($trade['transport'] as $unit => $carries) {
                $room += (int)floor(((int)($e['units'][$unit] ?? 0)) * (float)$carries);
            }
            $count = min($count, $room);   // it must be able to carry what it sends
        }
        $ask = $want ?? $this->money();
        if ($ask === null) {
            return $moves;
        }
        $back = (int)floor($count * $this->unitValue($give, $e) / $this->unitValue($ask, $e));
        if ($count >= 1 && $back >= 1) {
            $t = $partners[$this->dice($c, 0, count($partners) - 1)];
            $moves[] = new ComputerMove('offer_deal', ['target' => (int)$t['empire_id'], 'gives' => [$give => $count], 'wants' => [$ask => $back]],
                "offers $give to " . ($t['name'] ?? ''));
        }
        return $moves;
    }

    // ------------------------------------------------------------------ the ruleset's own actions

    /**
     * What the ruleset says about one action (`computer.actions`), with defaults: no weight, no target, and `never` also when the
     * weight is 0.
     * @return array{weight:?float, target:?string, never:bool}
     */
    private function hint(string $action): array
    {
        $h = $this->tuning['actions'][$action] ?? ['weight' => null, 'target' => null, 'never' => false];
        $h['never'] = $h['never'] || $h['weight'] === 0.0;
        return $h;
    }

    /**
     * Whether one of the engine's own actions may be played: the game has it and the ruleset's hint (named $hint, or as the action) does
     * not rule it out.
     */
    private function can(ComputerContext $c, string $action, ?string $hint = null): bool
    {
        return $c->has($action) && !$this->hint($hint ?? $action)['never'];
    }

    /** The chance a move is played now: $base, scaled by the hint's weight (5 leaves it as it is, 10 doubles it, 0 is never). */
    private function eager(string $hint, float $base): float
    {
        $h = $this->hint($hint);
        return $h['never'] ? 0.0 : min(1.0, $base * ($h['weight'] ?? 5.0) / 5.0);
    }

    /**
     * What a change to meters is worth: each point is $scale a hundred points of the meter's span (a meter that holds 0 to 100 is
     * worth $scale / 100 a point), a rise counts only up to the meter's top, a fall counts against it.
     * @param array<string,int|float> $changes @param array<string,mixed> $e
     */
    private function meterGain(array $changes, array $e, float $scale): float
    {
        $gain = 0.0;
        foreach ($changes as $key => $change) {
            $meter = $this->ruleset->meters()[$key] ?? null;
            if ($meter === null) {
                continue;
            }
            $change = (float)$change;
            if ($change > 0) {
                $change = min($change, max(0.0, $meter['max'] - (float)($e['meters'][$key] ?? $meter['start'])));
            }
            $gain += $change / max(1.0, $meter['max'] - $meter['min']) * $scale;
        }
        return $gain;
    }

    /**
     * What a modifier an action or a timed effect sets is worth a turn: income and production at what they make, upkeep, decay and
     * costs at what they save, growth a little more than the rest. $m is a multiplier (1.1 is 10% more) or, for a `+bonus`, what is added.
     * @param array<string,mixed> $e
     */
    private function boostValue(string $name, float $m, array $e): float
    {
        if ($name[0] === '+') {
            return 0.2 * $m;
        }
        if ($name === 'income') {
            return $m - 1;
        }
        if (str_starts_with($name, 'production.')) {
            return ($m - 1) * $this->worth(substr($name, 11), $e);
        }
        if ($name === 'food_consumption') {
            return (1 - $m) * $this->worth((string)$this->food(), $e);
        }
        if (str_starts_with($name, 'upkeep.') || str_starts_with($name, 'decay.') || in_array($name, ['wage', 'build_cost', 'unit_cost', 'exposure'], true)) {
            return (1 - $m) * 0.5;
        }
        return ($m - 1) * ($name === 'growth' ? 0.5 : 0.3);
    }

    /**
     * What an action's timed effects are worth, each as its modifier lasts: an hour counts once, four hours or more four times.
     * @param list<array<string,mixed>> $effects @param array<string,mixed> $e
     */
    private function effectsValue(array $effects, array $e): float
    {
        $v = 0.0;
        foreach ($effects as $fx) {
            $v += 0.05 + $this->boostValue((string)$fx['modifier'], (float)$fx['value'], $e) * min(4.0, max(1.0, (float)($fx['minutes'] ?? 60) / 60));
        }
        return $v;
    }

    /**
     * Whom an action that needs a target may be played on, as its hint says: a `rival` is one it may act on as on an enemy (not under
     * protection, in range, no friend, within reach; picked as for ops), an `ally` an ally or treaty partner and `any` any other empire;
     * the last two skip an empire under protection unless the action may be used then. Null when there is none, or the hint names no one.
     * @param array<string,mixed> $e @param array<string,mixed> $def
     * @return ?array<string,mixed>
     */
    private function targetFor(ComputerContext $c, array $e, array $def, ?string $who): ?array
    {
        if ($who === 'rival') {
            return $this->pickTarget($c, $e, false);
        }
        $pool = [];
        foreach ($who === null ? [] : $c->targets() as $t) {
            if (($def['in_protection'] || !($t['protected'] ?? false)) && ($t['reach'] ?? true) !== false && ($who === 'any' || ($t['friend'] ?? false))) {
                $pool[] = $t;
            }
        }
        return $pool === [] ? null : $pool[$this->dice($c, 0, count($pool) - 1)];
    }

    /**
     * One of the ruleset's own actions, now and then. An action that needs a target is played only when the ruleset's `computer.actions`
     * hint names whom it may be played on (and one is to be found); `never` and `requires` ones are not played. The hint's `weight` scales
     * what the action gives, or, for one that gives nothing the strategy can read, is worth 25 in money's terms a turn.
     * @param array<string,mixed> $e
     * @return list<ComputerMove>
     */
    private function ownActions(ComputerContext $c, array $e, float $skill, int $budget): array
    {
        if (!$c->has('act') || !$this->chance($c, 0.5)) {
            return [];
        }
        $options = [];
        $targets = [];
        foreach ($this->ruleset->rulesetActions() as $key => $def) {
            $hint = $this->hint((string)$key);
            $needsTarget = in_array('target', $def['params'], true);
            $turns = (int)max($def['turns']);
            $affordable = true;
            foreach ($def['cost'] as $resource => $amount) {
                $affordable = $affordable && (int)($e['resources'][$resource] ?? 0) >= (int)ceil($amount) * 3;
            }
            if ($hint['never'] || ($needsTarget && $hint['target'] === null) || $def['requires'] !== null || $def['on_out'] || !$affordable || $turns > $budget
                || ($needsTarget && !$def['in_protection'] && (int)($e['protected_turns'] ?? 0) > 0)) {
                continue;
            }
            $gain = 0.0;
            foreach ($def['gives'] as $resource => $amount) {
                $gain += (float)$amount * $this->worth((string)$resource, $e);
            }
            $gain += $this->meterGain($def['meters'], $e, 200.0) + $this->effectsValue($def['effects'], $e) * 100;
            $gain += $def['convert'] !== null ? 30.0 : 0.0;
            if ($hint['weight'] !== null) {
                $gain = $gain > 0 ? $gain * $hint['weight'] : $hint['weight'] * 25.0;
            }
            $gain -= $this->priceOf($def['cost']) - 1;
            if ($gain <= 0) {
                continue;
            }
            if ($needsTarget) {
                $target = $this->targetFor($c, $e, $def, $hint['target']);
                if ($target === null) {
                    continue;
                }
                $targets[(string)$key] = (int)$target['empire_id'];
            }
            $options[(string)$key] = $gain / max(1, $turns);
        }
        $key = $this->choose($c, $options, $skill);
        if ($key === null) {
            return [];
        }
        $def = $this->ruleset->rulesetActions()[$key];
        $params = ['action' => $key];
        if (isset($targets[$key])) {
            $params['target'] = $targets[$key];
        }
        if (in_array('item', $def['params'], true) && $def['items'] !== []) {
            $params['item'] = (string)$def['items'][$this->dice($c, 0, count($def['items']) - 1)];
        }
        if (in_array('amount', $def['params'], true)) {
            // with no cost to size it by (a ruleset class prices it), it asks for one, not the most the action allows
            $priced = array_filter($def['cost'], static fn($v): bool => $v > 0) !== [];
            $params['amount'] = $priced ? max(1, $this->howMany($def['cost'], $def['max_amount'], $e, 0.25)) : 1;
        }
        return [new ComputerMove('act', $params, $key)];
    }

    // ------------------------------------------------------------------ ordinary turns

    /**
     * The action the ruleset's own `autoplay` rules name for an empire in this state (the first rule whose `below` holds, or has none):
     * what the ruleset itself plays for turns nobody spends. A ruleset class that picks its own does not show here.
     * @param array<string,mixed> $e
     */
    private function autoplayAction(array $e): ?string
    {
        $rules = $this->ruleset->feature('autoplay');
        foreach (is_array($rules) ? $rules : [] as $rule) {
            $short = !isset($rule['below']);
            foreach ((array)($rule['below'] ?? []) as $resource => $amount) {
                $short = $short || (int)($e['resources'][$resource] ?? 0) < $amount;
            }
            if ($short && isset($rule['action'])) {
                return (string)$rule['action'];
            }
        }
        return null;
    }

    /**
     * What a focus action is worth one turn, from what the engine reads of it: its `boost` (modifiers of the tick it runs in),
     * `explore`, `meters`, timed `effects`, and being the one the ruleset's `autoplay` names. 0 when it gives the strategy nothing to read.
     * @param array<string,mixed> $def @param array<string,mixed> $e @param array<string,float|int> $w
     */
    private function focusValue(string $key, array $def, array $e, array $w, ?string $auto): float
    {
        $v = $key === $auto ? 0.3 : 0.0;
        foreach ((array)($def['boost'] ?? []) as $name => $mult) {
            $v += $this->boostValue((string)$name, (float)$mult, $e);
        }
        if (isset($def['explore'])) {
            $v += 0.9 + 0.12 * $w['land'] + ((int)($e['free_land']['total'] ?? 99) < 5 ? 0.6 : 0.0);
        }
        return $v + $this->meterGain((array)($def['meters'] ?? []), $e, 2.0) + $this->effectsValue((array)($def['effects'] ?? []), $e);
    }

    /**
     * Spend a slice of the budget on a focus action: the one that suits what the empire needs. A ruleset's `computer.actions` hint may
     * rule an action out (`never`), scale what it is worth (`weight`), or, for one the strategy can read nothing of (a class's own
     * rules, such as a day of harvest), give it a worth of the weight times a plain turn's.
     * @param array<string,mixed> $e @param array<string,float|int> $w
     * @return list<ComputerMove>
     */
    private function turns(ComputerContext $c, array $e, array $w, float $skill, int $budget): array
    {
        if (!$c->has('turns') || $this->ruleset->turnModel() !== TurnModel::DailyTurns || (int)($e['turns'] ?? 0) < 1
            || DayClock::of($this->ruleset)?->tick === false) {   // no tick (pace.clock.tick): `turns` is refused, the economy runs nightly
            return [];
        }
        $slice = max(1, min($budget, (int)ceil($c->turnBudget / self::SLICES), (int)$e['turns'], 100));
        $actions = $this->ruleset->actions();
        $auto = $this->autoplayAction($e);
        $plain = 0.2;
        $scores = ['' => $plain];   // an ordinary turn, with no focus
        foreach ($actions as $key => $def) {
            $hint = $this->hint((string)$key);
            $cost = max(1, (int)($def['turns'] ?? 1));
            $affordable = true;
            foreach ((array)($def['cost'] ?? []) as $resource => $amount) {
                $affordable = $affordable && (int)($e['resources'][$resource] ?? 0) >= (int)$amount;
            }
            if ($hint['never'] || !$affordable || $cost > $slice) {
                continue;
            }
            $v = $this->focusValue((string)$key, $def, $e, $w, $auto);
            if ($hint['weight'] !== null) {
                $v = $v > 0 ? $v * $hint['weight'] : $hint['weight'] * $plain;
            }
            $v -= $this->priceOf((array)($def['cost'] ?? [])) / 400;
            $scores[(string)$key] = $v / $cost;
        }
        $pick = (string)$this->choose($c, $scores, $skill);
        $times = $pick === '' ? $slice : max(1, intdiv($slice, max(1, (int)($actions[$pick]['turns'] ?? 1))));
        if ($pick !== '') {
            foreach ((array)($actions[$pick]['cost'] ?? []) as $resource => $amount) {
                if ($amount > 0) {
                    $times = max(1, min($times, intdiv((int)($e['resources'][$resource] ?? 0), (int)ceil($amount))));
                }
            }
        }
        return [new ComputerMove('turns', ['action' => $pick, 'times' => min(100, $times)], $pick === '' ? 'a plain turn' : $pick)];
    }
}

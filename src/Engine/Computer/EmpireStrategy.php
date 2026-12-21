<?php

declare(strict_types=1);

namespace RealmForge\Engine\Computer;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Core\ComputerStrategy;
use RealmForge\Engine\DayClock;
use RealmForge\Engine\Empire;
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
 */
final class EmpireStrategy implements ComputerStrategy
{
    public const ACTIVITIES = ['build', 'land', 'army', 'market', 'ops', 'attack', 'diplomacy'];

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
     * the parameters it must give. Gifts, aid, deals, messages, alliances and abdication are not here.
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
        'propose_treaty' => ['description' => 'Offer the empire `target` a treaty of the type `type`.', 'required' => ['target', 'type']],
        'accept_treaty' => ['description' => 'Accept the treaty with the id `treaty` that was offered to you.', 'required' => ['treaty']],
        'decline_treaty' => ['description' => 'Decline the treaty with the id `treaty` that was offered to you.', 'required' => ['treaty']],
    ];

    /** @var array{strategy:?string, aggression:float, personalities:array<string,array{aggression:?float, priorities:array<string,float>}>, build_order:list<string>, unit_order:list<string>, names:array{players:list<string>, empires:list<string>}, actions:array<string,array{weight:?float, target:?string, never:bool}>} */
    private array $tuning;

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
            array_push($moves, ...$this->housekeeping($c, $e), ...$this->diplomacy($c, $e, $w), ...$this->market($c, $e, $w, $skill),
                ...$this->build($c, $e, $w, $skill), ...$this->land($c, $e, $w, $skill), ...$this->army($c, $e, $w, $skill),
                ...$this->learn($c, $e, $w));
        }
        // what costs turns: attacks and ops first, while the budget allows, then the ordinary turns
        if ($budget > 0 && $c->step === 0) {
            [$fight, $spent] = $this->attacks($c, $e, $w, $skill, $budget);
            $budget -= $spent;
            [$ops, $spentOps] = $this->ops($c, $e, $w, $skill, $budget);
            $budget -= $spentOps;
            array_push($moves, ...$fight, ...$ops, ...$this->ownActions($c, $e, $skill, $budget));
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

    /** About how many turns the empire's food lasts. @param array<string,mixed> $e */
    private function foodTurns(array $e): float
    {
        $food = $this->food();
        if ($food === null) {
            return 999.0;
        }
        $need = (float)($e['population'] ?? 0) * (float)($this->ruleset->population()['food_per_person'] ?? 1);
        foreach ($this->ruleset->units() as $k => $def) {
            $need += (float)($def['food'] ?? 0) * (int)($e['units'][$k] ?? 0);
        }
        return $need <= 0 ? 999.0 : (int)($e['resources'][$food] ?? 0) / $need;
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
        $type = $this->choose($c, $scores, $skill);
        $price = max(1, (int)(array_values((array)$afford['each'])[0] ?? 1));
        $acres = min((int)$afford['max'], (int)floor($this->cash($e) * $this->share($c, 0.1 + 0.05 * $w['land']) / $price));
        return $type === null || $acres < 1 ? [] : [new ComputerMove('buy_land', ['land_type' => $type, 'acres' => $acres], 'buys land')];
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
        // a few agents and mages for the ops it means to cast
        if ($w['ops'] > 0 && $this->ruleset->ops() !== []) {
            foreach (['agent', 'mage'] as $role) {
                $keys = $this->unitsOfRole($role);
                $have = 0;
                foreach ($keys as $k) {
                    $have += (int)($e['units'][$k] ?? 0);
                }
                if ($keys !== [] && $have < 3) {
                    $k = $keys[0];
                    $n = min(3 - $have, (int)($afford[$k]['max'] ?? 0), $this->howMany((array)$this->ruleset->units()[$k]['cost'], 3, $e, 0.1));
                    if ($n > 0) {
                        $moves[] = new ComputerMove('train', ['unit' => $k, 'count' => $n], "trains a $role");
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
        $food = $this->food();
        $goods = (array)($e['afford']['goods'] ?? []);
        // buy food when it runs short
        if ($food !== null && $c->has('market_buy') && isset($goods[$food]) && $this->foodTurns($e) < 8 && (int)$goods[$food]['max'] > 0) {
            $need = (float)($e['population'] ?? 0) * (float)($this->ruleset->population()['food_per_person'] ?? 1) * 12;
            $moves[] = new ComputerMove('market_buy', ['resource' => $food, 'amount' => max(1, min((int)$goods[$food]['max'], (int)ceil($need)))], 'buys food');
        }
        // sell what it holds far more of than it needs, as far as the market takes it
        if ($c->has('market_sell') && $this->chance($c, 0.08 * $w['market'] * $skill + 0.05)) {
            foreach ($prices as $resource => $p) {
                $resource = (string)$resource;
                $held = (int)($e['resources'][$resource] ?? 0);
                $keep = $resource === $food ? 30.0 * (float)($e['population'] ?? 0) + 200 : 400.0;
                if ($resource === $this->money() || (int)($p['sell'] ?? 0) < 1 || $held <= $keep * 1.5
                    || (int)($p['stock'] ?? 0) >= (int)($p['max_stock'] ?? 0)) {
                    continue;
                }
                $amount = (int)min(floor(($held - $keep) * 0.5), max(0, (int)$p['max_stock'] - (int)$p['stock']));
                if ($amount > 0) {
                    $moves[] = new ComputerMove('market_sell', ['resource' => $resource, 'amount' => $amount], 'sells a surplus');
                    break;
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
        foreach ($ops as $key => $def) {
            $agents = 0;
            foreach ($this->unitsOfRole((string)($def['agent'] ?? '')) as $k) {
                $agents += (int)($e['units'][$k] ?? 0);
            }
            $affordable = true;
            foreach ((array)($def['cost'] ?? []) as $resource => $amount) {
                $affordable = $affordable && (int)($e['resources'][$resource] ?? 0) >= (int)$amount * 2;
            }
            if ($agents < 1 || !$affordable || self::opTurns($def) > $budget || ($def['target'] ?? 'enemy') === 'raiders') {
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
     * @return ?array<string,mixed>
     */
    private function pickTarget(ComputerContext $c, array $e, bool $attack): ?array
    {
        $mine = max(1, (int)($e['score'] ?? 1));
        $options = [];
        foreach ($c->targets() as $t) {
            if (!($t['protected'] ?? false) && !($t['range'] ?? false) && !($t['friend'] ?? false) && ($t['reach'] ?? true) !== false) {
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
            $target = $type === null ? null : $this->pickTarget($c, $e, true);
            if ($type === null || $target === null) {
                break;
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

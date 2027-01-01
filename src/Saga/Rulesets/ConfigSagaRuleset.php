<?php

declare(strict_types=1);

namespace RealmForge\Saga\Rulesets;

use RealmForge\Core\MapSpec;
use RealmForge\Core\Random;
use RealmForge\Rulesets\ConfigFamilySections;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Saga\CharacterState;
use RealmForge\Saga\Combatant;
use RealmForge\Saga\CombatAction;
use RealmForge\Saga\CombatResult;
use RealmForge\Saga\CombatState;
use RealmForge\Saga\DayContext;
use RealmForge\Saga\DayReport;
use RealmForge\Saga\RoundOutcome;

/**
 * A Saga ruleset that runs entirely from its config file. Most games need little more; one with rules of its own extends this class
 * (rulesets/<key>/src/<Class>.php, named by the manifest's "class") and overrides the hooks it needs.
 *
 * The config is checked by SagaRulesetSchema when the ruleset is built, so every accessor can trust what it reads and only has to fill
 * in the defaults. The default hooks are the plain game, and every number in them comes from the config:
 * - a character begins at level 1 with the starting stats, the choices' bonuses, full hit points, the starting gold and place;
 * - a blow hits by a chance that follows one stat and does damage that follows another, less the target's guard (see combat()), and the
 *   buffs of the two fighters scale it; the gear a character wears adds to its stats;
 * - a new day refills the budgets, heals, lets the dead rise when `day.revive` says so, drops the buffs that do not last, and rolls the
 *   bank's interest;
 * - dying costs a share of gold and experience, a restart keeps the choices and grows the legacy, and the score is points for levels
 *   and gold;
 * - the round goes on until the admin or the clock ends it.
 */
class ConfigSagaRuleset implements SagaRulesetInterface
{
    use ConfigFamilySections;

    /** @var array<string,mixed> */
    protected readonly array $config;

    /** @throws InvalidRulesetException when the config is not a whole, sound Saga game */
    public function __construct(array $config)
    {
        $problems = (new SagaRulesetSchema())->validate($config);
        if ($problems !== []) {
            throw new InvalidRulesetException((string)($config['key'] ?? '?'), $problems);
        }
        $this->config = $config;
    }

    public function key(): string
    {
        return (string)$this->config['key'];
    }

    public function name(): string
    {
        return (string)$this->config['name'];
    }

    public function family(): string
    {
        return 'saga';
    }

    // ------------------------------------------------------------------ data

    public function day(): array
    {
        $d = $this->config['day'];
        return ['hour' => (int)$d['hour'], 'length_hours' => (int)($d['length_hours'] ?? 24),
            'heal_percent' => (int)($d['heal_percent'] ?? 100), 'revive' => (bool)($d['revive'] ?? true)];
    }

    public function budgets(): array
    {
        $out = [];
        foreach ($this->config['budgets'] as $key => $def) {
            $perDay = (int)$def['per_day'];
            $out[(string)$key] = ['per_day' => $perDay, 'carry' => (bool)($def['carry'] ?? false), 'max' => (int)($def['max'] ?? $perDay)];
        }
        return $out;
    }

    public function stats(): array
    {
        $out = [];
        foreach ($this->config['stats'] as $key => $def) {
            $out[(string)$key] = ['min' => (int)($def['min'] ?? 1), 'max' => (int)($def['max'] ?? 99), 'start' => (int)$def['start']];
        }
        return $out;
    }

    public function health(): array
    {
        $h = $this->config['health'];
        return ['base' => (int)$h['base'], 'per_level' => (int)($h['per_level'] ?? 0), 'per_stat' => self::ints($h['per_stat'] ?? [])];
    }

    public function classes(): array
    {
        return self::options($this->config['classes'] ?? []);
    }

    public function origins(): array
    {
        $out = [];
        foreach (is_array($this->config['origins'] ?? null) ? $this->config['origins'] : [] as $group => $options) {
            $out[(string)$group] = self::options($options);
        }
        return $out;
    }

    /** @return array<string,array<string,array{stats:array<string,int>, budgets:array<string,int>}>> every choice group, class first */
    private function choiceGroups(): array
    {
        $classes = $this->classes();
        return ($classes === [] ? [] : ['class' => $classes]) + $this->origins();
    }

    public function newCharacterChoices(): array
    {
        return array_map(static fn(array $options): array => array_keys($options), $this->choiceGroups());
    }

    public function levels(): array
    {
        $l = $this->config['levels'];
        $xp = array_map('intval', array_values($l['xp']));
        return ['xp' => $xp, 'max' => count($xp), 'points' => (int)($l['points'] ?? 0)];
    }

    public function itemTypes(): array
    {
        $out = [];
        foreach (is_array($this->config['item_types'] ?? null) ? $this->config['item_types'] : [] as $key => $def) {
            $out[(string)$key] = ['slot' => isset($def['slot']) ? (string)$def['slot'] : null, 'stack' => (int)($def['stack'] ?? 1),
                'limit' => isset($def['limit']) ? (int)$def['limit'] : null];
        }
        return $out;
    }

    public function items(): array
    {
        $out = [];
        foreach (is_array($this->config['items'] ?? null) ? $this->config['items'] : [] as $key => $def) {
            $out[(string)$key] = ['type' => (string)$def['type'], 'price' => (int)$def['price'], 'min_level' => (int)($def['min_level'] ?? 1),
                'bonus' => self::ints($def['bonus'] ?? []), 'heal' => (int)($def['heal'] ?? 0), 'buff' => isset($def['buff']) ? (string)$def['buff'] : null];
        }
        return $out;
    }

    public function monsters(): array
    {
        $out = [];
        foreach (is_array($this->config['monsters'] ?? null) ? $this->config['monsters'] : [] as $key => $def) {
            $gold = array_values($def['gold'] ?? [0, 0]);
            $out[(string)$key] = ['level' => (int)$def['level'], 'hp' => (int)$def['hp'], 'stats' => self::ints($def['stats'] ?? []),
                'xp' => (int)($def['xp'] ?? 0), 'gold' => [(int)$gold[0], (int)$gold[1]]];
        }
        return $out;
    }

    public function buffs(): array
    {
        $out = [];
        foreach (is_array($this->config['buffs'] ?? null) ? $this->config['buffs'] : [] as $key => $def) {
            $mods = [];
            foreach ($def['mods'] ?? [] as $name => $value) {
                $mods[(string)$name] = is_int($value) ? $value : (float)$value;
            }
            $out[(string)$key] = ['rounds' => (int)($def['rounds'] ?? -1), 'mods' => $mods, 'survives_day' => (bool)($def['survives_day'] ?? false)];
        }
        return $out;
    }

    public function places(): array
    {
        $out = [];
        foreach ($this->config['places'] as $key => $def) {
            $out[(string)$key] = ['actions' => array_map('strval', $def['actions'] ?? []), 'links' => array_map('strval', $def['links'] ?? []),
                'monsters' => array_map('strval', $def['monsters'] ?? []), 'sells' => array_map('strval', $def['sells'] ?? []),
                'for' => (string)($def['for'] ?? 'living'), 'cost' => self::ints($def['cost'] ?? [])];
        }
        return $out;
    }

    public function map(): ?array
    {
        return isset($this->config['map']) ? MapSpec::normalize($this->config['map']) : null;
    }

    public function characters(): array
    {
        $c = $this->config['characters'];
        return ['place' => (string)$c['place'], 'gold' => (int)($c['gold'] ?? 0)];
    }

    public function combat(): array
    {
        $h = $this->config['combat']['hit'];
        $d = $this->config['combat']['damage'];
        $cost = self::ints($this->config['combat']['cost'] ?? []);
        return [
            'hit' => ['base' => (int)$h['base'], 'stat' => isset($h['stat']) ? (string)$h['stat'] : null, 'per_point' => (int)($h['per_point'] ?? 0),
                'min' => (int)($h['min'] ?? 5), 'max' => (int)($h['max'] ?? 95)],
            'damage' => ['stat' => (string)$d['stat'], 'low' => (int)($d['low'] ?? 100), 'high' => (int)($d['high'] ?? 100),
                'guard_stat' => isset($d['guard_stat']) ? (string)$d['guard_stat'] : null, 'guard' => (int)($d['guard'] ?? 0),
                'least' => (int)($d['least'] ?? 1)],
            'cost' => $cost,
            'flee' => (int)($this->config['combat']['flee'] ?? 0),
        ];
    }

    public function pvp(): ?array
    {
        $p = $this->config['pvp'] ?? null;
        if (!is_array($p)) {
            return null;
        }
        return ['cost' => self::ints($p['cost'] ?? []), 'level_range' => (int)($p['level_range'] ?? 2), 'min_level' => (int)($p['min_level'] ?? 1),
            'protect_seconds' => (int)($p['protect_seconds'] ?? 0), 'max_rounds' => (int)($p['max_rounds'] ?? 30),
            'gold_percent' => (int)($p['gold_percent'] ?? 10), 'xp_percent' => (int)($p['xp_percent'] ?? 10)];
    }

    public function economy(): array
    {
        $e = is_array($this->config['economy'] ?? null) ? $this->config['economy'] : [];
        $bank = $e['bank'] ?? null;
        $loans = $e['loans'] ?? null;
        $lottery = $e['lottery'] ?? null;
        return [
            'shop' => ['sell_percent' => (int)($e['shop']['sell_percent'] ?? 50)],
            'bank' => !is_array($bank) ? null : ['interest_min' => (int)($bank['interest_min'] ?? 0), 'interest_max' => (int)($bank['interest_max'] ?? $bank['interest_min'] ?? 0),
                'cap' => isset($bank['cap']) ? (int)$bank['cap'] : null, 'debt' => (bool)($bank['debt'] ?? true),
                'needs_spent' => is_array($bank['needs_spent'] ?? null) ? ['budget' => (string)$bank['needs_spent']['budget'], 'left' => (int)$bank['needs_spent']['left']] : null],
            'loans' => !is_array($loans) ? null : ['max' => (int)$loans['max'], 'interest_percent' => (int)($loans['interest_percent'] ?? 0)],
            'lottery' => !is_array($lottery) ? null : ['ticket' => (int)$lottery['ticket'], 'prize_percent' => (int)($lottery['prize_percent'] ?? 100)],
        ];
    }

    public function death(): array
    {
        $d = is_array($this->config['death'] ?? null) ? $this->config['death'] : [];
        return ['gold_lost_percent' => (int)($d['gold_lost_percent'] ?? 0), 'xp_lost_percent' => (int)($d['xp_lost_percent'] ?? 0)];
    }

    public function cycle(): ?array
    {
        return is_array($this->config['cycle'] ?? null) ? ['points' => (int)($this->config['cycle']['points'] ?? 1)] : null;
    }

    public function groups(): ?array
    {
        $g = $this->config['groups'] ?? null;
        return is_array($g) ? ['kind' => (string)$g['kind'], 'max_size' => (int)($g['max_size'] ?? 10)] : null;
    }

    public function scoring(): array
    {
        $s = is_array($this->config['score'] ?? null) ? $this->config['score'] : [];
        return ['level' => (int)($s['level'] ?? 100), 'gold_per_point' => isset($s['gold_per_point']) ? (int)$s['gold_per_point'] : null];
    }

    // ------------------------------------------------------------------ hooks

    public function newCharacter(array $choices): CharacterState
    {
        $picked = [];
        $groups = $this->choiceGroups();
        foreach ($groups as $group => $options) {
            $option = $choices[$group] ?? null;
            if (!is_string($option) || !isset($options[$option])) {
                throw new \InvalidArgumentException("The choice '$group' must be one of " . implode(', ', array_keys($options)));
            }
            $picked[$group] = $option;
        }
        $stats = [];
        foreach ($this->stats() as $key => $def) {
            $value = $def['start'];
            foreach ($picked as $group => $option) {
                $value += $groups[$group][$option]['stats'][$key] ?? 0;
            }
            $stats[$key] = max($def['min'], min($def['max'], $value));
        }
        $budgets = [];
        foreach ($this->budgets() as $key => $def) {
            $budgets[$key] = $this->perDay($key, $def['per_day'], $picked);
        }
        $start = $this->characters();
        $state = new CharacterState(1, 0, $stats, 0, $start['gold'], 0, $start['place'], $budgets, $picked);
        return $state->with(['hp' => $this->maxHp($state)]);
    }

    public function maxHp(CharacterState $s): int
    {
        $h = $this->health();
        $hp = $h['base'] + $h['per_level'] * ($s->level - 1);
        $stats = $this->effective($s);
        foreach ($h['per_stat'] as $stat => $per) {
            $hp += $per * ($stats[$stat] ?? 0);
        }
        return max(1, $hp);
    }

    public function combatant(CharacterState $s): Combatant
    {
        return new Combatant($this->effective($s), max(0, $s->hp), $s->buffs);
    }

    public function advance(CharacterState $s, int $xp): CharacterState
    {
        if ($xp < 0) {
            throw new \InvalidArgumentException('Experience is gained, never taken: use defeat() for what dying costs');
        }
        $levels = $this->levels();
        $total = $s->xp + $xp;
        $level = $s->level;
        $points = $s->points;
        while ($level < $levels['max'] && $total >= $levels['xp'][$level]) {
            $level++;
            $points += $levels['points'];
        }
        $grown = $s->with(['xp' => $total, 'level' => $level, 'points' => $points]);
        return $this->withNewHp($s, $grown);
    }

    public function spend(CharacterState $s, array $points): CharacterState
    {
        $stats = $s->stats;
        $spent = 0;
        foreach ($points as $stat => $amount) {
            $stats[$stat] = ($stats[$stat] ?? 0) + $amount;
            $spent += $amount;
        }
        $grown = $s->with(['stats' => $stats, 'points' => $s->points - $spent]);
        return $this->withNewHp($s, $grown);
    }

    public function attack(CombatState $c, CombatAction $a, Random $random): CombatResult
    {
        if ($a->kind !== CombatAction::ATTACK) {
            throw new \InvalidArgumentException("The action '{$a->kind}' is not one this ruleset knows");
        }
        [$own, $other] = match ($a->side) {
            CombatAction::PARTY => [$c->party, $c->foes],
            CombatAction::FOES => [$c->foes, $c->party],
            default => throw new \InvalidArgumentException("The side '{$a->side}' is not in the fight"),
        };
        $attacker = $own[$a->actor] ?? throw new \InvalidArgumentException('That actor is not in the fight');
        $target = $other[$a->target] ?? throw new \InvalidArgumentException('That target is not in the fight');
        $rules = $this->combat();
        $hit = $rules['hit'];
        $chance = $hit['base'];
        if ($hit['stat'] !== null) {
            $chance += $hit['per_point'] * ($attacker->stat($hit['stat']) - $target->stat($hit['stat']));
        }
        $chance = max($hit['min'], min($hit['max'], $chance));
        // the chance to hit is rolled first; a miss uses one die and a hit two, the second for the damage
        if ($random->between(1, 100) > $chance) {
            return new CombatResult(false, 0, $target->hp, $target->hp <= 0);
        }
        $d = $rules['damage'];
        // what the buffs of the two fighters do: the blow starts from the attacker's attack (and the enemy_attack the target's buffs put on it),
        // the guard is the target's defense (and the attacker's enemy_defense), and the damage that is left is scaled last
        $raw = $attacker->stat($d['stat']) * $random->between($d['low'], $d['high']) / 100 * $this->factor($attacker, 'attack') * $this->factor($target, 'enemy_attack');
        $guard = $d['guard_stat'] === null ? 0.0
            : $target->stat($d['guard_stat']) * $d['guard'] / 100 * $this->factor($target, 'defense') * $this->factor($attacker, 'enemy_defense');
        $scale = $this->factor($attacker, 'damage') * $this->factor($target, 'enemy_damage');
        $damage = $scale <= 0 ? 0 : max($d['least'], (int)floor(($raw - $guard) * $scale));
        $left = max(0, $target->hp - $damage);
        return new CombatResult(true, $damage, $left, $left === 0);
    }

    public function regen(Combatant $c): int
    {
        $gain = 0;
        foreach (array_keys($c->buffs) as $key) {
            $gain += (int)($this->buffs()[$key]['mods']['regen'] ?? 0);
        }
        return $gain;
    }

    public function flee(CombatState $c, Random $random): bool
    {
        return $random->between(1, 100) <= $this->combat()['flee'];
    }

    public function reward(CharacterState $s, string $monster, Random $random): array
    {
        $m = $this->monsters()[$monster] ?? throw new \InvalidArgumentException("There is no monster called '$monster'");
        [$low, $high] = $m['gold'];
        // a whole number from $low to $high, every one as likely as the next
        return ['xp' => $m['xp'], 'gold' => min($high, (int)floor($random->between($low, $high + 1)))];
    }

    public function duelPrize(CharacterState $winner, CharacterState $loser): array
    {
        $pvp = $this->pvp();
        if ($pvp === null) {
            return ['gold' => 0, 'xp' => 0];
        }
        return ['gold' => intdiv(max(0, $loser->gold) * $pvp['gold_percent'], 100), 'xp' => intdiv($loser->xp * $pvp['xp_percent'], 100)];
    }

    public function daily(CharacterState $s, DayContext $ctx): DayReport
    {
        $notes = [];
        $day = $this->day();
        $max = $this->maxHp($s);
        $alive = $s->alive;
        $hp = $s->hp;
        if (!$alive && $day['revive']) {
            $alive = true;
            $hp = $max;
            $notes[] = ['key' => 'revived', 'params' => []];
        } elseif ($alive && $hp < $max) {
            $gain = min($max - $hp, (int)ceil($max * $day['heal_percent'] / 100));
            $hp += $gain;
            if ($gain > 0) {
                $notes[] = ['key' => 'healed', 'params' => ['hp' => $gain]];
            }
        }

        $budgets = [];
        foreach ($this->budgets() as $key => $def) {
            $perDay = $this->perDay($key, $def['per_day'], $s->choices);
            $left = $s->budgets[$key] ?? 0;
            $budgets[$key] = $def['carry'] ? max($left, min($def['max'], $left + $perDay)) : $perDay;
        }

        $buffs = array_filter($s->buffs, fn(string $key): bool => $this->buffs()[$key]['survives_day'] ?? false, ARRAY_FILTER_USE_KEY);

        $bank = $s->bank;
        $interest = $this->economy()['bank'];
        if ($interest !== null) {
            $rate = (int)round($ctx->random->between($interest['interest_min'], $interest['interest_max']));
            $rule = $interest['needs_spent'];
            if (($interest['cap'] !== null && $bank >= $interest['cap'])
                || ($bank >= 0 && $rule !== null && ($s->budgets[$rule['budget']] ?? 0) > $rule['left'])
                || ($bank < 0 && !$interest['debt'])) {
                $rate = 0;
            }
            $change = (int)($bank * $rate / 100);
            if ($change !== 0) {
                $bank += $change;
                $notes[] = ['key' => 'interest', 'params' => ['rate' => $rate, 'amount' => $change]];
            }
        }

        $place = $this->placeFor($s->place, $alive);

        return new DayReport($s->with(['hp' => $hp, 'alive' => $alive, 'budgets' => $budgets, 'buffs' => $buffs, 'bank' => $bank, 'place' => $place]), $notes);
    }

    public function defeat(CharacterState $s): CharacterState
    {
        $death = $this->death();
        $floor = $this->levels()['xp'][$s->level - 1] ?? 0;
        return $s->with(['hp' => 0, 'alive' => false, 'gold' => $s->gold - intdiv($s->gold * $death['gold_lost_percent'], 100),
            'xp' => max($floor, $s->xp - intdiv($s->xp * $death['xp_lost_percent'], 100)), 'place' => $this->placeFor($s->place, false)]);
    }

    public function restart(CharacterState $s): CharacterState
    {
        $cycle = $this->cycle() ?? throw new \LogicException('This ruleset has no cycle to begin again');
        $legacy = $s->legacy;
        $legacy['cycles'] = ($legacy['cycles'] ?? 0) + 1;
        $legacy['points'] = ($legacy['points'] ?? 0) + $cycle['points'];
        return $this->newCharacter($s->choices)->with(['legacy' => $legacy]);
    }

    public function score(CharacterState $s): int
    {
        $score = $this->scoring();
        return $s->level * $score['level'] + ($score['gold_per_point'] === null ? 0 : intdiv($s->gold + $s->bank, $score['gold_per_point']));
    }

    public function roundEnd(array $characters): ?RoundOutcome
    {
        return null;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * A character's stats with what its worn items add (never under 0): the stats a fight and its hit points are worked out from.
     * @return array<string,int>
     */
    protected function effective(CharacterState $s): array
    {
        $stats = $s->stats;
        $items = $this->items();
        foreach ($s->equipment as $item) {
            foreach ($items[$item]['bonus'] ?? [] as $stat => $bonus) {
                $stats[$stat] = max(0, ($stats[$stat] ?? 0) + $bonus);
            }
        }
        return $stats;
    }

    /** The product of one multiplier over a fighter's buffs: 1 when none of them changes it. */
    private function factor(Combatant $c, string $mod): float
    {
        $product = 1.0;
        foreach (array_keys($c->buffs) as $key) {
            $product *= (float)($this->buffs()[$key]['mods'][$mod] ?? 1);
        }
        return $product;
    }

    /**
     * $after, with the hit points a living character's most gained between the two added to its hit points, so a level or a stat point
     * is felt at once and not only after a night's rest.
     */
    private function withNewHp(CharacterState $before, CharacterState $after): CharacterState
    {
        return $before->alive ? $after->with(['hp' => $before->hp + max(0, $this->maxHp($after) - $this->maxHp($before))]) : $after;
    }

    /**
     * Where a character stands once it is alive or dead: where it is when that place admits it, otherwise the first place for the dead
     * (then one for both) for the dead, and where a new character starts for the living.
     */
    private function placeFor(?string $place, bool $alive): ?string
    {
        $places = $this->places();
        $for = $places[$place ?? '']['for'] ?? null;
        if ($for !== null && ($for === 'both' || $for === ($alive ? 'living' : 'dead'))) {
            return $place;
        }
        if ($alive) {
            return $this->characters()['place'];
        }
        foreach (['dead', 'both'] as $wanted) {
            foreach ($places as $key => $def) {
                if ($def['for'] === $wanted) {
                    return $key;
                }
            }
        }
        return $place;
    }

    /**
     * What a day's budget is for a character: the config's number plus what the character's choices add, never under 0.
     * @param array<string,string> $choices group => option
     */
    private function perDay(string $budget, int $base, array $choices): int
    {
        $groups = $this->choiceGroups();
        $extra = 0;
        foreach ($choices as $group => $option) {
            $extra += $groups[$group][$option]['budgets'][$budget] ?? 0;
        }
        return max(0, $base + $extra);
    }

    /**
     * @param mixed $options option => settings
     * @return array<string,array{stats:array<string,int>, budgets:array<string,int>}>
     */
    private static function options(mixed $options): array
    {
        $out = [];
        foreach (is_array($options) ? $options : [] as $key => $def) {
            $out[(string)$key] = ['stats' => self::ints($def['stats'] ?? []), 'budgets' => self::ints($def['budgets'] ?? [])];
        }
        return $out;
    }

    /** @return array<string,int> */
    private static function ints(mixed $map): array
    {
        $out = [];
        foreach (is_array($map) ? $map : [] as $key => $value) {
            $out[(string)$key] = (int)$value;
        }
        return $out;
    }
}

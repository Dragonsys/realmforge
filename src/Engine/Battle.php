<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Random;
use RealmForge\Rulesets\RulesetInterface;

/**
 * One battle, worked out from the two sides' units and the ruleset; no database. CombatService applies the result.
 * It is ConfigRuleset::fight(); a ruleset may replace it with a battle of its own that returns the same shape.
 *
 * A battle has up to `combat.rounds` rounds. In each round:
 *
 *   attack  = sum over sent units of count x attack x attack.<unit> x matrix, x the attacker's attack modifier x its
 *             battleMorale() x the attack type's bonus x a dice roll from `combat.luck`
 *   defence = sum over defending units of count x defence x defence.<unit> x matrix, x the defender's defence and
 *             against.<attack type> modifiers x its battleMorale() x a roll
 *
 * where a unit's matrix value is its `vs` multiplier against each unit on the other side, averaged by their counts
 * (1 when it names none). The ruleset's attackPower() and defencePower() see each round's numbers last. Each side then
 * loses loss_rate x (the other side's power / its own) of each unit type it fought with, at most half a round, times
 * the unit's `loss_weight` (1; a unit with 0 is lost only to the share of the other side made of units whose `hits`
 * name it). A side with no units left ends the battle. The attacker wins when its attack over all rounds is greater
 * than the defence; a defender with no units loses at once.
 *
 * - Units with `first_strike` rounds fight that many rounds before the battle with nobody striking back.
 * - A unit with an `escort` (one `unit` per `per` sent) fights only as many as its escort covers; the rest stay out.
 * - With a `retreat` share (on the attack type, or on `combat`), the battle is fought in up to MAX_SLICES rounds and
 *   ends once either side has lost that share of the units it started with.
 * - With `combat.fronts`, each front is a battle of its own between the units it lists, and the attacker wins when it
 *   wins most fronts (`win`: most) or all of them (`win`: all). Units in no front do not fight.
 *
 * Only units the attack type allows fight: `attackers` and `defenders` ('all', or a list), and of those only the
 * military ones (role military, the default). Agents and mages never fight battles.
 */
final class Battle
{
    /** Most of a unit type a side can lose in one round. */
    public const MAX_ROUND_LOSS = 0.5;

    /** Most rounds of a battle fought to a retreat share. */
    public const MAX_SLICES = 100;

    public function __construct(private RulesetInterface $ruleset, private Random $random) {}

    /**
     * @param array<string,int> $sent the attacker's units in the battle
     * @param string $type an attack type key
     * @return array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>, defenders:array<string,int>, fronts?:list<bool>}
     */
    public function fight(EmpireState $attacker, array $sent, EmpireState $defender, string $type): array
    {
        $def = $this->ruleset->attackTypes()[$type] ?? throw new \InvalidArgumentException("Unknown attack type '$type'");
        $combat = $this->ruleset->combat();
        $att = $this->escorted($this->fighters($sent, $def['attackers'] ?? 'all'));
        $dfn = $this->escorted($this->fighters($defender->units, $def['defenders'] ?? 'all'));
        $retreat = isset($def['retreat']) ? (float)$def['retreat'] : ($combat['retreat'] ?? null);
        $mods = [
            'attack' => $this->ruleset->modifier($attacker, 'attack') * $this->ruleset->battleMorale($attacker)
                * (float)($def['bonus'] ?? 1.0),
            'defence' => $this->ruleset->modifier($defender, 'defence') * $this->ruleset->modifier($defender, "against.$type")
                * $this->ruleset->battleMorale($defender),
        ];
        $fronts = $combat['fronts'];
        if ($fronts === []) {
            $r = $this->battle($type, $attacker, $att, $defender, $dfn, $mods, $retreat);
            return $r + ['defenders' => $dfn];
        }
        $out = ['won' => false, 'rounds' => 0, 'attack' => 0.0, 'defence' => 0.0, 'attacker_losses' => [],
            'defender_losses' => [], 'defenders' => $dfn, 'fronts' => []];
        foreach ($fronts as $front) {
            $r = $this->battle($type, $attacker, self::only($att, $front['attackers']), $defender,
                self::only($dfn, $front['defenders']), $mods, $retreat);
            $out['rounds'] = max($out['rounds'], $r['rounds']);
            $out['attack'] += $r['attack'];
            $out['defence'] += $r['defence'];
            foreach (['attacker_losses', 'defender_losses'] as $k) {
                foreach ($r[$k] as $unit => $n) {
                    $out[$k][$unit] = ($out[$k][$unit] ?? 0) + $n;
                }
            }
            $out['fronts'][] = $r['won'];
        }
        $wins = count(array_filter($out['fronts']));
        $out['won'] = $combat['win'] === 'all' ? $wins === count($fronts) : $wins * 2 > count($fronts);
        $out['attack'] = round($out['attack'], 2);
        $out['defence'] = round($out['defence'], 2);
        return $out;
    }

    /**
     * The units that may fight: in the allowed list (or 'all') and military.
     * @param array<string,int> $units
     * @param 'all'|list<string> $allowed
     * @return array<string,int>
     */
    public function fighters(array $units, string|array $allowed): array
    {
        $defs = $this->ruleset->units();
        $out = [];
        foreach ($units as $unit => $count) {
            $role = $defs[$unit]['role'] ?? 'military';
            if ($count > 0 && $role === 'military' && ($allowed === 'all' || in_array($unit, $allowed, true))) {
                $out[$unit] = $count;
            }
        }
        return $out;
    }

    /**
     * Units with an escort fight only as many as their escort covers (one escort unit per `per`).
     * @param array<string,int> $side @return array<string,int>
     */
    public function escorted(array $side): array
    {
        $defs = $this->ruleset->units();
        foreach ($side as $unit => $count) {
            $escort = $defs[$unit]['escort'] ?? null;
            if (is_array($escort)) {
                $side[$unit] = min($count, ($side[$escort['unit']] ?? 0) * (int)$escort['per']);
            }
        }
        return array_filter($side, static fn(int $n): bool => $n > 0);
    }

    /**
     * A side's raw power: its units' attack or defence, each times its own modifier (attack.<unit>, defence.<unit>)
     * and its matrix value against the other side.
     * @param array<string,int> $side
     * @param array<string,int> $other
     */
    public function power(array $side, array $other, string $stat, ?EmpireState $owner = null): float
    {
        $defs = $this->ruleset->units();
        $total = array_sum($other);
        $power = 0.0;
        foreach ($side as $unit => $count) {
            $vs = 1.0;
            if ($total > 0) {
                $vs = 0.0;
                foreach ($other as $foe => $n) {
                    $vs += ($defs[$unit]['vs'][$foe] ?? 1.0) * $n / $total;
                }
            }
            $own = $owner === null ? 1.0 : $this->ruleset->modifier($owner, "$stat.$unit");
            $power += $count * (float)$defs[$unit][$stat] * $own * $vs;
        }
        return $power;
    }

    /**
     * One battle between two groups of units: the first-strike rounds, then the rounds proper.
     * @param array<string,int> $att @param array<string,int> $dfn @param array{attack:float, defence:float} $mods
     * @return array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>}
     */
    private function battle(string $type, EmpireState $attacker, array $att, EmpireState $defender, array $dfn,
        array $mods, ?float $retreat): array
    {
        $combat = $this->ruleset->combat();
        $startA = array_sum($att);
        $startD = array_sum($dfn);
        $attLosses = [];
        $defLosses = [];
        $attackTotal = 0.0;
        $defenceTotal = 0.0;
        $rounds = 0;
        $strike = 0;
        foreach ([...array_keys($att), ...array_keys($dfn)] as $unit) {
            $strike = max($strike, (int)($this->ruleset->units()[$unit]['first_strike'] ?? 0));
        }
        for ($r = 0; $r < $strike && $att !== [] && $dfn !== []; $r++) {
            $rounds++;
            $aUnits = $this->striking($att, $r);
            $dUnits = $this->striking($dfn, $r);
            $a = $aUnits === [] ? 0.0 : $this->attack($type, $aUnits, $dfn, $attacker, $defender, $mods);
            $d = $dUnits === [] ? 0.0 : $this->defence($type, $dUnits, $att, $attacker, $defender, $mods);
            $attackTotal += $a;
            $defenceTotal += $d;
            $aFull = $this->power($att, $dfn, 'attack', $attacker) * $mods['attack'];
            $dFull = $this->power($dfn, $att, 'defence', $defender) * $mods['defence'];
            $attShare = $d > 0 ? ($aFull > 0 ? min(self::MAX_ROUND_LOSS, $combat['loss_rate'] * $d / $aFull) : self::MAX_ROUND_LOSS) : 0.0;
            $defShare = $a > 0 ? ($dFull > 0 ? min(self::MAX_ROUND_LOSS, $combat['loss_rate'] * $a / $dFull) : self::MAX_ROUND_LOSS) : 0.0;
            [$att, $dfn] = [$this->lose($att, $attShare, $attLosses, $dfn), $this->lose($dfn, $defShare, $defLosses, $att)];
        }
        $max = $retreat === null ? $combat['rounds'] : self::MAX_SLICES;
        for ($r = 0; $r < $max && $att !== [] && $dfn !== []; $r++) {
            if ($retreat !== null && (array_sum($attLosses) >= $retreat * $startA || array_sum($defLosses) >= $retreat * $startD)) {
                break;
            }
            $rounds++;
            $a = $this->attack($type, $att, $dfn, $attacker, $defender, $mods);
            $d = $this->defence($type, $dfn, $att, $attacker, $defender, $mods);
            $attackTotal += $a;
            $defenceTotal += $d;
            $attShare = $a > 0 ? min(self::MAX_ROUND_LOSS, $combat['loss_rate'] * $d / $a) : self::MAX_ROUND_LOSS;
            $defShare = $d > 0 ? min(self::MAX_ROUND_LOSS, $combat['loss_rate'] * $a / $d) : self::MAX_ROUND_LOSS;
            [$att, $dfn] = [$this->lose($att, $attShare, $attLosses, $dfn), $this->lose($dfn, $defShare, $defLosses, $att)];
        }
        $won = $startD === 0 ? $startA > 0 : ($startA > 0 && $attackTotal > $defenceTotal);
        return ['won' => $won, 'rounds' => $rounds, 'attack' => round($attackTotal, 2), 'defence' => round($defenceTotal, 2),
            'attacker_losses' => $attLosses, 'defender_losses' => $defLosses];
    }

    /** @param array<string,int> $att @param array<string,int> $dfn @param array{attack:float, defence:float} $mods */
    private function attack(string $type, array $att, array $dfn, EmpireState $attacker, EmpireState $defender, array $mods): float
    {
        $luck = $this->ruleset->combat()['luck'];
        return $this->ruleset->attackPower($type,
            $this->power($att, $dfn, 'attack', $attacker) * $mods['attack'] * $this->random->between($luck[0], $luck[1]),
            $attacker, $defender);
    }

    /** @param array<string,int> $dfn @param array<string,int> $att @param array{attack:float, defence:float} $mods */
    private function defence(string $type, array $dfn, array $att, EmpireState $attacker, EmpireState $defender, array $mods): float
    {
        $luck = $this->ruleset->combat()['luck'];
        return $this->ruleset->defencePower($type,
            $this->power($dfn, $att, 'defence', $defender) * $mods['defence'] * $this->random->between($luck[0], $luck[1]),
            $attacker, $defender, ['attackers' => $att, 'defenders' => $dfn]);
    }

    /** @param array<string,int> $side @return array<string,int> the units still striking first in round $r */
    private function striking(array $side, int $r): array
    {
        $defs = $this->ruleset->units();
        return array_filter($side, static fn(int $n, string $unit): bool => (int)($defs[$unit]['first_strike'] ?? 0) > $r,
            ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param array<string,int> $side @param 'all'|list<string> $keys
     * @return array<string,int>
     */
    private static function only(array $side, string|array $keys): array
    {
        return $keys === 'all' ? $side : array_intersect_key($side, array_flip($keys));
    }

    /**
     * @param array<string,int> $side
     * @param array<string,int> $losses running totals, updated
     * @param array<string,int> $foes the other side, for units that only some foes can hurt
     * @return array<string,int> what is left
     */
    private function lose(array $side, float $share, array &$losses, array $foes): array
    {
        $defs = $this->ruleset->units();
        $foeCount = array_sum($foes);
        foreach ($side as $unit => $count) {
            $weight = (float)($defs[$unit]['loss_weight'] ?? 1.0);
            if ($weight < 1.0 && $foeCount > 0) {
                $hitters = 0;
                foreach ($foes as $foe => $n) {
                    if (in_array($unit, $defs[$foe]['hits'] ?? [], true)) {
                        $hitters += $n;
                    }
                }
                $weight = max($weight, $hitters / $foeCount);
            }
            $dead = min($count, (int)round($count * min(1.0, $share * $weight)));
            if ($dead > 0) {
                $side[$unit] = $count - $dead;
                $losses[$unit] = ($losses[$unit] ?? 0) + $dead;
            }
        }
        return array_filter($side, static fn(int $n): bool => $n > 0);
    }
}

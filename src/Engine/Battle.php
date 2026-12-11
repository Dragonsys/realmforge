<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Random;
use RealmForge\Rulesets\RulesetInterface;

/**
 * One battle, worked out from the two sides' units and the ruleset; no database. CombatService applies the result.
 *
 * A battle has up to `combat.rounds` rounds. In each round:
 *
 *   attack  = sum over sent units of count x attack x matrix, x attacker's attack modifier x morale x the attack
 *             type's bonus x a dice roll from `combat.luck`
 *   defence = sum over defending units of count x defence x matrix, x defender's defence modifier x morale x a roll
 *
 * where a unit's matrix value is its `vs` multiplier against each unit on the other side, averaged by their counts
 * (1 when it names none). Each side then loses loss_rate x (the other side's power / its own) of each unit type it
 * fought with, at most half of them a round. A side with no units left ends the battle. The attacker wins when its
 * attack over all rounds is greater than the defence; a defender with no units loses at once.
 *
 * Only units the attack type allows fight: `attackers` and `defenders` ('all', or a list), and of those only the
 * military ones (role military, the default). Agents and mages never fight battles.
 *
 * The ruleset's attackPower() sees each round's attack last, so a ruleset can scale it beyond what config describes.
 */
final class Battle
{
    /** Most of a unit type a side can lose in one round. */
    public const MAX_ROUND_LOSS = 0.5;

    public function __construct(private RulesetInterface $ruleset, private Random $random) {}

    /**
     * @param array<string,int> $sent the attacker's units in the battle
     * @param string $type an attack type key
     * @return array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>, defenders:array<string,int>}
     */
    public function fight(EmpireState $attacker, array $sent, EmpireState $defender, string $type): array
    {
        $def = $this->ruleset->attackTypes()[$type] ?? throw new \InvalidArgumentException("Unknown attack type '$type'");
        $combat = $this->ruleset->combat();
        $att = $this->fighters($sent, $def['attackers']);
        $dfn = $this->fighters($defender->units, $def['defenders']);
        $startDefenders = $dfn;
        $attLosses = [];
        $defLosses = [];
        $attackTotal = 0.0;
        $defenceTotal = 0.0;
        $attMod = $this->ruleset->modifier($attacker, 'attack') * ($combat['morale'][$attacker->unrest] ?? 1.0)
            * (float)($def['bonus'] ?? 1.0);
        $defMod = $this->ruleset->modifier($defender, 'defence') * ($combat['morale'][$defender->unrest] ?? 1.0);
        $rounds = 0;
        for ($r = 0; $r < $combat['rounds'] && array_sum($att) > 0 && array_sum($dfn) > 0; $r++) {
            $rounds++;
            $a = $this->ruleset->attackPower($type, $this->power($att, $dfn, 'attack') * $attMod * $this->roll($combat['luck']),
                $attacker, $defender);
            $d = $this->power($dfn, $att, 'defence') * $defMod * $this->roll($combat['luck']);
            $attackTotal += $a;
            $defenceTotal += $d;
            $attShare = $a > 0 ? min(self::MAX_ROUND_LOSS, $combat['loss_rate'] * $d / $a) : self::MAX_ROUND_LOSS;
            $defShare = $d > 0 ? min(self::MAX_ROUND_LOSS, $combat['loss_rate'] * $a / $d) : self::MAX_ROUND_LOSS;
            $att = self::lose($att, $attShare, $attLosses);
            $dfn = self::lose($dfn, $defShare, $defLosses);
        }
        $won = array_sum($startDefenders) === 0 ? array_sum($att) > 0 : $attackTotal > $defenceTotal;
        return ['won' => $won, 'rounds' => $rounds, 'attack' => round($attackTotal, 2), 'defence' => round($defenceTotal, 2),
            'attacker_losses' => $attLosses, 'defender_losses' => $defLosses, 'defenders' => $startDefenders];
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
     * A side's raw power: its units' attack or defence, each times its matrix value against the other side.
     * @param array<string,int> $side
     * @param array<string,int> $other
     */
    public function power(array $side, array $other, string $stat): float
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
            $power += $count * (float)$defs[$unit][$stat] * $vs;
        }
        return $power;
    }

    /** @param array{0:float,1:float} $luck */
    private function roll(array $luck): float
    {
        return $this->random->between($luck[0], $luck[1]);
    }

    /**
     * @param array<string,int> $side
     * @param array<string,int> $losses running totals, updated
     * @return array<string,int> what is left
     */
    private static function lose(array $side, float $share, array &$losses): array
    {
        foreach ($side as $unit => $count) {
            $dead = min($count, (int)round($count * $share));
            if ($dead > 0) {
                $side[$unit] = $count - $dead;
                $losses[$unit] = ($losses[$unit] ?? 0) + $dead;
            }
        }
        return array_filter($side, static fn(int $n): bool => $n > 0);
    }
}

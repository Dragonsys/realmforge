<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Random;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * One round of a fight between a character and a foe, the same for a monster and for another player's saved stats
 * (docs/SAGA_PLAN.md#architecture): the buffs of the character give or take hit points, the character strikes (or runs), the foe answers if
 * it still stands, and the buffs lose a round. Every blow is the ruleset's attack() hook, rolled through the injected dice, and the round
 * changes nothing but the two fighters it is given: storing them is the caller's work.
 */
final class FightRound
{
    public const FLEE = 'flee';
    public const WON = 'won';
    public const LOST = 'lost';
    public const FLED = 'fled';

    public function __construct(private SagaRulesetInterface $ruleset, private Random $random) {}

    /**
     * Play round number $round.
     * @param string $action CombatAction::ATTACK for a blow, or FightRound::FLEE to try to run
     * @param int $maxHp the most hit points the character may have, which what its buffs restore stops at
     */
    public function play(Combatant $hero, Combatant $foe, int $round, string $action, int $maxHp): RoundResult
    {
        $blows = [];
        $gain = $this->ruleset->regen($hero);
        $hp = max(0, $gain > 0 ? max($hero->hp, min($maxHp, $hero->hp + $gain)) : $hero->hp + $gain);
        if ($hp !== $hero->hp) {
            // only what really changed is told: a character at full health gets nothing from a buff that heals
            $blows[] = ['round' => $round, 'by' => 'hero', 'kind' => 'regen', 'hit' => true, 'damage' => $hp - $hero->hp, 'hp' => $hp];
            $hero = new Combatant($hero->stats, $hp, $hero->buffs);
            if ($hp === 0) {
                return $this->over($hero, $foe, $blows, self::LOST);
            }
        }

        if ($action === self::FLEE) {
            $away = $this->ruleset->flee(new CombatState([$hero], [$foe], $round), $this->random);
            $blows[] = ['round' => $round, 'by' => 'hero', 'kind' => self::FLEE, 'hit' => $away, 'damage' => 0, 'hp' => $hero->hp];
            if ($away) {
                return $this->over($hero, $foe, $blows, self::FLED);
            }
        } else {
            $result = $this->ruleset->attack(new CombatState([$hero], [$foe], $round), new CombatAction(CombatAction::ATTACK, CombatAction::PARTY, 0, 0), $this->random);
            $foe = new Combatant($foe->stats, $result->targetHp, $foe->buffs);
            $blows[] = ['round' => $round, 'by' => 'hero', 'kind' => CombatAction::ATTACK, 'hit' => $result->hit, 'damage' => $result->damage, 'hp' => $result->targetHp];
            if ($result->defeated) {
                return $this->over($hero, $foe, $blows, self::WON);
            }
        }

        $result = $this->ruleset->attack(new CombatState([$hero], [$foe], $round), new CombatAction(CombatAction::ATTACK, CombatAction::FOES, 0, 0), $this->random);
        $hero = new Combatant($hero->stats, $result->targetHp, $hero->buffs);
        $blows[] = ['round' => $round, 'by' => 'foe', 'kind' => CombatAction::ATTACK, 'hit' => $result->hit, 'damage' => $result->damage, 'hp' => $result->targetHp];
        return $this->over($hero, $foe, $blows, $result->defeated ? self::LOST : null);
    }

    /**
     * The round's end: the character's buffs have each lost the round they were on for.
     * @param list<array{round:int, by:string, kind:string, hit:bool, damage:int, hp:int}> $blows
     */
    private function over(Combatant $hero, Combatant $foe, array $blows, ?string $end): RoundResult
    {
        $buffs = [];
        foreach ($hero->buffs as $key => $buff) {
            $left = (int)($buff['rounds'] ?? -1);
            if ($left < 0) {
                $buffs[$key] = $buff;
            } elseif ($left > 1) {
                $buffs[$key] = ['rounds' => $left - 1] + $buff;
            }
        }
        return new RoundResult(new Combatant($hero->stats, $hero->hp, $buffs), $foe, $blows, $end);
    }
}

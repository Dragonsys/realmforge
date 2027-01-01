<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\GameError;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * The menu places of a Saga game (docs/SAGA_PLAN.md#architecture): where a character stands, which places it can walk to from there,
 * and the walk itself, which spends the budgets the ruleset's `cost` for the place asks for. Whether a place admits a character is the
 * ruleset's `for` (the living, the dead or both): the dead may enter only the places for the dead and for both, and the living the places
 * for the living and for both.
 *
 * What a place offers (fights, shops, the bank, duels) is built on top of this: `actions` says what the ruleset has put there, and
 * PlaceOffers gives what a character can do of each where it stands. A character in the middle of a fight cannot walk away from it.
 */
final class PlaceService
{
    public function __construct(
        private SagaRulesetInterface $ruleset,
        private CharacterTurn $turn,
    ) {}

    /** Whether a place that is `for` the living, the dead or both admits a character that is alive or dead. */
    public static function admits(string $for, bool $alive): bool
    {
        return $for === 'both' || $for === ($alive ? 'living' : 'dead');
    }

    /**
     * Where the character stands and where it can go from there: the place itself and, for each place it links to, what the walk costs,
     * whether the character may go (the place admits it and it has the budgets) and, if it may not, why.
     * @return array{place:string, for:string, actions:list<string>, exits:list<array{place:string, cost:array<string,int>, may:bool, why:?string}>}
     */
    public function around(CharacterState $s): array
    {
        $places = $this->ruleset->places();
        $here = $places[$s->place ?? ''] ?? null;
        if ($here === null) {
            return ['place' => (string)$s->place, 'for' => 'both', 'actions' => [], 'exits' => []];
        }
        $exits = [];
        foreach ($here['links'] as $to) {
            $target = $places[$to];
            $why = null;
            if (!self::admits($target['for'], $s->alive)) {
                $why = $target['for'] === 'dead' ? 'dead_only' : 'living_only';
            } elseif (Budgets::short($target['cost'], $s->budgets) !== null) {
                $why = 'budget';
            }
            $exits[] = ['place' => $to, 'cost' => $target['cost'], 'may' => $why === null, 'why' => $why];
        }
        return ['place' => (string)$s->place, 'for' => $here['for'], 'actions' => $here['actions'], 'exits' => $exits];
    }

    /**
     * The character walks to a place its own place links to: the budgets the place costs are spent, and it is there.
     * @return array{place:string, spent:array<string,int>}
     * @throws GameError no_character, round_closed, in_fight, no_path, place_living_only, place_dead_only, not_enough_budget
     */
    public function move(int $characterId, string $to): array
    {
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($to): array {
            $places = $this->ruleset->places();
            if (!in_array($to, $places[$c->state->place ?? '']['links'] ?? [], true)) {
                throw new GameError('no_path', ['place' => $to]);
            }
            $target = $places[$to];
            if (!self::admits($target['for'], $c->state->alive)) {
                throw new GameError($target['for'] === 'dead' ? 'place_dead_only' : 'place_living_only', ['place' => $to]);
            }
            $short = Budgets::short($target['cost'], $c->state->budgets);
            if ($short !== null) {
                throw new GameError('not_enough_budget', $short);
            }
            $this->turn->save($c, $c->state->with(['place' => $to, 'budgets' => Budgets::spend($target['cost'], $c->state->budgets)]), $now);
            return ['place' => $to, 'spent' => $target['cost']];
        });
    }
}

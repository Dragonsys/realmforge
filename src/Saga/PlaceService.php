<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * The menu places of a Saga game (docs/SAGA_PLAN.md#architecture): where a character stands, which places it can walk to from there,
 * and the walk itself, which spends the budgets the ruleset's `cost` for the place asks for. Whether a place admits a character is the
 * ruleset's `for` (the living, the dead or both): the dead may enter only the places for the dead and for both, and the living the places
 * for the living and for both.
 *
 * What a place offers (fights, shops, the bank, training) is the work of the phases after this one; phase 2 gives the place, its
 * description and its exits, and says in `actions` what the ruleset has put there, so a page can tell what is still to come.
 */
final class PlaceService
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private SagaRulesetInterface $ruleset,
        private CharacterStore $characters,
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
            } elseif (self::short($target['cost'], $s->budgets) !== null) {
                $why = 'budget';
            }
            $exits[] = ['place' => $to, 'cost' => $target['cost'], 'may' => $why === null, 'why' => $why];
        }
        return ['place' => (string)$s->place, 'for' => $here['for'], 'actions' => $here['actions'], 'exits' => $exits];
    }

    /**
     * The character walks to a place its own place links to: the budgets the place costs are spent, and it is there.
     * @return array{place:string, spent:array<string,int>}
     * @throws GameError no_character, round_closed, no_path, place_living_only, place_dead_only, not_enough_budget
     */
    public function move(int $characterId, string $to): array
    {
        return $this->db->transaction(function () use ($characterId, $to): array {
            $c = $this->characters->find($characterId, true) ?? throw new GameError('no_character');
            $now = $this->clock->now();
            if ($this->characters->roundOpen($c->roundId, $now) !== true) {
                throw new GameError('round_closed');
            }
            $places = $this->ruleset->places();
            if (!in_array($to, $places[$c->state->place ?? '']['links'] ?? [], true)) {
                throw new GameError('no_path', ['place' => $to]);
            }
            $target = $places[$to];
            if (!self::admits($target['for'], $c->state->alive)) {
                throw new GameError($target['for'] === 'dead' ? 'place_dead_only' : 'place_living_only', ['place' => $to]);
            }
            $short = self::short($target['cost'], $c->state->budgets);
            if ($short !== null) {
                throw new GameError('not_enough_budget', $short);
            }
            $budgets = $c->state->budgets;
            foreach ($target['cost'] as $budget => $amount) {
                $budgets[$budget] -= $amount;
            }
            $state = $c->state->with(['place' => $to, 'budgets' => $budgets]);
            $this->characters->save($c->id, $state, $this->ruleset->score($state), null, $now);
            return ['place' => $to, 'spent' => $target['cost']];
        });
    }

    /**
     * The first budget a cost asks more of than is left: its key, what is needed and what is there; null when it can all be paid.
     * @param array<string,int> $cost
     * @param array<string,int> $budgets
     * @return ?array{budget:string, need:int, have:int}
     */
    private static function short(array $cost, array $budgets): ?array
    {
        foreach ($cost as $budget => $amount) {
            if (($budgets[$budget] ?? 0) < $amount) {
                return ['budget' => $budget, 'need' => $amount, 'have' => $budgets[$budget] ?? 0];
            }
        }
        return null;
    }
}

<?php

declare(strict_types=1);

namespace RealmForge\Engine\Adapters;

use RealmForge\Core\Random;
use RealmForge\Engine\EmpireStore;
use RealmForge\Engine\WorldService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Shared\Contracts\Strike;

/**
 * The empire family's Strike: an event with `hook: true` goes to the ruleset's worldEvent(), which returns items in
 * daily()'s shape for the empires in scope; the game applies them with the code of its own daily run, an empire in each
 * transaction.
 */
final class EmpireStrike implements Strike
{
    /** @param \Closure(int, list<array<string,mixed>>, array<int,mixed>, array<int,mixed>):int $apply the game's item applier */
    public function __construct(
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private WorldService $world,
        private \Closure $apply,
    ) {}

    public function strike(int $roundId, string $event, array $owners, Random $random): int
    {
        $scope = [];
        foreach ($owners as $owner) {
            if ($owner->kind === EmpirePurse::KIND) {
                $scope[$owner->id] = true;
            }
        }
        $empires = [];
        foreach ($this->store->inRound($roundId) as $e) {
            if (isset($scope[$e->id])) {
                $empires[$e->id] = ['state' => $e->state, 'score' => $e->score, 'networth' => $e->networth, 'name' => $e->name];
            }
        }
        $this->world->forget();
        return ($this->apply)($roundId, $this->ruleset->worldEvent($event, $this->world->of($roundId), $empires, $random), $empires, $scope);
    }
}

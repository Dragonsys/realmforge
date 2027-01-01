<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * What a character can do in the place it stands in, as plain data for the place page and the JSON API: the monsters it can look for, the
 * shop's stock and what the shop would buy, the bank counter, and who it could challenge. Each part is there only when the place has the action
 * and the character is not in the middle of a fight (then only `active` is, and it is the fight), and each thing offered says whether the
 * character may take it up now and, if not, why: with the key of the refusal the action itself would give, so a page never offers what the
 * action would turn away.
 */
final class PlaceOffers
{
    public function __construct(
        private SagaRulesetInterface $ruleset,
        private EconomyService $economy,
        private DuelService $duels,
        private FightStore $fights,
    ) {}

    /**
     * @return array{active:?array<string,mixed>, fight:?array<string,mixed>, shop:?array<string,mixed>, bank:?array<string,mixed>, duel:?array<string,mixed>}
     *     `active` is the fight the character is in. `fight` has the `monsters` (each with its `level` and `hp`), what meeting one `cost`s and whether
     *     the character `may`, and `why` it may not. `shop` has the `stock` (each item with its `type`, `price`, `min_level`, how many are `held`
     *     and `may`/`why`) and what it `buys` (each carried item with its `quantity` and what it is `worth`). `bank` has `gold` and `bank`. `duel` has
     *     what a duel `cost`s and the `challengers` (see DuelService::challengers()).
     */
    public function of(StoredCharacter $c, int $now): array
    {
        $none = ['active' => null, 'fight' => null, 'shop' => null, 'bank' => null, 'duel' => null];
        $active = $this->fights->open($c->id);
        $here = $this->ruleset->places()[$c->state->place ?? ''] ?? null;
        if ($active !== null || $here === null) {
            return ['active' => $active] + $none;
        }
        $has = static fn(string $action): bool => in_array($action, $here['actions'], true);
        return ['active' => null,
            'fight' => $has('fight') ? $this->fight($c, $here['monsters']) : null,
            'shop' => $has('shop') ? $this->shop($c, $here['sells']) : null,
            'bank' => $has('bank') && $this->ruleset->economy()['bank'] !== null ? ['gold' => $c->state->gold, 'bank' => $c->state->bank] : null,
            'duel' => $has('pvp') && ($pvp = $this->ruleset->pvp()) !== null ? ['cost' => $pvp['cost'], 'challengers' => $this->duels->challengers($c, $now)] : null];
    }

    /**
     * @param list<string> $keys the place's monsters
     * @return array<string,mixed>
     */
    private function fight(StoredCharacter $c, array $keys): array
    {
        $monsters = $this->ruleset->monsters();
        $cost = $this->ruleset->combat()['cost'];
        $why = !$c->state->alive ? 'fallen' : (Budgets::short($cost, $c->state->budgets) !== null ? 'not_enough_budget' : null);
        return ['monsters' => array_map(static fn(string $k): array => ['monster' => $k, 'level' => $monsters[$k]['level'], 'hp' => $monsters[$k]['hp']], $keys),
            'cost' => $cost, 'may' => $why === null, 'why' => $why];
    }

    /**
     * @param list<string> $sells the items the place sells
     * @return array<string,mixed>
     */
    private function shop(StoredCharacter $c, array $sells): array
    {
        $items = $this->ruleset->items();
        $pack = $this->economy->pack($c->id);
        $stock = [];
        foreach ($sells as $item) {
            $why = $this->economy->whyNot($c->state, $pack, $item, 1)?->key;
            $stock[] = ['item' => $item, 'type' => $items[$item]['type'], 'price' => $items[$item]['price'], 'min_level' => $items[$item]['min_level'],
                'bonus' => $items[$item]['bonus'], 'heal' => $items[$item]['heal'], 'held' => $pack->held($item), 'may' => $why === null, 'why' => $why];
        }
        $buys = [];
        foreach ($pack->carried as $item => $quantity) {
            $buys[] = ['item' => $item, 'quantity' => $quantity, 'worth' => $this->economy->worth($item)];
        }
        return ['stock' => $stock, 'buys' => $buys];
    }
}

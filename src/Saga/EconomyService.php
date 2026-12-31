<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\GameError;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * Gold changing hands in the places that deal in it (docs/SAGA_PLAN.md#architecture): a shop sells the items its place lists at their
 * price and buys any item a character carries for the ruleset's share of it, and the bank counter keeps gold safe (the interest it earns is
 * paid by the new day). Every method is one transaction on the character, and every number is the ruleset's.
 *
 * What a shop will sell to a character is checked in one place, whyNot(), which the shop page asks too, so a button that is offered is a
 * purchase that works.
 */
final class EconomyService
{
    /** Most of one item in one go; a page that offers more is asking for trouble. */
    public const MOST_AT_ONCE = 99;

    public function __construct(
        private SagaRulesetInterface $ruleset,
        private CharacterTurn $turn,
        private InventoryStore $inventory,
    ) {}

    /** The pack of a character, counted. */
    public function pack(int $characterId): Pack
    {
        $rows = $this->inventory->pack($characterId);
        return new Pack($rows['carried'], $rows['worn'], $this->ruleset->items());
    }

    /**
     * Why a character cannot buy some of an item now, or null when it can: it is below the item's level, has not the gold, would hold more of
     * the item than its kind's stack allows, or more items of the kind than it may carry. (Whether the place sells it is the caller's check.)
     */
    public function whyNot(CharacterState $s, Pack $pack, string $item, int $quantity): ?GameError
    {
        $def = $this->ruleset->items()[$item];
        $type = $this->ruleset->itemTypes()[$def['type']];
        if ($s->level < $def['min_level']) {
            return new GameError('item_level', ['need' => $def['min_level'], 'item' => $item]);
        }
        if ($s->gold < $def['price'] * $quantity) {
            return new GameError('not_enough_gold', ['need' => $def['price'] * $quantity, 'have' => $s->gold]);
        }
        if ($pack->held($item) + $quantity > $type['stack']) {
            return new GameError('too_many_of_item', ['max' => $type['stack'], 'item' => $item]);
        }
        if ($type['limit'] !== null && $pack->ofType($def['type']) + $quantity > $type['limit']) {
            return new GameError('pack_full', ['max' => $type['limit'], 'type' => $def['type']]);
        }
        return null;
    }

    /**
     * Buy some of an item at the shop the character stands in.
     * @return array{item:string, quantity:int, spent:int, gold:int}
     * @throws GameError no_character, round_closed, in_fight, bad_param, no_shop_here, not_sold_here, item_level, not_enough_gold, too_many_of_item, pack_full
     */
    public function buy(int $characterId, string $item, int $quantity = 1): array
    {
        self::checkQuantity($quantity);
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($item, $quantity): array {
            $here = $this->shop($c->state);
            if (!in_array($item, $here['sells'], true)) {
                throw new GameError('not_sold_here', ['item' => $item]);
            }
            $refused = $this->whyNot($c->state, $this->pack($c->id), $item, $quantity);
            if ($refused !== null) {
                throw $refused;
            }
            $spent = $this->ruleset->items()[$item]['price'] * $quantity;
            $this->inventory->add($c->id, $item, $quantity);
            $state = $c->state->with(['gold' => $c->state->gold - $spent]);
            $this->turn->save($c, $state, $now);
            return ['item' => $item, 'quantity' => $quantity, 'spent' => $spent, 'gold' => $state->gold];
        });
    }

    /**
     * What a shop pays for one of an item.
     */
    public function worth(string $item): int
    {
        return intdiv($this->ruleset->items()[$item]['price'] * $this->ruleset->economy()['shop']['sell_percent'], 100);
    }

    /**
     * Sell some of what the character carries to the shop it stands in. What it wears is not sold: take it off first.
     * @return array{item:string, quantity:int, earned:int, gold:int}
     * @throws GameError no_character, round_closed, in_fight, bad_param, no_shop_here, no_such_item, not_carried, item_worn
     */
    public function sell(int $characterId, string $item, int $quantity = 1): array
    {
        self::checkQuantity($quantity);
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($item, $quantity): array {
            $this->shop($c->state);
            if (!isset($this->ruleset->items()[$item])) {
                throw new GameError('no_such_item', ['item' => $item]);
            }
            $pack = $this->pack($c->id);
            if (($pack->carried[$item] ?? 0) < $quantity) {
                throw new GameError($pack->held($item) > 0 && ($pack->carried[$item] ?? 0) === 0 ? 'item_worn' : 'not_carried', ['item' => $item]);
            }
            $earned = $this->worth($item) * $quantity;
            $this->inventory->take($c->id, $item, $quantity);
            $state = $c->state->with(['gold' => $c->state->gold + $earned]);
            $this->turn->save($c, $state, $now);
            return ['item' => $item, 'quantity' => $quantity, 'earned' => $earned, 'gold' => $state->gold];
        });
    }

    /**
     * Put gold from the character's hand into its account at the bank it stands in.
     * @return array{amount:int, gold:int, bank:int}
     * @throws GameError no_character, round_closed, in_fight, bad_param, no_bank_here, not_enough_gold
     */
    public function deposit(int $characterId, int $amount): array
    {
        return $this->move($characterId, $amount, 1);
    }

    /**
     * Take gold out of the character's account at the bank it stands in.
     * @return array{amount:int, gold:int, bank:int}
     * @throws GameError no_character, round_closed, in_fight, bad_param, no_bank_here, not_enough_bank
     */
    public function withdraw(int $characterId, int $amount): array
    {
        return $this->move($characterId, $amount, -1);
    }

    /** Gold from hand to bank ($way 1) or from bank to hand ($way -1). @return array{amount:int, gold:int, bank:int} */
    private function move(int $characterId, int $amount, int $way): array
    {
        if ($amount < 1) {
            throw new GameError('bad_param', ['param' => 'amount']);
        }
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($amount, $way): array {
            $here = $this->ruleset->places()[$c->state->place ?? ''] ?? null;
            if ($here === null || !in_array('bank', $here['actions'], true) || $this->ruleset->economy()['bank'] === null) {
                throw new GameError('no_bank_here');
            }
            $from = $way > 0 ? $c->state->gold : $c->state->bank;
            if ($from < $amount) {
                throw new GameError($way > 0 ? 'not_enough_gold' : 'not_enough_bank', ['need' => $amount, 'have' => max(0, $from)]);
            }
            $state = $c->state->with(['gold' => $c->state->gold - $way * $amount, 'bank' => $c->state->bank + $way * $amount]);
            $this->turn->save($c, $state, $now);
            return ['amount' => $amount, 'gold' => $state->gold, 'bank' => $state->bank];
        });
    }

    /**
     * The place a character stands in, which must be a shop.
     * @return array{actions:list<string>, links:list<string>, monsters:list<string>, sells:list<string>, for:string, cost:array<string,int>}
     * @throws GameError no_shop_here
     */
    private function shop(CharacterState $s): array
    {
        $here = $this->ruleset->places()[$s->place ?? ''] ?? null;
        if ($here === null || !in_array('shop', $here['actions'], true)) {
            throw new GameError('no_shop_here');
        }
        return $here;
    }

    private static function checkQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::MOST_AT_ONCE) {
            throw new GameError('bad_param', ['param' => 'quantity']);
        }
    }
}

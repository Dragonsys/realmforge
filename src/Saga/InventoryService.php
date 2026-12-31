<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\GameError;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * What a character wears and uses (docs/SAGA_PLAN.md#architecture): putting an item from the pack into the slot its kind has, taking it
 * off again, and using one up for what it heals or the buff it gives. What the gear adds to the stats is the ruleset's (maxHp() and
 * combatant() read the character's `equipment`), so this class only moves the items and keeps the hit points in step with the gear.
 * Every method is one transaction on the character, and none can be done in the middle of a fight.
 */
final class InventoryService
{
    public function __construct(
        private SagaRulesetInterface $ruleset,
        private CharacterTurn $turn,
        private InventoryStore $inventory,
    ) {}

    /**
     * The character's things: what it wears slot by slot, what it carries with how many, and the room left. Each item is given with its
     * `type`, its `bonus` to the stats and what it can do (`wearable`, `usable`).
     * @return array{worn:array<string,array<string,mixed>>, carried:list<array<string,mixed>>, slots:list<string>, limits:array<string,array{held:int, limit:?int, stack:int}>}
     */
    public function things(int $characterId): array
    {
        $rows = $this->inventory->pack($characterId);
        $items = $this->ruleset->items();
        $types = $this->ruleset->itemTypes();
        $pack = new Pack($rows['carried'], $rows['worn'], $items);
        $describe = static fn(string $key): array => ['item' => $key, 'type' => $items[$key]['type'], 'bonus' => $items[$key]['bonus'], 'heal' => $items[$key]['heal'],
            'buff' => $items[$key]['buff'], 'min_level' => $items[$key]['min_level'], 'wearable' => $types[$items[$key]['type']]['slot'] !== null,
            'usable' => $items[$key]['heal'] > 0 || $items[$key]['buff'] !== null];
        $worn = [];
        foreach ($rows['worn'] as $slot => $item) {
            $worn[$slot] = $describe($item);
        }
        $carried = [];
        foreach ($rows['carried'] as $item => $quantity) {
            $carried[] = $describe($item) + ['quantity' => $quantity];
        }
        $limits = [];
        foreach ($types as $type => $def) {
            $limits[$type] = ['held' => $pack->ofType($type), 'limit' => $def['limit'], 'stack' => $def['stack']];
        }
        return ['worn' => $worn, 'carried' => $carried, 'slots' => array_values(array_unique(array_filter(array_column($types, 'slot')))), 'limits' => $limits];
    }

    /**
     * Wear or wield an item from the pack in its kind's slot. What was there goes back into the pack.
     * @return array{item:string, slot:string, replaced:?string}
     * @throws GameError no_character, round_closed, in_fight, no_such_item, not_carried, not_wearable, item_level
     */
    public function equip(int $characterId, string $item): array
    {
        $def = $this->ruleset->items()[$item] ?? throw new GameError('no_such_item', ['item' => $item]);
        $slot = $this->ruleset->itemTypes()[$def['type']]['slot'] ?? throw new GameError('not_wearable', ['item' => $item]);
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($item, $def, $slot): array {
            if ($c->state->level < $def['min_level']) {
                throw new GameError('item_level', ['need' => $def['min_level'], 'item' => $item]);
            }
            if (!isset($this->inventory->pack($c->id)['carried'][$item])) {
                throw new GameError('not_carried', ['item' => $item]);
            }
            $replaced = $this->inventory->unwear($c->id, $slot);
            if ($replaced !== null) {
                $this->inventory->add($c->id, $replaced, 1);
            }
            $this->inventory->take($c->id, $item, 1);
            $this->inventory->wear($c->id, $item, $slot);
            $this->turn->save($c, $this->withGear($c->state, [$slot => $item] + $c->state->equipment), $now);
            return ['item' => $item, 'slot' => $slot, 'replaced' => $replaced];
        });
    }

    /**
     * Take off what is worn in a slot and put it in the pack.
     * @return array{item:string, slot:string}
     * @throws GameError no_character, round_closed, in_fight, nothing_worn
     */
    public function unequip(int $characterId, string $slot): array
    {
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($slot): array {
            $item = $this->inventory->unwear($c->id, $slot) ?? throw new GameError('nothing_worn', ['slot' => $slot]);
            $this->inventory->add($c->id, $item, 1);
            $equipment = $c->state->equipment;
            unset($equipment[$slot]);
            $this->turn->save($c, $this->withGear($c->state, $equipment), $now);
            return ['item' => $item, 'slot' => $slot];
        });
    }

    /**
     * Use one of an item up: it heals what it says (never past the most hit points) and puts on the buff it gives, a buff already on
     * starting its rounds again. The fallen use nothing, and an item that would do nothing is not wasted.
     * @return array{item:string, healed:int, hp:int, buff:?string}
     * @throws GameError no_character, round_closed, in_fight, no_such_item, not_carried, not_usable, fallen, nothing_to_heal
     */
    public function use(int $characterId, string $item): array
    {
        $def = $this->ruleset->items()[$item] ?? throw new GameError('no_such_item', ['item' => $item]);
        if ($def['heal'] <= 0 && $def['buff'] === null) {
            throw new GameError('not_usable', ['item' => $item]);
        }
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($item, $def): array {
            if (!$c->state->alive) {
                throw new GameError('fallen');
            }
            if (!isset($this->inventory->pack($c->id)['carried'][$item])) {
                throw new GameError('not_carried', ['item' => $item]);
            }
            $max = $this->ruleset->maxHp($c->state);
            $healed = min($def['heal'], max(0, $max - $c->state->hp));
            if ($healed === 0 && $def['buff'] === null) {
                throw new GameError('nothing_to_heal');
            }
            $buffs = $c->state->buffs;
            if ($def['buff'] !== null) {
                $buffs[$def['buff']] = ['rounds' => $this->ruleset->buffs()[$def['buff']]['rounds']];
            }
            $this->inventory->take($c->id, $item, 1);
            $state = $c->state->with(['hp' => $c->state->hp + $healed, 'buffs' => $buffs]);
            $this->turn->save($c, $state, $now);
            return ['item' => $item, 'healed' => $healed, 'hp' => $state->hp, 'buff' => $def['buff']];
        });
    }

    /**
     * The character with new equipment, and the hit points the gear changes the most by felt at once: more hit points when the most goes up,
     * and never more than the most when it goes down (a living character keeps at least 1).
     * @param array<string,string> $equipment
     */
    private function withGear(CharacterState $before, array $equipment): CharacterState
    {
        $after = $before->with(['equipment' => $equipment]);
        if (!$before->alive) {
            return $after;
        }
        $max = $this->ruleset->maxHp($after);
        $hp = $before->hp + max(0, $max - $this->ruleset->maxHp($before));
        return $after->with(['hp' => max(1, min($max, $hp))]);
    }
}

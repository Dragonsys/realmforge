<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;
use RealmForge\Saga\StoredCharacter;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * What a Saga character wears and uses (docs/SAGA_PLAN.md, phase 3): gear goes into the slot of its kind, adds its bonuses to the
 * stats the combat hooks and the hit points read, and a remedy heals and leaves its buff behind. Every refusal changes nothing.
 */
final class SagaInventoryTest extends SagaGameCase
{
    /** Put an item in a character's pack without buying it. */
    private function give(StoredCharacter $c, string $item, int $quantity = 1): void
    {
        $this->db()->execute("INSERT INTO saga_inventory (character_id, item, slot, quantity) VALUES (:c, :i, '', :q)
            ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)", ['c' => $c->id, 'i' => $item, 'q' => $quantity]);
    }

    public function testWearingFillsTheSlotAndTheGearFeedsTheStats(): void
    {
        $c = $this->hero();
        $this->give($c, 'club');
        $this->assertSame(['item' => 'club', 'slot' => 'hand', 'replaced' => null], $this->game->inventory->equip($c->id, 'club'));
        $s = $this->reload($c)->state;
        $this->assertSame(['hand' => 'club'], $s->equipment);
        $this->assertSame(['carried' => [], 'worn' => ['hand' => 'club']], $this->packOf($c->id));
        $this->assertSame(7, $s->stats['strength'], 'the character\'s own stats are not changed');
        $this->assertSame(9, $this->game->ruleset->combatant($s)->stats['strength'], 'what it fights with is');
        $this->assertSame(['hand' => ['item' => 'club', 'type' => 'weapon', 'bonus' => ['strength' => 2], 'heal' => 0, 'buff' => null, 'min_level' => 1,
            'wearable' => true, 'usable' => false]], $this->game->inventory->things($c->id)['worn']);
    }

    public function testGearThatAddsHitPointsGivesThemAtOnceAndTakesThemBack(): void
    {
        $c = $this->set($this->hero(), ['level' => 2, 'hp' => 20]);
        $this->give($c, 'jerkin');
        $this->game->inventory->equip($c->id, 'jerkin');
        $this->assertSame(44, $this->game->ruleset->maxHp($this->reload($c)->state), '20 + 6 + 3 * 6');
        $this->assertSame(23, $this->reload($c)->state->hp, 'three more most hit points, three more now');
        $this->set($c, ['hp' => 44]);
        $this->game->inventory->unequip($c->id, 'body');
        $this->assertSame(41, $this->reload($c)->state->hp, 'never more than the most');
        $this->assertSame(['carried' => ['jerkin' => 1], 'worn' => []], $this->packOf($c->id));
    }

    public function testASecondItemInTheSlotSendsTheFirstBackToThePack(): void
    {
        $config = Rulesets::load('sagatest');
        $this->start(['items' => $config['items'] + ['staff' => ['type' => 'weapon', 'price' => 10, 'bonus' => ['agility' => 1]]]]);
        $c = $this->hero();
        $this->give($c, 'club');
        $this->give($c, 'staff');
        $this->game->inventory->equip($c->id, 'club');
        $this->assertSame(['item' => 'staff', 'slot' => 'hand', 'replaced' => 'club'], $this->game->inventory->equip($c->id, 'staff'));
        $this->assertSame(['carried' => ['club' => 1], 'worn' => ['hand' => 'staff']], $this->packOf($c->id));
        $this->assertSame(['hand' => 'staff'], $this->reload($c)->state->equipment);
    }

    public function testAnItemThatCannotBeWornOrIsNotThereIsRefused(): void
    {
        $c = $this->hero();
        $this->give($c, 'tonic');
        $this->give($c, 'jerkin');
        $this->assertRefused(fn() => $this->game->inventory->equip($c->id, 'tonic'), 'not_wearable');
        $this->assertRefused(fn() => $this->game->inventory->equip($c->id, 'club'), 'not_carried');
        $e = $this->assertRefused(fn() => $this->game->inventory->equip($c->id, 'jerkin'), 'item_level');
        $this->assertSame(['need' => 2, 'item' => 'jerkin'], $e->params);
        $this->assertRefused(fn() => $this->game->inventory->equip($c->id, 'nothing'), 'no_such_item');
        $this->assertRefused(fn() => $this->game->inventory->unequip($c->id, 'hand'), 'nothing_worn');
        $this->assertSame(['carried' => ['jerkin' => 1, 'tonic' => 1], 'worn' => []], $this->packOf($c->id));
    }

    public function testARemedyHealsWhatIsMissingAndIsUsedUp(): void
    {
        $c = $this->set($this->hero(), ['hp' => 25]);
        $this->give($c, 'tonic', 2);
        $this->assertSame(['item' => 'tonic', 'healed' => 10, 'hp' => 35, 'buff' => null], $this->game->inventory->use($c->id, 'tonic'));
        $this->assertSame(35, $this->reload($c)->state->hp, 'the most is 35 and a tonic is 15');
        $this->assertSame(['carried' => ['tonic' => 1], 'worn' => []], $this->packOf($c->id));
        $this->assertRefused(fn() => $this->game->inventory->use($c->id, 'tonic'), 'nothing_to_heal');
        $this->assertSame(['carried' => ['tonic' => 1], 'worn' => []], $this->packOf($c->id), 'an item that would do nothing is not wasted');
        $this->set($c, ['hp' => 1]);
        $this->game->inventory->use($c->id, 'tonic');
        $this->assertSame(16, $this->reload($c)->state->hp);
        $this->assertSame(['carried' => [], 'worn' => []], $this->packOf($c->id), 'the last one leaves no row behind');
    }

    public function testARemedyThatLeavesABuffPutsItOnAndStartsItAgain(): void
    {
        $c = $this->set($this->hero(), ['level' => 2, 'buffs' => ['ward' => ['rounds' => 1]]]);
        $this->give($c, 'elixir', 2);
        $used = $this->game->inventory->use($c->id, 'elixir');
        $this->assertSame(['item' => 'elixir', 'healed' => 0, 'hp' => 35, 'buff' => 'ward'], $used);
        $this->assertSame(['ward' => ['rounds' => 5]], $this->reload($c)->state->buffs, 'a buff already on starts its rounds again');
        $this->assertSame(['carried' => ['elixir' => 1], 'worn' => []], $this->packOf($c->id));
    }

    public function testUsingIsRefusedForWhatCannotBeUsedForTheFallenAndWhatIsNotThere(): void
    {
        $c = $this->hero();
        $this->give($c, 'club');
        $this->give($c, 'tonic');
        $this->assertRefused(fn() => $this->game->inventory->use($c->id, 'club'), 'not_usable');
        $this->assertRefused(fn() => $this->game->inventory->use($c->id, 'elixir'), 'not_carried');
        $this->assertRefused(fn() => $this->game->inventory->use($c->id, 'nothing'), 'no_such_item');
        $this->set($c, ['alive' => false, 'hp' => 0]);
        $this->assertRefused(fn() => $this->game->inventory->use($c->id, 'tonic'), 'fallen');
        $this->assertSame(0, $this->reload($c)->state->hp);
    }

    public function testNothingIsChangedInAFightOrOnceTheRoundIsOver(): void
    {
        $c = $this->hero();
        $this->give($c, 'club');
        $this->give($c, 'tonic');
        $this->put($c, 'thicket');
        $this->game->fighting->start($c->id, 'rat');
        $this->assertRefused(fn() => $this->game->inventory->equip($c->id, 'club'), 'in_fight');
        $this->assertRefused(fn() => $this->game->inventory->unequip($c->id, 'hand'), 'in_fight');
        $this->assertRefused(fn() => $this->game->inventory->use($c->id, 'tonic'), 'in_fight');
        $this->endRound();
        $this->assertRefused(fn() => $this->game->inventory->equip($c->id, 'club'), 'round_closed');
    }

    public function testTheThingsListShowsEverySlotAndWhatIsLeftToCarry(): void
    {
        $c = $this->hero();
        $this->give($c, 'tonic', 3);
        $things = $this->game->inventory->things($c->id);
        $this->assertSame(['hand', 'body'], $things['slots']);
        $this->assertSame(['held' => 3, 'limit' => 40, 'stack' => 20], $things['limits']['potion']);
        $this->assertSame(['held' => 0, 'limit' => null, 'stack' => 1], $things['limits']['weapon']);
        $this->assertSame([['item' => 'tonic', 'type' => 'potion', 'bonus' => [], 'heal' => 15, 'buff' => null, 'min_level' => 1, 'wearable' => false,
            'usable' => true, 'quantity' => 3]], $things['carried']);
    }
}

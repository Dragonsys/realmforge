<?php

declare(strict_types=1);

namespace RealmForge\Tests;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * The shop and the bank counter of a Saga game (docs/SAGA_PLAN.md, phase 3): buying and selling at the prices the config gives, what a
 * character may hold of each thing, and gold going to and from the bank. Every refusal leaves the character and its pack as they were.
 */
final class SagaShopTest extends SagaGameCase
{
    public function testBuyingTakesTheGoldAndFillsThePack(): void
    {
        $c = $this->hero();
        $bought = $this->game->economy->buy($c->id, 'club');
        $this->assertSame(['item' => 'club', 'quantity' => 1, 'spent' => 30, 'gold' => 20], $bought);
        $this->assertSame(20, $this->reload($c)->state->gold);
        $this->assertSame(['carried' => ['club' => 1], 'worn' => []], $this->packOf($c->id));
        $this->game->economy->buy($c->id, 'tonic', 2);
        $this->assertSame(['carried' => ['club' => 1, 'tonic' => 2], 'worn' => []], $this->packOf($c->id));
        $this->assertSame(0, $this->reload($c)->state->gold);
        $this->assertTrue($this->reload($c)->actedAt !== null, 'shopping counts as playing');
    }

    public function testASaleIsPaidAtTheConfiguredShare(): void
    {
        $c = $this->hero();
        $this->game->economy->buy($c->id, 'club');
        $this->assertSame(12, $this->game->economy->worth('club'), '40 percent of 30');
        $sold = $this->game->economy->sell($c->id, 'club');
        $this->assertSame(['item' => 'club', 'quantity' => 1, 'earned' => 12, 'gold' => 32], $sold);
        $this->assertSame(['carried' => [], 'worn' => []], $this->packOf($c->id));
        $this->game->economy->buy($c->id, 'tonic', 3);
        $this->assertSame(['item' => 'tonic', 'quantity' => 2, 'earned' => 8, 'gold' => 10], $this->game->economy->sell($c->id, 'tonic', 2));
        $this->assertSame(['carried' => ['tonic' => 1], 'worn' => []], $this->packOf($c->id));
    }

    public function testWhatIsWornIsNotSoldAndWhatIsNotCarriedIsNotEither(): void
    {
        $c = $this->hero();
        $this->game->economy->buy($c->id, 'club');
        $this->game->inventory->equip($c->id, 'club');
        $this->assertRefused(fn() => $this->game->economy->sell($c->id, 'club'), 'item_worn');
        $this->assertRefused(fn() => $this->game->economy->sell($c->id, 'tonic'), 'not_carried');
        $this->assertRefused(fn() => $this->game->economy->sell($c->id, 'nothing'), 'no_such_item');
        $this->assertSame(20, $this->reload($c)->state->gold);
    }

    public function testABuyIsRefusedForEveryReasonItCanFail(): void
    {
        $c = $this->hero();
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'jerkin'), 'item_level');
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club', 2), 'not_enough_gold');
        $e = $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club', 2), 'not_enough_gold');
        $this->assertSame(['need' => 60, 'have' => 50], $e->params);
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club', 0), 'bad_param');
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club', 1000), 'bad_param');
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'nothing'), 'not_sold_here');
        $this->assertSame(50, $this->reload($c)->state->gold, 'nothing was taken');
        $this->assertSame(['carried' => [], 'worn' => []], $this->packOf($c->id));
    }

    public function testAKindOfItemHasAStackAndAWholeKindHasALimit(): void
    {
        $this->start(['item_types' => ['weapon' => ['slot' => 'hand'], 'armor' => ['slot' => 'body'], 'potion' => ['stack' => 20, 'limit' => 25]]]);
        $c = $this->set($this->hero(), ['gold' => 10000, 'level' => 2]);
        $this->game->economy->buy($c->id, 'tonic', 20);
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'tonic'), 'too_many_of_item');
        $e = $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'elixir', 6), 'pack_full');
        $this->assertSame(['max' => 25, 'type' => 'potion'], $e->params);
        $this->game->economy->buy($c->id, 'elixir', 5);
        $this->assertSame(['carried' => ['elixir' => 5, 'tonic' => 20], 'worn' => []], $this->packOf($c->id));
    }

    public function testWhatIsWornCountsTowardsTheStack(): void
    {
        $c = $this->set($this->hero(), ['gold' => 1000]);
        $this->game->economy->buy($c->id, 'club');
        $this->game->inventory->equip($c->id, 'club');
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club'), 'too_many_of_item');
    }

    public function testOnlyAShopSellsAndOnlyWhatItSells(): void
    {
        $this->start(['places' => ['camp' => ['actions' => ['shop', 'bank'], 'links' => ['thicket'], 'sells' => ['club']],
            'thicket' => ['actions' => ['fight'], 'links' => ['camp'], 'monsters' => ['rat']]]]);
        $c = $this->hero();
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'tonic'), 'not_sold_here');
        $this->game->economy->buy($c->id, 'club');
        $this->put($c, 'thicket');
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club'), 'no_shop_here');
        $this->assertRefused(fn() => $this->game->economy->sell($c->id, 'club'), 'no_shop_here');
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 5), 'no_bank_here');
    }

    public function testTheBankHoldsGoldForTheCharacter(): void
    {
        $c = $this->hero();
        $this->assertSame(['amount' => 20, 'gold' => 30, 'bank' => 20], $this->game->economy->deposit($c->id, 20));
        $s = $this->reload($c)->state;
        $this->assertSame([30, 20], [$s->gold, $s->bank]);
        $this->assertSame(['amount' => 5, 'gold' => 35, 'bank' => 15], $this->game->economy->withdraw($c->id, 5));
        $e = $this->assertRefused(fn() => $this->game->economy->withdraw($c->id, 16), 'not_enough_bank');
        $this->assertSame(['need' => 16, 'have' => 15], $e->params);
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 36), 'not_enough_gold');
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 0), 'bad_param');
        $this->assertRefused(fn() => $this->game->economy->withdraw($c->id, -4), 'bad_param');
        $s = $this->reload($c)->state;
        $this->assertSame([35, 15], [$s->gold, $s->bank], 'the refusals changed nothing');
    }

    public function testTheBankIsOnlyWhereTheRulesetPutsIt(): void
    {
        $c = $this->put($this->hero(), 'thicket');
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 5), 'no_bank_here');
        $this->start(['economy' => ['shop' => ['sell_percent' => 40]], 'places' => ['camp' => ['actions' => ['shop'], 'links' => ['thicket'], 'sells' => ['club']],
            'thicket' => ['actions' => ['fight'], 'links' => ['camp'], 'monsters' => ['rat']]]]);
        $c = $this->hero();
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 5), 'no_bank_here');
    }

    public function testNothingIsBoughtOnceTheRoundIsOverOrWithoutACharacter(): void
    {
        $c = $this->hero();
        $this->assertRefused(fn() => $this->game->economy->buy($c->id + 50, 'club'), 'no_character');
        $this->endRound();
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club'), 'round_closed');
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 5), 'round_closed');
    }

    public function testABuyIsOneTransactionWithTheGoldAndThePack(): void
    {
        $c = $this->hero();
        $this->assertThrows(\RuntimeException::class, function () use ($c): void {
            $this->db()->transaction(function () use ($c): void {
                $this->game->economy->buy($c->id, 'club');
                throw new \RuntimeException('something later in the same request failed');
            });
        });
        $this->assertSame(50, $this->reload($c)->state->gold);
        $this->assertSame(['carried' => [], 'worn' => []], $this->packOf($c->id));
    }

    public function testThePlaceListsTheStockWithWhoMayBuyWhat(): void
    {
        $c = $this->hero();
        $shop = $this->game->scene($this->ownerOf($c))['shop'];
        $stock = array_column($shop['stock'], null, 'item');
        $this->assertSame(['club', 'jerkin', 'tonic', 'elixir'], array_keys($stock));
        $this->assertSame([true, null, 30], [$stock['club']['may'], $stock['club']['why'], $stock['club']['price']]);
        $this->assertSame([false, 'item_level'], [$stock['jerkin']['may'], $stock['jerkin']['why']]);
        $this->assertSame([], $shop['buys']);
        $this->game->economy->buy($c->id, 'tonic', 2);
        $shop = $this->game->scene($this->ownerOf($c))['shop'];
        $this->assertSame([['item' => 'tonic', 'quantity' => 2, 'worth' => 4]], $shop['buys']);
        $this->assertSame(2, array_column($shop['stock'], null, 'item')['tonic']['held']);
        $scene = $this->game->scene($this->ownerOf($c));
        $this->assertSame(['gold' => 30, 'bank' => 0], $scene['bank']);
        $this->assertNull($scene['fight']);
        $this->assertNull($scene['duel']);
    }
}

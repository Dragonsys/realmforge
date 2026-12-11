<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The world market, player listings and trade deals on the `test` ruleset (tests/rulesets/test.php), against a real
 * database. A new empire has 1000 gold and 500 food.
 *
 * World market: food at 2 gold, 1000 of 2000 in stock at the start, up to twice the price when empty (scarcity 1),
 * dearer by half for a buyer holding the whole max_stock (holdings 0.5), bought back at half price, refilled by 240
 * a day; ore at 5 gold, 100 of 100, buying only. Listings: 10% fee, 24 hours, 3 open. Deals: 12 hours, 2 open.
 */
final class MarketTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $this->clock = new Clock(self::T0);
    }

    /** @param array<string,mixed> $changes */
    private function play(array $changes = []): void
    {
        $ruleset = new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', $changes));
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function gold(Empire $e): int
    {
        return $this->reload($e)->state->resources['gold'];
    }

    private function food(Empire $e): int
    {
        return $this->reload($e)->state->resources['food'];
    }

    private function stock(string $resource): int
    {
        return (int)$this->db()->fetchValue('SELECT stock FROM world_market WHERE round_id = :r AND resource = :res',
            ['r' => $this->round, 'res' => $resource]);
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return list<string> the empire's own news events, oldest first, without its founding */
    private function events(Empire $e): array
    {
        $events = array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
        return array_values(array_filter($events, static fn(string $x): bool => $x !== 'founded'));
    }

    // ------------------------------------------------------------------ world market

    /**
     * 100 food from a stock of 1000, for a buyer holding 500: priced at the middle of the purchase, stock 950 and
     * held 550, so 2 x (1 + 1 x (1 - 950/2000)) x (1 + 0.5 x 550/2000) = 3.05 x 1.1375 = 3.469375 a unit, 346.94 for
     * 100, rounded up to 347. With no food held: 3.05 x (1 + 0.5 x 50/2000) = 3.088125, 309.
     */
    public function testBuyingFromTheWorldMarketGetsDearerAsStockFallsAndHoldingsRise(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->assertSame(1000, $this->stock('food'));
        $this->assertSame(100, $this->stock('ore'));

        $this->assertSame(347, $this->game->market->buy($a->id, 'food', 100));
        $this->assertSame(653, $this->gold($a));
        $this->assertSame(600, $this->food($a));
        $this->assertSame(900, $this->stock('food'));

        $this->game->empires->change($b->id, static function (Empire $x): void {
            $x->state = $x->state->with(['resources' => ['food' => 0] + $x->state->resources]);
        });
        $this->db()->execute('UPDATE world_market SET stock = 1000 WHERE round_id = :r AND resource = :res',
            ['r' => $this->round, 'res' => 'food']);
        $this->assertSame(309, $this->game->market->buy($b->id, 'food', 100), 'holding nothing is cheaper');

        $prices = $this->game->market->prices($this->reload($a));
        $this->assertSame(['stock' => 900, 'max_stock' => 2000, 'buy' => 4, 'sell' => 1], $prices['food']);
    }

    /** 100 food sold into a stock of 1000: at stock 1050, 2 x (1 + 1 x (1 - 1050/2000)) x 0.5 = 1.475 a unit, 147. */
    public function testSellingToTheWorldMarketPaysLess(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->assertSame(147, $this->game->market->sell($a->id, 'food', 100));
        $this->assertSame(1147, $this->gold($a));
        $this->assertSame(400, $this->food($a));
        $this->assertSame(1100, $this->stock('food'));
        $this->refusal('market_full', fn() => $this->game->market->sell($a->id, 'food', 901));
        $this->refusal('not_enough', fn() => $this->game->market->sell($a->id, 'food', 401));
    }

    public function testTheWorldMarketRefusesWhatItDoesNotTrade(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $m = $this->game->market;
        $this->refusal('not_for_sale', fn() => $m->buy($a->id, 'gold', 1));
        $this->refusal('not_for_sale', fn() => $m->sell($a->id, 'ore', 1));
        $this->refusal('stock_short', fn() => $m->buy($a->id, 'ore', 101));
        $this->refusal('bad_count', fn() => $m->buy($a->id, 'food', 0));
        // all 100 ore at the middle stock 50: 5 x 1.5 = 7.5 a unit, 750
        $this->assertSame(750, $m->buy($a->id, 'ore', 100));
        $this->refusal('not_enough', fn() => $m->buy($a->id, 'food', 100));
    }

    public function testTheWorldMarketRefillsEveryHourUpToItsMaximum(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->game->market->buy($a->id, 'food', 100);
        $this->game->market->buy($a->id, 'ore', 10);
        $this->assertSame(1, $this->game->market->refill(1, self::T0 + 3600), 'ore has no refill');
        $this->assertSame(910, $this->stock('food'));
        $this->assertSame(90, $this->stock('ore'));
        $this->game->market->refill(500, self::T0 + 7200);
        $this->assertSame(2000, $this->stock('food'));
    }

    // ------------------------------------------------------------------ player market

    public function testListingsAreBoughtInPartsAndTheSellerPaysAFee(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $m = $this->game->market;

        $id = $m->list($a->id, 'food', 100, 3);
        $this->assertSame(400, $this->food($a), 'the goods leave the seller at once');
        $this->refusal('own_listing', fn() => $m->buyListing($a->id, $id, 10));
        $this->refusal('listing_short', fn() => $m->buyListing($b->id, $id, 101));

        $this->assertSame(120, $m->buyListing($b->id, $id, 40));
        $this->assertSame(880, $this->gold($b));
        $this->assertSame(540, $this->food($b));
        $this->assertSame(1108, $this->gold($a), '120 less the 10% fee');
        $this->assertSame(60, $m->listings($this->round, 'food')[0]['amount']);
        $this->assertSame(['listing_sold'], $this->events($a));

        $m->buyListing($b->id, $id, 60);
        $this->assertSame([], $m->listings($this->round));
        $this->assertSame([], $m->myListings($a->id));
        $this->refusal('no_listing', fn() => $m->buyListing($b->id, $id, 1));
    }

    public function testListingsHaveLimitsAndCanBeCancelled(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $m = $this->game->market;

        $this->refusal('not_for_sale', fn() => $m->list($a->id, 'gold', 10, 1));
        $this->refusal('bad_price', fn() => $m->list($a->id, 'food', 10, 0));
        $this->refusal('not_enough', fn() => $m->list($a->id, 'food', 501, 1));
        $ids = [$m->list($a->id, 'food', 10, 5), $m->list($a->id, 'food', 10, 4), $m->list($a->id, 'food', 10, 6)];
        $this->refusal('listing_limit', fn() => $m->list($a->id, 'food', 10, 1));
        $this->assertSame([4, 5, 6], array_column($m->listings($this->round, 'food'), 'price'), 'cheapest first');

        $this->refusal('no_listing', fn() => $m->cancel($b->id, $ids[0]));
        $m->cancel($a->id, $ids[0]);
        $this->assertSame(480, $this->food($a));
        $this->refusal('no_listing', fn() => $m->cancel($a->id, $ids[0]));
        $m->list($a->id, 'food', 10, 1);
    }

    public function testUnsoldListingsComeBackWhenTheyExpire(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $m = $this->game->market;
        $id = $m->list($a->id, 'food', 100, 3);
        $m->buyListing($b->id, $id, 30);

        $this->clock->set(self::T0 + 24 * 3600);
        $this->refusal('no_listing', fn() => $m->buyListing($b->id, $id, 1));
        $this->assertSame([], $m->listings($this->round));
        $this->assertSame(1, $m->expire());
        $this->assertSame(470, $this->food($a));
        $this->assertSame(['listing_sold', 'listing_expired'], $this->events($a));
        $this->assertSame(0, $m->expire());
    }

    public function testARulesetWithoutTradeHasNoPlayerMarket(): void
    {
        $this->play(['trade' => null]);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->refusal('no_trade', fn() => $this->game->market->list($a->id, 'food', 10, 1));
        $this->refusal('no_trade', fn() => $this->game->trade->offer($a->id, $b->id, ['gold' => 1], ['food' => 1]));
    }

    // ------------------------------------------------------------------ trade deals

    public function testADealSwapsGoodsWhenAccepted(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $t = $this->game->trade;

        $this->refusal('self_target', fn() => $t->offer($a->id, $a->id, ['gold' => 100], ['food' => 50]));
        $this->refusal('bad_deal', fn() => $t->offer($a->id, $b->id, ['gold' => 100], []));
        $this->refusal('unknown', fn() => $t->offer($a->id, $b->id, ['gold' => 100], ['mithril' => 1]));
        $this->refusal('not_enough', fn() => $t->offer($a->id, $b->id, ['gold' => 1001], ['food' => 1]));

        $id = $t->offer($a->id, $b->id, ['gold' => 100], ['food' => 50]);
        $this->assertSame(900, $this->gold($a), 'the goods leave the proposer at once');
        $deal = $t->deals($b->id)[0];
        $this->assertSame(['Aliceria', false, ['gold' => 100], ['food' => 50], self::T0 + 12 * 3600],
            [$deal['other'], $deal['mine'], $deal['gives'], $deal['wants'], $deal['expires_at']]);
        $this->assertSame(['deal_offered'], $this->events($b));
        $this->refusal('no_deal', fn() => $t->accept($a->id, $id));

        $t->accept($b->id, $id);
        $this->assertSame([1100, 450], [$this->gold($b), $this->food($b)]);
        $this->assertSame([900, 550], [$this->gold($a), $this->food($a)]);
        $this->assertSame(['deal_accepted'], $this->events($a));
        $this->assertSame([], $t->deals($a->id));
        $this->refusal('no_deal', fn() => $t->accept($b->id, $id));
    }

    public function testDealsCanBeDeclinedWithdrawnOrLeftToExpire(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $t = $this->game->trade;

        $first = $t->offer($a->id, $b->id, ['gold' => 100], ['food' => 50]);
        $second = $t->offer($a->id, $b->id, ['food' => 100], ['gold' => 1001]);
        $this->refusal('deal_limit', fn() => $t->offer($a->id, $b->id, ['gold' => 1], ['food' => 1]));
        $this->refusal('not_enough', fn() => $t->accept($b->id, $second));
        $this->assertSame(2, count($t->deals($b->id)), 'a failed acceptance leaves the deal open');

        $this->refusal('no_deal', fn() => $t->decline($a->id, $first));
        $this->refusal('no_deal', fn() => $t->withdraw($b->id, $first));
        $t->decline($b->id, $first);
        $t->withdraw($a->id, $second);
        $this->assertSame([1000, 500], [$this->gold($a), $this->food($a)]);
        $this->assertSame(['deal_declined'], $this->events($a));

        $t->offer($a->id, $b->id, ['gold' => 200], ['food' => 10]);
        $this->clock->set(self::T0 + 12 * 3600);
        $this->assertSame(1, $t->expire());
        $this->assertSame(1000, $this->gold($a));
        $this->assertSame(['deal_declined', 'deal_expired'], $this->events($a));
    }
}

<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\NewsService;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Random;
use RealmForge\Core\Scheduler;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\World;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Offers\OffersFeature;
use RealmForge\Shared\Offers\OffersService;

require_once __DIR__ . '/CombatTest.php';  // FixedRandom
require_once __DIR__ . '/PoolsTest.php';   // MemoryPurse
require_once __DIR__ . '/TitlesTest.php';  // MemoryBoons

/** A family that is not the empire one: who is in play, and the day, kept in memory. */
final class MemoryRoster implements Roster
{
    /** @var array<string,string> owner key => state */
    public array $states = [];
    public int $day = 1;

    public function inPlay(int $roundId): array
    {
        $out = [];
        foreach ($this->states as $key => $state) {
            if ($state === Roster::ACTIVE) {
                [$kind, $id] = explode(':', $key);
                $out[] = new Owner($kind, (int)$id, $roundId, "Hero $id");
            }
        }
        return $out;
    }

    public function state(Owner $owner): ?string
    {
        return $this->states[$owner->key()] ?? null;
    }

    public function day(int $roundId): int
    {
        return $this->day;
    }
}

/**
 * Engine 0.4.0 part 4, batch 1 (docs/ENGINE_PLAN.md): offers, a shared feature, and a resource that says `trade: false`
 * (#142), on the `test` ruleset (tests/rulesets/test.php) with an `offers` section:
 *
 * - merchant: 100 gold for 300 food and income x1.1 for 6 hours; open 10 hours; each empire's chance a day is 0.5;
 * - gift: free, 10 ore; open 5 hours, up to 2 at once; posted only by actions and the ruleset's hook;
 * - rite: free, runs the action blessing (7 food for each of an amount, which the offer sets to 2) without paying its
 *   turns or its gold; open 5 hours;
 * - broken: free, runs the action rot (10 hills to plains), which fails once the empire has no hills.
 *
 * `ore` says `trade: false`. A new empire has 1000 gold, 500 food and no ore; T0 is 06:40 UTC.
 */
final class OffersTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;
    private const DAY = 86400;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
        $_SESSION = [];
        $_POST = [];
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['resources']['ore']['trade'] = false;
        $c['ruleset_actions'] = [
            'blessing' => ['params' => ['amount'], 'max_amount' => 5, 'turns' => 3, 'cost' => ['gold' => 999_999], 'gives' => ['food' => 7]],
            'summon' => ['params' => [], 'turns' => 0],
            'rot' => ['params' => [], 'convert' => ['from' => 'hills', 'to' => 'plains', 'acres' => 1]],
        ];
        $c['offers'] = [
            'merchant' => ['price' => ['gold' => 100], 'hours' => 10, 'chance' => 0.5,
                'gives' => ['resources' => ['food' => 300], 'effects' => ['modifiers' => ['income' => 1.1], 'hours' => 6]]],
            'gift' => ['gives' => ['resources' => ['ore' => 10]], 'hours' => 5, 'max_open' => 2],
            'rite' => ['action' => 'blessing', 'params' => ['amount' => 2], 'hours' => 5],
            'broken' => ['action' => 'rot', 'hours' => 5],
        ];
        return $c;
    }

    private function play(?ConfigRuleset $ruleset = null): void
    {
        $this->game = new Game($this->db(), $ruleset ?? new ConfigRuleset(self::config()), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    /** An empire past its protection, which would otherwise refuse trade and actions. */
    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function owner(Empire $e): Owner
    {
        return EmpirePurse::owner($e);
    }

    private function offers(): OffersService
    {
        return $this->game->offersOrFail();
    }

    private function assertNotNull(mixed $value, string $message = ''): void
    {
        $this->assertTrue($value !== null, $message === '' ? 'expected a value, got null' : $message);
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    private function gold(Empire $e): int
    {
        return $this->reload($e)->state->resources['gold'];
    }

    /** @return list<string> the kinds of the empire's open offers, soonest to close first */
    private function kinds(Empire $e): array
    {
        return array_column($this->offers()->open($this->owner($e)), 'kind');
    }

    private function status(int $offerId): string
    {
        return (string)$this->db()->fetchValue('SELECT status FROM owner_offers WHERE offer_id = :id', ['id' => $offerId]);
    }

    /** @return list<string> the empire's news events, oldest first, without its founding */
    private function events(Empire $e): array
    {
        $events = array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
        return array_values(array_filter($events, static fn(string $x): bool => $x !== 'founded'));
    }

    // ------------------------------------------------------------------ the rules

    public function testTheSchemaChecksOffers(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem = function (string $path, callable $break): void {
            $c = self::config();
            $break($c);
            $errors = implode("\n", (new RulesetSchema())->validate($c));
            $this->assertContains($path, $errors, "expected a problem at $path");
        };
        $problem('offers must be a list', function (array &$c): void { $c['offers'] = []; });
        $problem('offers.Bad must be a key', function (array &$c): void { $c['offers']['Bad'] = $c['offers']['gift']; });
        $problem('offers.gift must be a list of settings', function (array &$c): void { $c['offers']['gift'] = 'free'; });
        $problem('offers.merchant.price.gems is not a known resource', function (array &$c): void { $c['offers']['merchant']['price']['gems'] = 5; });
        $problem('offers.merchant.price.gold must be a whole number from 1 up', function (array &$c): void { $c['offers']['merchant']['price']['gold'] = 0; });
        $problem('offers.merchant.gives.loot is not a known setting', function (array &$c): void { $c['offers']['merchant']['gives']['loot'] = 1; });
        $problem('offers.merchant.gives.resources.food', function (array &$c): void { $c['offers']['merchant']['gives']['resources']['food'] = 1.5; });
        $problem('offers.merchant.gives.effects.hours', function (array &$c): void { $c['offers']['merchant']['gives']['effects']['hours'] = 0; });
        $problem('offers.merchant.gives.effects.modifiers.luck is not a known modifier', function (array &$c): void {
            $c['offers']['merchant']['gives']['effects']['modifiers'] = ['luck' => 1.2];
        });
        $problem('offers.gift must give something', function (array &$c): void { $c['offers']['gift']['gives'] = []; });
        $problem('offers.gift.hours', function (array &$c): void { $c['offers']['gift']['hours'] = 721; });
        $problem('offers.gift.max_open', function (array &$c): void { $c['offers']['gift']['max_open'] = 0; });
        $problem('offers.merchant.chance', function (array &$c): void { $c['offers']['merchant']['chance'] = 1.5; });
        $problem('offers.gift.mood is not a known setting', function (array &$c): void { $c['offers']['gift']['mood'] = 1; });
        $problem('offers.rite.action must be one of the ruleset_actions', function (array &$c): void { $c['offers']['rite']['action'] = 'pray'; });
        $problem('offers.rite.action cannot be an action that needs a target', function (array &$c): void {
            $c['ruleset_actions']['blessing']['params'] = ['target'];
        });
        $problem('offers.rite.params.amount must be a whole number', function (array &$c): void { $c['offers']['rite']['params']['amount'] = 6; });
        $problem('offers.rite.params.item is not a param', function (array &$c): void { $c['offers']['rite']['params']['item'] = 'sun'; });
        $problem('offers.rite.params.amount is needed', function (array &$c): void {
            $c['offers']['rite']['params'] = [];
            $c['offers']['rite']['chance'] = 0.3;
        });
        $problem('resources.ore.trade must be true or false', function (array &$c): void { $c['resources']['ore']['trade'] = 'no'; });
        $problem('resources.gold.trade cannot be false', function (array &$c): void { $c['resources']['gold']['trade'] = false; });
        $this->assertSame(OffersFeature::KEY, 'offers');
    }

    public function testTheChanceRollsOncePerOwnerWithTheEnginesDice(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->dice->queue(0.2, 0.9); // ann rolls under the chance of 0.5, bob over it
        $this->assertSame(1, $this->offers()->run($this->round));
        $this->assertSame(['merchant'], $this->kinds($ann));
        $this->assertSame([], $this->kinds($bob));
        $this->assertSame(['offer_posted'], $this->events($ann));
        $this->assertSame([], $this->events($bob));
        $this->assertSame(1, $this->game->messages->unread($ann->userId), 'the offer is a notice in the mailbox');
        $this->assertSame(0, $this->game->messages->unread($bob->userId));
    }

    public function testTheDailyRunIsOncePerUtcDayPerRound(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->dice->queue(0.1, 0.1);
        $this->assertSame(1, $this->offers()->run($this->round));
        $this->assertSame(0, $this->offers()->run($this->round), 'not twice a day');
        $this->clock->advance(self::HOUR);
        $this->assertSame(0, $this->offers()->run($this->round), 'nor an hour later');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM offer_runs WHERE round_id = :r', ['r' => $this->round]));
        $this->clock->advance(self::DAY); // the first offer ran out at T0 + 10 hours
        $this->assertSame(1, $this->offers()->run($this->round), 'the next day');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM owner_offers'));
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM offer_runs'));
        $this->assertSame(['merchant'], $this->kinds($ann), 'only the new one can be taken');
    }

    public function testAKindWithChanceOneNeedsNoRoll(): void
    {
        $c = self::config();
        $c['offers']['merchant']['chance'] = 1;
        $this->play(new ConfigRuleset($c));
        $ann = $this->newEmpire('ann');
        $this->dice->queue(0.99);
        $this->assertSame(1, $this->offers()->run($this->round));
        $this->assertSame(['merchant'], $this->kinds($ann));
        $this->assertSame(0.99, $this->dice->between(0, 1), 'no dice were used');
    }

    public function testAnOwnerHasAtMostMaxOpenOfAKind(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $o = $this->offers();
        $this->assertNotNull($o->post($this->owner($ann), 'merchant'));
        $this->assertNull($o->post($this->owner($ann), 'merchant'), 'one at a time by default');
        $first = $o->post($this->owner($ann), 'gift');
        $this->assertNotNull($o->post($this->owner($ann), 'gift'));
        $this->assertNull($o->post($this->owner($ann), 'gift'), 'gift allows two');
        $o->decline($this->owner($ann), (int)$first);
        $this->assertNotNull($o->post($this->owner($ann), 'gift'), 'a declined one makes room');
        $this->clock->advance(6 * self::HOUR);
        $this->assertNotNull($o->post($this->owner($ann), 'gift'), 'so does one that ran out, before the hourly task closes it');
        $this->assertSame(2, $o->waiting($this->owner($ann)), 'the merchant and the new gift');
        $this->assertNull($o->post($this->owner($ann), 'merchant'));
    }

    public function testAnOwnerOutOfPlayIsOfferedNothing(): void
    {
        $c = self::config();
        $c['defeat'] = ['abdicate' => 'dead'];
        $this->play(new ConfigRuleset($c));
        $ann = $this->newEmpire('ann');
        $this->game->defeat->abdicate($ann->id, true);
        $this->assertNull($this->offers()->post($this->owner($ann), 'merchant'));
        $this->refusal('empire_out', fn() => $this->offers()->accept($this->owner($ann), 1));
    }

    public function testPostingChecksTheKindThePriceAndTheHours(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $e = $this->assertThrows(\LogicException::class, fn() => $this->offers()->post($this->owner($ann), 'nonsense'));
        $this->assertContains('nonsense', $e->getMessage());
        $this->assertThrows(\LogicException::class, fn() => $this->offers()->post($this->owner($ann), 'merchant', [], ['gems' => 1]));
        $this->assertThrows(\LogicException::class, fn() => $this->offers()->post($this->owner($ann), 'merchant', [], null, 0));
    }

    // ------------------------------------------------------------------ taking an offer

    public function testTakingAnOfferPaysTheCostAndGivesWhatItPromises(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $id = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $listed = $this->offers()->open($this->owner($ann))[0];
        $this->assertSame([$id, 'merchant', ['gold' => 100], ['resources' => ['food' => 300],
            'effects' => ['modifiers' => ['income' => 1.1], 'hours' => 6]], self::T0, self::T0 + 10 * self::HOUR],
            [$listed['offer_id'], $listed['kind'], $listed['price'], $listed['gives'], $listed['posted_at'], $listed['expires_at']]);

        $got = $this->offers()->accept($this->owner($ann), $id);
        $this->assertSame(['merchant', ['gold' => 100], ['food' => 300]], [$got['kind'], $got['paid'], $got['gave']]);
        $after = $this->reload($ann);
        $this->assertSame([900, 800], [$after->state->resources['gold'], $after->state->resources['food']]);
        $fx = $this->db()->fetchOne('SELECT modifier, value, source, expires_at FROM empire_effects WHERE empire_id = :e', ['e' => $ann->id]);
        $this->assertSame(['income', 1.1, 'offer:merchant', self::T0 + 6 * self::HOUR],
            [$fx['modifier'], (float)$fx['value'], $fx['source'], (int)$fx['expires_at']]);
        $this->assertSame(1.1, $after->state->effects['income'] ?? null, 'the empire has the effect');
        $this->assertSame('taken', $this->status($id));
        $this->assertSame([], $this->kinds($ann));
        $this->assertSame(0, $this->offers()->waiting($this->owner($ann)));
    }

    public function testAnOfferCannotBeTakenTwiceOrAfterItRunsOutOrByAnotherOrDeclinedThenTaken(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $id = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $this->refusal('no_offer', fn() => $this->offers()->accept($this->owner($bob), $id));
        $this->refusal('no_offer', fn() => $this->offers()->accept($this->owner($ann), $id + 1000));
        $this->refusal('no_offer', fn() => $this->offers()->decline($this->owner($bob), $id));
        $this->offers()->accept($this->owner($ann), $id);
        $this->refusal('offer_closed', fn() => $this->offers()->accept($this->owner($ann), $id));
        $this->refusal('offer_closed', fn() => $this->offers()->decline($this->owner($ann), $id));
        $this->assertSame(900, $this->gold($ann), 'paid once');

        $late = (int)$this->offers()->post($this->owner($bob), 'merchant');
        $this->clock->advance(10 * self::HOUR);
        $this->refusal('offer_expired', fn() => $this->offers()->accept($this->owner($bob), $late));
        $this->refusal('offer_expired', fn() => $this->offers()->decline($this->owner($bob), $late));
        $this->assertSame(1000, $this->gold($bob), 'nothing was paid');
        $this->assertSame('open', $this->status($late), 'the hourly task closes it');

        $no = (int)$this->offers()->post($this->owner($bob), 'merchant');
        $this->offers()->decline($this->owner($bob), $no);
        $this->assertSame('declined', $this->status($no));
        $this->refusal('offer_closed', fn() => $this->offers()->accept($this->owner($bob), $no));
    }

    public function testAnOfferCannotBeTakenWithoutThePrice(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->game->empires->change($ann->id, static function (Empire $e): void {
            $e->state = $e->state->with(['resources' => ['gold' => 99] + $e->state->resources]);
        });
        $id = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $e = $this->assertThrows(GameError::class, fn() => $this->offers()->accept($this->owner($ann), $id));
        $this->assertSame(['not_enough', 'gold', 100, 99], [$e->key, $e->params['resource'], $e->params['need'], $e->params['have']]);
        $after = $this->reload($ann);
        $this->assertSame([99, 500], [$after->state->resources['gold'], $after->state->resources['food']]);
        $this->assertSame('open', $this->status($id), 'still there to take later');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empire_effects WHERE empire_id = :e', ['e' => $ann->id]));
    }

    public function testThePriceTheGrantsAndTheActionAreOneTransaction(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->game->empires->change($ann->id, static function (Empire $e): void {
            $e->state = $e->state->with(['land' => ['hills' => 0] + $e->state->land]);
        });
        $id = (int)$this->offers()->post($this->owner($ann), 'broken');
        $this->refusal('nothing_to_convert', fn() => $this->offers()->accept($this->owner($ann), $id));
        $this->assertSame('open', $this->status($id), 'the failed action undid the closing');

        $merchant = (int)$this->offers()->post($this->owner($ann), 'merchant', price: ['food' => 100], hours: 2);
        $this->db()->execute("UPDATE owner_offers SET price = '{\"gold\":100}', gives = '{\"resources\":{\"food\":1},\"effects\":{\"modifiers\":{\"income\":1.2},\"hours\":3}}' WHERE offer_id = :id", ['id' => $merchant]);
        // a price the empire cannot pay, after the grants were built, still leaves nothing half done
        $this->game->empires->change($ann->id, static function (Empire $e): void {
            $e->state = $e->state->with(['resources' => ['gold' => 10] + $e->state->resources]);
        });
        $this->refusal('not_enough', fn() => $this->offers()->accept($this->owner($ann), $merchant));
        $after = $this->reload($ann);
        $this->assertSame([10, 500], [$after->state->resources['gold'], $after->state->resources['food']]);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empire_effects WHERE empire_id = :e', ['e' => $ann->id]));
    }

    public function testAnOfferMayRunARulesetActionAtNoTurnOrGoldCost(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $before = $this->reload($ann);
        $id = (int)$this->offers()->post($this->owner($ann), 'rite');
        $got = $this->offers()->accept($this->owner($ann), $id);
        $this->assertSame(['food' => 14], $got['result'], 'the action ran with the offer\'s amount of 2');
        $after = $this->reload($ann);
        $this->assertSame($before->state->resources['food'] + 14, $after->state->resources['food']);
        $this->assertSame($before->state->resources['gold'], $after->state->resources['gold'], 'its cost was not charged');
        $this->assertSame($before->turns, $after->turns, 'nor its turns');
        $this->assertSame('taken', $this->status($id));
        $this->assertContains('acted', implode(',', $this->events($ann)), 'the action posted its news');
    }

    public function testAnOfferMayGiveAResourceKeptOffTheMarket(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $id = (int)$this->offers()->post($this->owner($ann), 'gift');
        $this->offers()->accept($this->owner($ann), $id);
        $this->assertSame(10, $this->reload($ann)->state->resources['ore']);
    }

    // ------------------------------------------------------------------ posting from rulesets

    public function testAnActionAndTheRulesetHookCanPostOffers(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
            {
                if ($key === 'summon') {
                    return (new ActionResult($self))->offer('gift')->offer('gift')->offer('merchant', price: ['food' => 50], hours: 2)
                        ->offer('rite');
                }
                return parent::perform($key, $self, $target, $params, $context);
            }

            public function offersFor(World $world, array $empires, Random $random): array
            {
                $ids = array_keys($empires);
                return [
                    ['empire' => $ids[1], 'kind' => 'gift', 'price' => ['gold' => 5], 'hours' => 3],
                    ['empire' => $ids[1], 'kind' => 'rite', 'params' => ['amount' => 1]],
                    ['empire' => 999_999, 'kind' => 'gift'],
                ];
            }

        };
        $this->play($r);
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->game->actions->perform($ann->id, 'summon', null, []);
        $open = $this->offers()->open($this->owner($ann));
        $this->assertSame(['merchant', 'gift', 'gift', 'rite'], array_column($open, 'kind'), 'soonest to close first; two gifts fit, the merchant is cheaper');
        $merchant = $open[0];
        $this->assertSame([['food' => 50], self::T0 + 2 * self::HOUR], [$merchant['price'], $merchant['expires_at']], 'the action set a price and hours');
        $this->assertSame(['amount' => 2], $open[3]['params'], 'the kind\'s own params');

        $this->dice->queue(0.99, 0.99);
        $this->assertSame(2, $this->offers()->run($this->round), 'the hook chose two for bob; the unknown empire is skipped');
        $theirs = $this->offers()->open($this->owner($bob));
        $this->assertSame(['gift', 'rite'], array_column($theirs, 'kind'));
        $this->assertSame([['gold' => 5], self::T0 + 3 * self::HOUR, ['amount' => 1]], [$theirs[0]['price'], $theirs[0]['expires_at'], $theirs[1]['params']]);
        $this->assertSame(2, count(array_filter($this->offers()->open($this->owner($ann)), static fn(array $o): bool => $o['kind'] === 'gift')), 'two gifts, as max_open says');
    }

    public function testAnActionThatPostsAnOfferNeedsTheOffersSection(): void
    {
        $c = self::config();
        unset($c['offers']);
        $plain = new class ($c) extends ConfigRuleset {
            public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
            {
                return (new ActionResult($self))->offer('gift');
            }
        };
        $this->play($plain);
        $ann = $this->newEmpire('ann');
        $this->assertNull($this->game->offers);
        $this->refusal('no_offers', fn() => $this->game->offersOrFail());
        $e = $this->assertThrows(\LogicException::class, fn() => $this->game->actions->perform($ann->id, 'summon', null, []));
        $this->assertContains('no offers section', $e->getMessage());
        $this->assertThrows(\InvalidArgumentException::class, fn() => (new ActionResult(new EmpireState()))->offer('Bad Kind'));
        $this->assertSame([], $plain->offersFor(new World(), [], $this->dice), 'a config ruleset makes none');
    }

    // ------------------------------------------------------------------ closing offers

    public function testTheHourlyTaskClosesOffersThatRanOut(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $gift = (int)$this->offers()->post($this->owner($ann), 'gift');
        $merchant = (int)$this->offers()->post($this->owner($bob), 'merchant');
        $this->assertSame(0, $this->offers()->expire($this->round));
        $this->clock->advance(5 * self::HOUR);
        $this->assertSame(1, $this->offers()->expire($this->round), 'the gift ran out at 5 hours');
        $this->assertSame(0, $this->offers()->expire($this->round), 'once');
        $this->assertSame(['expired', 'open'], [$this->status($gift), $this->status($merchant)]);
        $this->assertSame(['offer_posted', 'offer_expired'], $this->events($ann));
        $this->assertSame(['offer_posted'], $this->events($bob));
        $this->clock->advance(5 * self::HOUR);
        $this->assertSame(1, $this->offers()->expire($this->round));
        $this->assertSame('expired', $this->status($merchant));
    }

    public function testTheTasksAreRegisteredAndRun(): void
    {
        $this->play();
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        foreach (['offers', 'offers_expire'] as $task) {
            $this->assertTrue(in_array($task, $scheduler->taskNames(), true), $task);
        }
        $ann = $this->newEmpire('ann');
        $this->dice->queue(0.1);
        $scheduler->forceRun('offers');
        $this->assertSame(['merchant'], $this->kinds($ann));
        $this->clock->advance(11 * self::HOUR);
        $scheduler->forceRun('offers_expire');
        $this->assertSame(['offer_posted', 'offer_expired'], $this->events($ann));

        $plain = self::config();
        unset($plain['offers']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice);
        $other = new Scheduler($this->db());
        $game->schedule($other);
        $this->assertFalse(in_array('offers', $other->taskNames(), true), 'no offers section, no task');
    }

    public function testAnOfferIsClosedWhenItsOwnerFalls(): void
    {
        $c = self::config();
        $c['defeat'] = ['abdicate' => 'dead'];
        $this->play(new ConfigRuleset($c));
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $a = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $b = (int)$this->offers()->post($this->owner($bob), 'merchant');
        $this->game->defeat->abdicate($ann->id, true);
        $this->assertSame(['expired', 'open'], [$this->status($a), $this->status($b)]);
        $this->assertSame(['offer_posted', 'you_fell'], $this->events($ann), 'no news of the closing');
    }

    public function testOffersGoWithTheirRound(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->offers()->post($this->owner($ann), 'merchant');
        $this->dice->queue(0.9);
        $this->offers()->run($this->round);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM owner_offers'));
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM offer_runs'));
        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame([0, 0], [(int)$this->db()->fetchValue('SELECT COUNT(*) FROM owner_offers'),
            (int)$this->db()->fetchValue('SELECT COUNT(*) FROM offer_runs')]);
    }

    public function testModulesHearOfferPostedAndAccepted(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $heard = [];
        $this->game->hooks->add('offer.posted', function (array $e) use (&$heard): void { $heard['posted'] = $e; });
        $this->game->hooks->add('offer.accepted', function (array $e) use (&$heard): void { $heard['accepted'] = $e; });
        $id = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $this->assertSame(['round_id' => $this->round, 'owner' => "empire:{$ann->id}", 'owner_kind' => 'empire', 'owner_id' => $ann->id,
            'offer_id' => $id, 'kind' => 'merchant', 'expires_at' => self::T0 + 10 * self::HOUR], $heard['posted']);
        $this->offers()->accept($this->owner($ann), $id);
        $this->assertSame(['round_id' => $this->round, 'owner' => "empire:{$ann->id}", 'owner_kind' => 'empire', 'owner_id' => $ann->id,
            'offer_id' => $id, 'kind' => 'merchant', 'paid' => ['gold' => 100], 'gave' => ['food' => 300],
            'effects' => ['modifiers' => ['income' => 1.1], 'hours' => 6]], $heard['accepted']);
    }

    // ------------------------------------------------------------------ the API and the pages

    public function testTheApiOffersAndAnswersThem(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $api = new EmpireApi($this->game);
        $actions = $api->actions();
        $this->assertSame([], ($actions['offers']['run'])($ann->userId, [])['offers']);
        $first = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $second = (int)$this->offers()->post($this->owner($ann), 'gift');
        $me = $api->state($ann->userId);
        $this->assertSame(['gift', 'merchant'], array_column($me['offers'], 'kind'), 'the gift closes first');
        $this->assertSame(['gold' => 100], $me['offers'][1]['price']);
        $this->assertSame(['offers'], array_keys(($actions['offers']['run'])($ann->userId, [])));

        $this->assertSame(['ok' => true], ($actions['decline_offer']['run'])($ann->userId, ['offer' => $second]));
        $got = ($actions['accept_offer']['run'])($ann->userId, ['offer' => (string)$first]);
        $this->assertSame(['merchant', ['gold' => 100], ['food' => 300]], [$got['kind'], $got['paid'], $got['gave']]);
        $this->refusal('bad_param', fn() => ($actions['accept_offer']['run'])($ann->userId, []));
        $this->refusal('offer_closed', fn() => ($actions['decline_offer']['run'])($ann->userId, ['offer' => $first]));
        $this->assertSame([], $api->state($ann->userId)['offers']);

        $plain = self::config();
        unset($plain['offers']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice);
        $this->assertNull((new EmpireApi($game))->state($ann->userId)['offers']);
        $this->refusal('no_offers', fn() => ((new EmpireApi($game))->actions()['offers']['run'])($ann->userId, []));
    }

    public function testThePageTheTabAndItsBadge(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $session = new Session();
        $csrf = new Csrf($session);
        $lang = new Lang('test');
        $view = new View(['config' => static::$config, 'csrf' => $csrf, 'ruleset' => self::config(), 'gameName' => 'Test',
            'admin' => false, 'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
            'moduleLinks' => [], 'adminLinks' => []]);
        $auth = new PlayerAuth($session, $this->game->players);
        $auth->signIn($ann->userId);
        $pages = new EmpirePagesController($view, $this->game, $auth, $csrf, $session, $lang);
        $empirePage = fn(): string => (new GameController($view, $this->game, $auth, $csrf, $session, $lang, $pages))->show();

        $this->assertContains('href="/empire/offers"', $empirePage(), 'the Offers tab');
        $this->assertNotContains('class="badge" title="1 offers', $empirePage(), 'no badge without an offer');
        $page = $pages->offers();
        $this->assertContains('Nothing is on offer to you now.', $page);

        $merchant = (int)$this->offers()->post($this->owner($ann), 'merchant');
        $gift = (int)$this->offers()->post($this->owner($ann), 'gift');
        $this->assertContains('<span class="badge" title="2 offers waiting for your answer">2</span>', $empirePage());
        $page = $pages->offers();
        $this->assertContains('<h2>Merchant</h2>', $page);
        $this->assertContains("action=\"/empire/offers/$merchant/accept\"", $page);
        $this->assertContains("action=\"/empire/offers/$merchant/decline\"", $page);
        $this->assertContains('100 Gold', $page, 'the price');
        $this->assertContains('300 Food', $page, 'what it gives');
        $this->assertContains('Income +10% for 6 hours', $page);
        $this->assertNotContains(' style=', $page);

        // an answer from the page: the token is checked, the action run, and the player sent back to the page
        $_POST = [];
        $pages->acceptOffer((string)$merchant);
        $this->assertSame('open', $this->status($merchant), 'no token, no change');
        $this->assertContains('The form expired.', $pages->offers());
        $_POST = [Csrf::FIELD => $csrf->token()];
        $pages->acceptOffer((string)$merchant);
        $this->assertSame('taken', $this->status($merchant));
        $this->assertContains('You took the offer of Merchant. You paid 100 Gold.', $pages->offers());
        $pages->declineOffer((string)$gift);
        $this->assertSame('declined', $this->status($gift));
        $pages->declineOffer((string)$gift);
        $this->assertContains('That offer is no longer open.', $pages->offers());
        $this->assertContains('Nothing is on offer to you now.', $pages->offers());

        $plain = self::config();
        unset($plain['offers']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice);
        $plainPages = new EmpirePagesController($view, $game, $auth, $csrf, $session, $lang);
        $this->assertSame('', $plainPages->offers(), 'no offers section: back to the empire page');
        $this->assertFalse(isset($plainPages->tabs()['tabs']['/empire/offers']));
    }

    public function testTheRoundPageSaysWhetherOffersAreOn(): void
    {
        $this->play();
        $features = [];
        foreach ($this->game->roundInfo($this->round) as $section) {
            foreach ($section['rows'] as $row) {
                $features[$row['key']] = $row['data'];
            }
        }
        $this->assertTrue($features['offers']);
        $plain = self::config();
        unset($plain['offers']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, $this->dice);
        foreach ($game->roundInfo($this->round) as $section) {
            foreach ($section['rows'] as $row) {
                if ($row['key'] === 'offers') {
                    $this->assertFalse($row['data']);
                }
            }
        }
    }

    // ------------------------------------------------------------------ resources off the market (#142)

    public function testAResourceThatSaysTradeFalseIsRefusedByTheMarkets(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->game->empires->change($ann->id, static function (Empire $e): void {
            $e->state = $e->state->with(['resources' => ['ore' => 50] + $e->state->resources]);
        });
        $m = $this->game->market;
        $this->refusal('not_tradable', fn() => $m->buy($ann->id, 'ore', 1));
        $this->refusal('not_tradable', fn() => $m->sell($ann->id, 'ore', 1));
        $this->refusal('not_tradable', fn() => $m->list($ann->id, 'ore', 10, 5));
        $this->refusal('not_tradable', fn() => $this->game->trade->offer($ann->id, $bob->id, ['ore' => 5], ['gold' => 5]));
        $this->refusal('not_tradable', fn() => $this->game->trade->offer($ann->id, $bob->id, ['gold' => 5], ['ore' => 5]));
        $this->assertSame(['food'], array_keys($m->prices($this->reload($ann))), 'not listed for sale');
        $this->assertSame(['food'], array_keys($this->game->afford->goods($this->reload($ann))));
        $this->assertSame(50, $this->reload($ann)->state->resources['ore'], 'nothing left it');
        $this->assertSame([], $this->db()->fetchAll('SELECT * FROM market_orders'));

        // food, which says nothing, trades as before; the other refusals are unchanged
        $this->assertSame(1, $m->list($ann->id, 'food', 10, 5) > 0 ? 1 : 0);
        $this->refusal('not_for_sale', fn() => $m->list($ann->id, 'gold', 10, 5));
        $this->refusal('not_for_sale', fn() => $m->buy($ann->id, 'gold', 1));
        $this->assertTrue($this->game->trade->offer($ann->id, $bob->id, ['gold' => 5], ['food' => 5]) > 0);
    }

    public function testThePlansAndTheMarketPageLeaveOutAResourceKeptOffTheMarket(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $session = new Session();
        $csrf = new Csrf($session);
        $lang = new Lang('test');
        $view = new View(['config' => static::$config, 'csrf' => $csrf, 'ruleset' => self::config(), 'gameName' => 'Test',
            'admin' => false, 'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
            'moduleLinks' => [], 'adminLinks' => []]);
        $auth = new PlayerAuth($session, $this->game->players);
        $auth->signIn($ann->userId);
        $page = (new EmpirePagesController($view, $this->game, $auth, $csrf, $session, $lang))->market();
        $this->assertContains('<option value="food">', $page);
        $this->assertNotContains('<option value="ore">', $page);
        $this->assertNotContains('value="ore"', $page);
    }

    // ------------------------------------------------------------------ another family

    public function testAnotherFamilyCanTakeOffers(): void
    {
        $this->play(); // a round to hang the offers on; the offers themselves know no empire
        $purse = new MemoryPurse();
        $boons = new MemoryBoons();
        $roster = new MemoryRoster();
        $roster->states = ['hero:1' => Roster::ACTIVE, 'hero:2' => Roster::ACTIVE, 'hero:3' => Roster::DEAD];
        $purse->held = ['hero:1' => ['coin' => 50]];
        $ran = [];
        $offers = new OffersService($this->db(), [
            'peddler' => ['price' => ['coin' => 20], 'gives' => ['resources' => ['gems' => 2], 'effects' => ['modifiers' => ['luck' => 1.2], 'hours' => 3]],
                'hours' => 4, 'chance' => 1],
            'omen' => ['action' => 'read_omen', 'params' => ['strength' => 3], 'chance' => 0],
        ], $purse, $boons, $roster, new NewsService($this->db(), $this->clock), $this->clock, $this->dice, null,
            function (Owner $o, string $key, array $params) use (&$ran): array {
                $ran[] = [$o->key(), $key, $params];
                return ['read' => true];
            });
        $this->assertSame(2, $offers->run($this->round), 'the dead hero gets none');
        $this->assertSame(0, $offers->run($this->round));
        $hero = new Owner('hero', 1, $this->round, 'Hero 1');
        $open = $offers->open($hero);
        $this->assertSame(['peddler', ['coin' => 20], self::T0 + 4 * self::HOUR], [$open[0]['kind'], $open[0]['price'], $open[0]['expires_at']]);

        $got = $offers->accept($hero, $open[0]['offer_id']);
        $this->assertSame(['coin' => 30, 'gems' => 2], $purse->held['hero:1']);
        $this->assertSame(['hero:1' => ['offer:peddler' => ['luck' => 1.2]]], $boons->held);
        $this->assertSame(['gems' => 2], $got['gave']);

        $omen = (int)$offers->post($hero, 'omen');
        $this->assertSame(['read' => true], $offers->accept($hero, $omen)['result']);
        $this->assertSame([['hero:1', 'read_omen', ['strength' => 3]]], $ran);
        $this->assertNull($offers->post(new Owner('hero', 3, $this->round, 'Hero 3'), 'omen'), 'out of play');

        $other = new Owner('hero', 2, $this->round, 'Hero 2');
        $this->refusal('not_enough', fn() => $offers->accept($other, $offers->open($other)[0]['offer_id']));
        $this->assertSame(1, $offers->closeAll($other));
        $this->assertSame([], $offers->open($other));
        $this->clock->advance(self::DAY);
        $this->assertSame(0, $offers->expire($this->round), 'the open ones were taken or closed');
    }
}

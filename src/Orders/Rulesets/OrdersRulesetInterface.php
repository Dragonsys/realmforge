<?php

declare(strict_types=1);

namespace RealmForge\Orders\Rulesets;

use RealmForge\Core\Random;
use RealmForge\Orders\Board;
use RealmForge\Orders\BoardView;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\RoundOutcome;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\SideSeat;
use RealmForge\Orders\SideStart;
use RealmForge\Orders\SideState;
use RealmForge\Orders\TurnOutcome;

/**
 * What the Orders engine asks of a ruleset (docs/ORDERS_PLAN.md#the-family-contract). A ruleset is mostly data: the sections
 * below are read from its config.php, with their defaults filled in, and ConfigOrdersRuleset implements all of it. A game with
 * rules of its own extends that class and overrides only the hooks it needs.
 *
 * The hooks are pure calculations on plain values, and they run inside the engine's transaction: they return what should
 * change and never write.
 */
interface OrdersRulesetInterface
{
    public function key(): string;

    public function name(): string;

    /** The family this ruleset belongs to: always `orders`. */
    public function family(): string;

    // ------------------------------------------------------------------ data

    /**
     * When turns end: `hour` (UTC, 0 to 23), `length_hours` (a divisor of 24), `first_window_hours` (how far away the first
     * deadline is at least) and `lock_seconds` (how long before a deadline order changes stop).
     * @return array{hour:int, length_hours:int, first_window_hours:int, lock_seconds:int}
     */
    public function turns(): array;

    /**
     * How a player gets a side: `mode` (`seats`: the config names each seat and what it starts with; `spawn`: the core's
     * placement picks the places), the `seats` (key => the seat's `start`, place key => unit type), the units a spawned side
     * `spawn`s with, and the most sides a round takes (`max`, null for any number)
     * and whether a player may give their units names (`rename_units`, off by default). `min_to_win` is the fewest sides in play (not
     * `out`) before a round can be won: while fewer are, the settlement does not ask `roundEnd()` at all, and the round runs on until its
     * time is up or an admin ends it (2 unless the ruleset says otherwise, which keeps a lone player from winning an empty board).
     * @return array{mode:string, seats:array<string,array{start:array<string,string>}>, spawn:list<string>, max:?int, rename_units:bool, min_to_win:int}
     */
    public function sides(): array;

    /**
     * The unit types: each with its `power`, whether it `moves`, the `terrain` it may enter (terrain keys of the map) and the
     * most one side may have of it (`limit`, null for no limit).
     * @return array<string,array{power:int, moves:bool, terrain:list<string>, limit:?int}>
     */
    public function unitTypes(): array;

    /**
     * The order types: `types` (hold, move, support when it is enabled, then the ruleset's extra ones), the `support` options
     * (`enabled`, and `foreign`: may a unit support another side's) and the `extra` types the ruleset declares, those of both scopes.
     * @return array{types:list<string>, support:array{enabled:bool, foreign:bool}, extra:list<string>}
     */
    public function orderTypes(): array;

    /**
     * The extra order types a side gives as a whole, with no unit to carry them (`scope: side` in `orders.extra`), each with whether it
     * takes a `place` (`required`, `optional` or `none`) and how many of it a side may give in one turn (`per_turn`). They are among
     * `orderTypes()`'s `types` and `extra`; an order of one of them is never given to a unit.
     * @return array<string,array{place:string, per_turn:int}>
     */
    public function sideOrders(): array;

    /**
     * The extra order types given to a unit (`scope: unit`, or no scope, in `orders.extra`), each with where its place may be: `none` (the
     * order names no place), `adjacent` (a place next to the unit that its type may enter, as a move names one) or `any` (any place of the
     * map). A type that does not say is null: the engine checks nothing of its place and offers the places next to the unit, and the
     * ruleset's `checkOrder()` decides, as it did before the setting existed. A type declared only by a ruleset class's `orderTypes()` is
     * not listed here, and is treated the same way.
     * @return array<string,array{place:?string}>
     */
    public function unitOrders(): array;

    /**
     * What happens to a unit that is pushed out: `dislodged` is `destroy` or `retreat`, and `retreat_choices` is how many places a
     * retreating unit may list.
     * @return array{dislodged:string, retreat_choices:int}
     */
    public function resolution(): array;

    /**
     * What a silent side costs itself: it is marked dormant after `dormant_after` turns with no order at all, and is out of play
     * `out_after` turns after that (either may be null, which turns the step off).
     * @return array{dormant_after:?int, out_after:?int}
     */
    public function idle(): array;

    /**
     * What a turn report shows: `reveal` (`all`: the orders that caused every event a side sees; `seen`: the orders of units it
     * saw; `none`: outcomes only) and how long reports are `keep`t (`round`).
     * @return array{reveal:string, keep:string}
     */
    public function reports(): array;

    /** How a side scores: points for each unit it still has. @return array{unit:int} */
    public function scoring(): array;

    /**
     * How the rankings treat sides with the same score: `tiebreak` is `units` (the default: the side with more units in
     * play ranks higher) or `none` (sides with the same score are level). Sides still level share a rank; the order among them is only the order they joined in.
     * @return array{tiebreak:string}
     */
    public function rankings(): array;

    /** The core's `map` section with its defaults filled in (MapSpec::normalize()); an Orders ruleset always has one. @return array<string,mixed> */
    public function map(): array;

    // ------------------------------------------------------------------ the core's sections

    /** @return array{hide:list<string>, order:list<string>, links:list<array{key:string, label:string, path:string, audience:string}>} */
    public function navigation(): array;

    /** The ruleset's own addresses for the game's pages: engine path (no leading slash) => its path. @return array<string,string> */
    public function paths(): array;

    /** @return list<string> the engine columns of the rankings table the ruleset leaves out */
    public function rankingsHide(): array;

    /** @return array{width:?string, pages:array<string,array{columns:int, proportion:?string, place:array<string,list<string>>}>} */
    public function layout(): array;

    /** @return array{base:array<string,mixed>, themes:array<string,array<string,mixed>>, default:?string} */
    public function theme(): array;

    /** @return array<string,mixed> the `images` section as Images::normalize() gives it */
    public function images(): array;

    /** Whether players may write to each other (the `messages` section). @return array{players:bool} */
    public function messages(): array;

    /** The names the ruleset offers its rounds (the `round.names` list). @return list<string> */
    public function roundNames(): array;

    /**
     * How the engine's computer players play this ruleset (the optional `computer` section, docs/RULESETS.md#computer-players-orders), with
     * the defaults filled in. `strategy` names a class in the ruleset's src/ that plays instead of the built-in one; `aggression` (0 to 3)
     * scales how readily a computer attacks, and a personality may have its own; `values` says which ground is worth taking (a number from
     * 0 to 10 for a terrain or for a single place); `orders` says how to play the ruleset's own order types (`weight` from 0 to 10, `never`,
     * the `place` an order names and the fixed `extra` values it carries); `names` are words for made-up account names and, in a game whose
     * sides are spawned, for the sides themselves.
     * @return array{strategy:?string, aggression:float, personalities:array<string,array{aggression:?float}>,
     *     values:array{terrain:array<string,int>, places:array<string,int>},
     *     orders:array<string,array{weight:?int, never:bool, place:?string, extra:array<string,int|string>}>,
     *     names:array{players:list<string>, sides:list<string>}}
     */
    public function computer(): array;

    /** What the ruleset lets modules do: its `modules` section as given (ModuleLimits::of() reads it). */
    public function modules(): mixed;

    // ------------------------------------------------------------------ hooks

    /** The units and the places a new side begins with. @param array<string,mixed> $choices what the player chose when joining */
    public function startSide(SideSeat $seat, array $choices): SideStart;

    /**
     * A refusal key for an order of an extra type the ruleset declared, or null when it is allowed. The engine checks the shape of
     * every order and the core types completely and asks only about types it does not know; the check may use only what the
     * writer could know: the BoardView says who the writer is (their side's id, seat and own values) as well as what they can see.
     *
     * An order that a side gives as a whole (an extra type with `scope: side`, see sideOrders()) comes here too, once the engine has checked
     * its type, its place and the count. Its draft has `unit` 0 (OrderDraft::isForSide() says so), the place in `to` (null for none) and the
     * order's values in `extra`; the BoardView's `own` lists all the side's units in play, since none of them carries it.
     */
    public function checkOrder(OrderDraft $order, BoardView $board): ?string;

    /**
     * The places an order of an extra type may name, for the orders that may name any place of the map: a unit's order whose `place` is `any`
     * (see unitOrders()) and an order a side gives as a whole that takes a place (see sideOrders()). It is optional. The default returns null,
     * meaning every place of the map, so a ruleset that leaves it alone is offered and played as before. A ruleset that returns a list narrows
     * what the order page offers and what the computer players pick from: a raise that can only go on one of the side's own homes lists those
     * homes, and the form shows three places, not fifty-two. An empty list says the order has nowhere to go for this side right now, and the
     * page leaves it out.
     *
     * $board is the side's own view (see BoardView) and $type the order's type. The list only guides the choice. The engine's checks and
     * `checkOrder()` still decide every order, so a ruleset that wants a place off the list refused says so there. It
     * runs whenever an orders page or a computer player's view is drawn, so it reads and calculates and never writes. The answer is checked
     * before it is used (anything that is not the key of a place of the map is dropped, and so is a repeat), and a hook that throws is logged
     * and counts as null.
     * @return ?list<string> place keys, or null for every place of the map
     */
    public function orderPlaces(BoardView $board, string $type): ?array;

    /**
     * Runs after movement is decided, in the settlement's transaction. $random is seeded from the round and the turn number. $sides is every
     * side of the round, whatever its status, with its seat, its units in play now and its own values (`state`). The outcome lists the turn's
     * orders of the ruleset's own types. The result may carry news and notes, new `state` values for sides, units to create and units to
     * remove; the settlement applies them at once, before the scores are worked out and `roundEnd()` is asked (see SettleResult).
     * @param list<SideState> $sides
     */
    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult;

    /**
     * Who holds the places a ruleset keeps track of itself (a claim stored in a side's own values, say), as place key => side id, for the
     * Map page, the API's map and the computer players' view to show once the side's units have moved on. It is optional: the default holds
     * nothing, and a game that leaves it alone is drawn exactly as before. A place that is not named is held by nobody, and the answer is
     * checked before it is used (an unknown place, a side that does not exist or is out of play, or a value that is not a side id is dropped,
     * and a hook that throws is logged and counts as no answer), so the page never breaks on it.
     *
     * Holding is public, like the rankings: whoever may see a place sees who holds it, in sight or not, so the answer must not give away
     * anything a side would not show openly. $board is the round as it stands (every unit in play, where it stands); $sides is every side of
     * the round with its own values (`state`). It runs when a page is drawn, so it reads and calculates and never writes.
     * @param list<SideState> $sides
     * @return array<string,int>
     */
    public function placeOwners(Board $board, array $sides): array;

    /**
     * Whether a side can never act again and is beaten. It is optional: the default is false for every side, so a ruleset that leaves it
     * alone is settled exactly as before, and a side that has lost everything simply goes quiet until the idle settings put it out. The
     * settlement asks it for each side still in play (not `out`) once the turn's moves are made and everything `settle()` asked for is
     * applied, so $side has its units and its own values as that left them and $board is the round as it now stands. A side it answers
     * true for is put out at once, before the scores are worked out and before `sides()['min_to_win']` is counted, so it counts towards
     * neither a win nor a held-back one that same turn; the news and a note in the side's own report say it was beaten. Its units, if it has
     * any, stay where they stand, as those of a side that went out for staying silent do. It is asked again every turn until it says yes,
     * a side that is out is never asked, and an out side does not come back. A hook that throws is logged and counts as false for that side.
     * Answer true only when nothing in the ruleset could ever give the side a unit again.
     */
    public function beaten(SideState $side, Board $board): bool;

    /** A side's score. */
    public function score(SideState $side): int;

    /**
     * Whether the round ends now: a winner or a reason, or null to go on. It is asked only while at least `sides()['min_to_win']` sides
     * are in play.
     * @param list<SideState> $sides
     */
    public function roundEnd(array $sides, Board $board): ?RoundOutcome;
}

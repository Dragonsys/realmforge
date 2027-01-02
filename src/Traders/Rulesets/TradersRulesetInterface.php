<?php

declare(strict_types=1);

namespace RealmForge\Traders\Rulesets;

use RealmForge\Core\Random;
use RealmForge\Traders\Universe;

/**
 * What the Traders engine asks of a ruleset (docs/TRADERS_PLAN.md). A ruleset is mostly data: the sections below are read from its
 * config.php with their defaults filled in, and ConfigTradersRuleset implements all of it. A game with rules of its own extends that
 * class and overrides only the hooks it needs, as in the Saga family.
 *
 * The hooks are pure calculations on plain values, and they run inside the engine's transaction: they return what should change and
 * never write. This is the contract as phase 2, part 1 settled it (the universe and its zones). Later parts add the sections and hooks
 * of ships, turns, travel, ports and trade as the services that call them are built.
 */
interface TradersRulesetInterface
{
    public function key(): string;

    public function name(): string;

    /** The family this ruleset belongs to: always `traders`. */
    public function family(): string;

    // ------------------------------------------------------------------ data

    /**
     * The shape of a round's universe (the `universe` section): how many `sectors` it has, its `radius` in light-years, the `layout`
     * (only `web` so far), how many extra two-way links each sector gets on top of the chain that closes the loop (`extra_links.min` to
     * `extra_links.max`), the most links any sector may have (`max_links`) and the `name` of a sector, in which {n} is its number.
     * @return array{sectors:int, radius:int, layout:string, extra_links:array{min:int, max:int}, max_links:int, name:string}
     */
    public function universe(): array;

    /**
     * How big the free-port zone and the conflict zone are (the `zones` section), each as a `percent` of the sectors and a `min` number
     * of them, and the `colors` the galaxy map draws the four zones in (zone key => #rrggbb). Concord Space is no setting: it is sector 1
     * and the sectors it is linked to.
     * @return array{free_port:array{percent:int|float, min:int}, conflict:array{percent:int|float, min:int}, colors:array<string,string>}
     */
    public function zones(): array;

    /**
     * The core's `map` section this ruleset's universe is drawn and stored on: a graph of `universe.sectors` places, one terrain for each
     * zone, with the core's ceiling for a graph raised to what a universe needs (MapSpec::MAX_PLACES_LARGE). It is made from the two
     * sections above, so a ruleset does not write it.
     * @return array<string,mixed> as MapSpec::normalize() gives it
     */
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

    /** What the ruleset lets modules do: its `modules` section as given (ModuleLimits::of() reads it). */
    public function modules(): mixed;

    // ------------------------------------------------------------------ hooks

    /**
     * The universe of a new round: the sectors with their places and zones, and the links between them. The rolls are made through
     * $random, so a test that fixes it fixes the universe. The plain game makes the random web from universe() and zones(); a ruleset
     * class overrides this for a layout of its own. What it returns is checked (Universe::problems()) before it is stored.
     */
    public function makeUniverse(Random $random): Universe;
}

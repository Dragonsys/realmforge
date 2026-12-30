<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A running game of one family, built once per request (or test). The core's pages (front page, rankings, news,
 * accounts, admin) and the scheduler reach the game only through this.
 */
interface FamilyGame
{
    public function players(): Players;

    /** The hook points modules join in: the core's (Hooks::CORE) and the family's own. */
    public function hooks(): Hooks;

    /**
     * The host for a module on API 2 (docs/MODULES.md#the-host), bound to the module's name so the ruleset's limits for it
     * apply: what lets the module play a move for a player in one transaction.
     */
    public function moduleHost(string $module): ModuleHost;

    /** The game's dice: the one source every roll of the game goes through, so a test that fixes it fixes a module's too. */
    public function random(): Random;

    /**
     * What the running ruleset lets a module do (its entry in the `modules` section), or null when the ruleset has no
     * entry for it.
     */
    public function moduleLimits(string $module): ?ModuleLimits;

    public function rounds(): RoundService;

    public function news(): NewsService;

    /**
     * The round's leaders, best first: by score, or by another number the family ranks by ($sort; an unknown one
     * sorts by score, and an empty one by what the family ranks the round by).
     * @return list<array<string,mixed>> rows with at least rank, name and score
     */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array;

    /**
     * The round's fallen, latest to fall first, shown below the leaders; empty when the game has none or its ruleset
     * hides them. Each has at least name, status, reason (a key) and at (when it fell).
     * @return list<array<string,mixed>>
     */
    public function fallen(int $roundId): array;

    /**
     * The round's daily titles and their holders, in the ruleset's order; empty when the game has none. Days and
     * points are null while the game hides them until the round ends.
     * @return list<array{title:string, owner:?string, name:?string, id:?int, since:?int, days:?int, points:?int}>
     */
    public function titles(int $roundId): array;

    /** How many players (empires, characters, ships) are in play in the round: the number the game list shows. */
    public function playerCount(int $roundId): int;

    /**
     * How many of the players in play in the round acted at or after $since (a Unix time): the game list's active players. It is
     * never more than playerCount(). The empire family counts an empire whose last turn was spent then, or that was founded then.
     */
    public function activePlayerCount(int $roundId, int $since): int;

    /**
     * Whether a new player can join the running round now: a round is running (or a tournament is taking sign-ups) and
     * the ruleset has not closed joining. False with no round.
     */
    public function signupOpen(): bool;

    /**
     * The round's settings for the public Round page and GET /api/v1/round, as sections the family words itself (it
     * knows its ruleset's language): each section has a `key`, a `title`, an optional `note` and its `rows`, each with a
     * `key`, a `label`, the `value` as text and the raw `data` behind it (null, a number, a boolean, a list or a map).
     * A family shows only the sections its ruleset uses; one with nothing to show returns an empty list, and so does a
     * round that does not exist.
     * @return list<array{key:string, title:string, note:?string, rows:list<array{key:string, label:string, value:string, data:mixed}>}>
     */
    public function roundInfo(int $roundId): array;

    /**
     * The round modifiers an admin may start a round with, worded in the ruleset's language: the ruleset's own and the
     * engine's that fit it, each only when it works with the ruleset's config. Empty when the game has none.
     * @return list<array{key:string, name:string, description:string}>
     */
    public function roundModifiers(): array;

    /**
     * The round modifiers a round was started with, worded: what the Round page's `modifiers` section and the admin
     * dashboard list. Empty for a round without any or one that does not exist.
     * @return list<array{key:string, name:string, description:string}>
     */
    public function roundModifiersOf(int $roundId): array;

    /**
     * The goals an admin may start a round with, worded: the ruleset's own and the engine's that fit it. `kind` is
     * `first_to` or `best`; `target` is a first-to goal's default number (null for none). Empty when the game has none.
     * @return list<array{key:string, name:string, description:string, kind:string, measure:string, target:?int}>
     */
    public function roundGoals(): array;

    /**
     * The goal a round was started with, worded, or null for none (and for a round that does not exist).
     * @return array{key:string, name:string, description:string, kind:string, measure:string, target:?int}|null
     */
    public function roundGoalOf(int $roundId): ?array;

    /**
     * The seasons an admin may start a round with, worded: each with its length (null where the ruleset gives a set end
     * day), the names of its modifiers and goal, and whether it is a tournament (with the hours of its sign-up).
     * @return list<array{key:string, name:string, description:string, days:?int, modifiers:list<string>, goal:?string,
     *     tournament:bool, signup_hours:int}>
     */
    public function roundSeasons(): array;

    /**
     * The season a round was started with, or null for none (and for a round that does not exist).
     * @return array{key:string, name:string, description:string, tournament:bool, signup_hours:int}|null
     */
    public function roundSeasonOf(int $roundId): ?array;

    /**
     * Notes for the player shown under every page's header, such as stored turns about to overflow; empty when there
     * are none.
     * @return list<string>
     */
    public function notes(int $userId): array;

    /** The page a signed-in player starts from, for example /empire (or the path the ruleset gives it). */
    public function homePath(): string;

    /**
     * The web paths the ruleset gives the game's own pages (its `paths` section): url() turns an engine path such as
     * /empire/bank into the address to link, post to or redirect to. Views get it as `$paths`, modules through
     * ModuleContext::gameUrl().
     */
    public function paths(): GamePaths;

    /**
     * What the admin's player editor may change in a player's game (docs/CORE_SPEC.md#admin-panel), or null for a family that
     * offers nothing: the editor then shows only the account's half. The empire family edits the player's empire in the
     * running round.
     */
    public function playerEditor(): ?PlayerEditor;

    /**
     * Whether the player has an empire (a character, a ship...) in the running round, out of play or not; false with no
     * round running. The top navigation's audience `empire` asks.
     */
    public function hasEmpire(int $userId): bool;

    /**
     * The ruleset's `navigation` section with its defaults filled in (Rulesets\RulesetInterface::navigation()): `hide`
     * and `order` (lists of keys) and `links` (key, label, path and audience of the ruleset's own links), for Navigation.
     * @return array{hide:list<string>, order:list<string>, links:list<array{key:string, label:string, path:string, audience:string}>}
     */
    public function navigation(): array;

    /**
     * The engine columns of the rankings table the ruleset's `rankings.hide` leaves out (Rulesets\RulesetInterface::rankingsHide()):
     * `land`, `population`, `networth` and `title_points`. Empty when it hides none.
     * @return list<string>
     */
    public function rankingsHide(): array;

    /**
     * The ruleset's `layout` section with its defaults filled in (Rulesets\RulesetInterface::layout()), for the page views.
     * @return array{width:?string, pages:array<string,array{columns:int, proportion:?string, place:array<string,list<string>>}>}
     */
    public function layout(): array;

    /**
     * The ruleset's `theme` and `themes` sections with their defaults filled in (Rulesets\RulesetInterface::theme()), for
     * Themes.
     * @return array{base:array<string,mixed>, themes:array<string,array<string,mixed>>, default:?string}
     */
    public function theme(): array;

    /**
     * The ruleset's `images` section with its defaults filled in (Rulesets\RulesetInterface::images()): the logo, the banner
     * and a picture per race, unit, building and so on, as file names in the package's assets folder, for Images.
     * @return array{logo:?string, banner:?string, favicon:?string, logo_has_name:bool, races:array<string,string>, units:array<string,string>,
     *   buildings:array<string,string>, land_types:array<string,string>, ops:array<string,string>,
     *   attack_types:array<string,string>, resources:array<string,string>, terrain:array<string,string>}
     */
    public function images(): array;

    /**
     * The round's map (docs/CORE_SPEC.md#the-map), or null when the ruleset has no `map` section: the page, the API, the admin's
     * page and modules read the map through it.
     */
    public function map(): ?GameMap;

    /**
     * The player as the map knows them in the running round, for the viewer of a map: `kind` (`empire`) and `ref` (its id), or
     * null for a player with nothing on the map. A player who is many things at once (the Orders family: a side and all its
     * units) answers with `things` as well, a list of `{kind, ref}`: the viewer then sees what any of them sees, and every one of
     * them is `mine` on the map; its own `kind` and `ref` (`side` and the side's id) name where the explored places are
     * remembered (GameMap::sight()).
     * @return ?array{kind:string, ref:int, things?:list<array{kind:string, ref:int}>}
     */
    public function mapSubject(int $userId): ?array;

    /**
     * Paths of the game's own pages that its ruleset does not use, such as a market page for a game with no market. The
     * top navigation leaves out a link to one of them.
     * @return list<string>
     */
    public function pagesOff(): array;

    /** Register the family's timed tasks. */
    public function schedule(Scheduler $scheduler): void;

    /**
     * What the JSON API's GET /api/v1/me shows the player, besides their account.
     * @return array<string,mixed>
     */
    public function apiState(int $userId): array;

    /**
     * The JSON API's actions (POST /api/v1/actions/{name}): name => the parameters it reads, and what runs it for the
     * player. A run throws GameError when the game refuses.
     * @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}>
     */
    public function apiActions(): array;

    /**
     * The family's own lists in the JSON API (GET /api/v1/{name}): name => what answers it for the player, given the
     * query string. It throws GameError when the game refuses. A name may go on with placeholders, one segment each
     * (`reports/{turn}`), and what stands for them in the address follows the query as the last arguments.
     * @return array<string,callable(int,array<string,mixed>,string...):array<string,mixed>>
     */
    public function apiLists(): array;

    /**
     * The computer players (docs/CORE_SPEC.md#computer-players), or null for a family that has none.
     */
    public function computers(): ?ComputerPlayers;

    /** Register the family's own pages. */
    public function routes(Router $router, Web $web): void;
}

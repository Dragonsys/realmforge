<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\GameError;
use RealmForge\Core\Random;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\EditorContext;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TickReport;
use RealmForge\Engine\World;

/**
 * The contract between the engine and a game. The engine owns storage, time, transactions and every page; a ruleset
 * owns the numbers and the rules. ConfigRuleset implements all of it from rulesets/<key>/config.php, so a ruleset
 * with no special logic needs no PHP; one that has some extends ConfigRuleset and overrides only what differs.
 *
 * Every method here is a pure calculation: no database (editorFields() and editorSet() are the one exception), no clock, no
 * randomness except through what the engine passes in. That keeps rules testable and lets the engine run a tick inside its own transaction.
 *
 * The lists the engine asks for are the ruleset's config sections after validation (RulesetSchema). Each entry is
 * keyed by a short lowercase key that the engine stores and the language file names.
 */
interface RulesetInterface
{
    // ---------------------------------------------------------------- identity and time

    public function key(): string;

    public function name(): string;

    /** The engine family this ruleset belongs to: "empire" for every ruleset that implements this interface. */
    public function family(): string;

    public function turnModel(): TurnModel;

    /**
     * The pace numbers for the turn model (TurnModel::paceKeys()); for DailyTurns also an optional `clock` section
     * (Engine\DayClock).
     * @return array<string,mixed>
     */
    public function pace(): array;

    // ---------------------------------------------------------------- what an empire is made of

    /**
     * @return array<string,array<string,mixed>> resource key => start, role (money/food), decay, safe, and `trade`
     *     (false keeps the resource off the markets and out of deals; offers and events may still give or take it)
     */
    public function resources(): array;

    /** @return array<string,array<string,mixed>> land type key => start, produces, housing, upkeep */
    public function landTypes(): array;

    /**
     * @return array<string,array<string,mixed>> building key => cost, requires, excludes, races, modifiers, build_turns,
     *     acres, land, refund
     */
    public function buildings(): array;

    /** @return array<string,array<string,mixed>> unit key => cost, upkeep, food, attack, defence, role, races */
    public function units(): array;

    /** @return array<string,array<string,mixed>> job key => produces, wage, start, skill (empty without workers) */
    public function jobs(): array;

    /**
     * The building queue's settings: how many buildings may be under way at once (null: no limit) and the share of a
     * building's cost a demolish pays back when the building has no `refund` of its own.
     * @return array{slots:?int, refund:float}
     */
    public function construction(): array;

    /**
     * The ruleset's config section for a shared feature (docs/REALMFORGE_PLAN.md#shared-features), such as `pools`,
     * or null when the ruleset does not switch that feature on.
     */
    public function feature(string $key): mixed;

    /**
     * Upkeep debt, or null when unpaid upkeep is simply lost: `due_share` (the share of each tick's upkeep that must be
     * paid; the rest, and any shortfall, becomes debt) and `interest` (added to debt by each daily run).
     * @return ?array{due_share:float, interest:float}
     */
    public function debtRules(): ?array;

    /**
     * Raider camps, or null when the game has none: camp key => its starting `units`, `loot` (resources) and `land`, a
     * `refill` (null, or every so many hours some units, loot and land), a `cap` on each (default the start), and a
     * `strike` (null, or each day a `chance` to strike an empire with the `attack` type's battle, taking `share` of what
     * `takes` names, resources and/or land; `grudge` is the chance it goes after its last raider, `keep` the share of
     * the take it adds to its loot and land, and `grow` the share its units grow by after a win).
     * @return ?array{camps:array<string,array{units:array<string,int>, loot:array<string,int>, land:array<string,int>,
     *     refill:?array{every:int, units:array<string,int>, loot:array<string,int>, land:array<string,int>},
     *     cap:array{units:array<string,int>, loot:array<string,int>, land:array<string,int>},
     *     strike:?array{attack:string, chance:float, share:float, takes:list<string>, grudge:float, keep:float, grow:float}}>}
     */
    public function raiders(): ?array;

    /**
     * The shared tax, or null without one: the round `pool` it pays into, what it is a share `of` (`income` or
     * `upkeep`), its starting `rate` and the `min`/`max` the daily `drift` keeps it within, and the `payout` share of
     * the pool handed back each day.
     * @return ?array{pool:string, of:string, rate:float, min:float, max:float, drift:float, payout:float}
     */
    public function sharedTax(): ?array;

    /** An empire's weight in the shared tax's daily payout (all equal by default). */
    public function sharedTaxShare(EmpireState $state): float;

    /** @return array<string,array<string,mixed>> race key => modifiers, units, buildings (empty without races) */
    public function races(): array;

    // ---------------------------------------------------------------- what an empire can do

    /**
     * Focus actions (farm, mine, explore...): turns, boost, explore, and what one use costs and does besides the tick:
     * cost (resources), meters (meter key => change) and effects (timed modifiers: modifier, value, minutes).
     * @return array<string,array<string,mixed>>
     */
    public function actions(): array;

    /**
     * The ruleset's own actions, beyond focus actions, attacks and ops (set up a stand, show respect, settle land),
     * with defaults filled in: params (a list of target, item, amount), items (the keys an item may be), max_amount,
     * turns ([lowest, highest]: a range is rolled with the dice), cost (resources; times the amount when there is
     * one), in_protection (may be used while either side is protected), queue (null: at once; 'nightly'; or minutes
     * to wait), page (the page it is offered on), kind (null, or a word such as research that treaty `shares` name),
     * requires (null, or war: the target, or with no target some empire, must be at war with the actor), on_out (false;
     * true: the target is an empire that is out of play, which the action may bring back with ActionResult::restore()),
     * and the settings ConfigRuleset::perform() reads: gives, meters,
     * effects, news and convert (land of one type turned into another: from, to, acres or share).
     * @return array<string,array{params:list<string>, items:list<string>, max_amount:int, turns:array{0:int,1:int},
     *     cost:array<string,int|float>, in_protection:bool, queue:int|string|null, page:string, kind:?string, requires:?string,
     *     on_out:bool, gives:array<string,int|float>,
     *     meters:array<string,int|float>, effects:list<array<string,mixed>>, news:bool, convert:array<string,mixed>|null}>
     */
    public function rulesetActions(): array;

    /**
     * attack type key => attackers, defenders, bonus, takes, share, and the optional battle (false: no units, no
     * battle), cost, consumes, daily, allies, counts, in_protection and retreat (docs/RULESETS.md).
     * @return array<string,array<string,mixed>>
     */
    public function attackTypes(): array;

    /**
     * Orders that travel: they leave now and take effect when they arrive (travel_minutes later), with the units sent
     * away from home meanwhile. Each: travel_minutes, turns (the cost: turns or action turns; none in WorldCalendar,
     * where an order is a day's planned action), units ('all' or a list), effect, loss (share of the units lost), and
     * the effect's own settings (explore: acres_per_unit, land_type).
     * @return array<string,array<string,mixed>>
     */
    public function orders(): array;

    /**
     * Combat settings with their defaults filled in: rounds, luck [min, max], loss_rate, turns, max_attacks (null: no
     * cap), max_hits (null), repeat_gain, min_score_ratio, morale (unrest level => multiplier), retreat (null: fight
     * the rounds), fronts (none: one battle), win (most or all fronts), leave_protection (false).
     * @return array{rounds:int, luck:array{0:float,1:float}, loss_rate:float, turns:int, max_attacks:?int,
     *     max_hits:?int, repeat_gain:float, min_score_ratio:float, morale:array<string,float>, retreat:?float,
     *     fronts:list<array{attackers:'all'|list<string>, defenders:'all'|list<string>}>, win:string,
     *     leave_protection:bool}
     */
    public function combat(): array;

    /**
     * Diplomacy settings with their defaults filled in; max_wars is the most wars an empire may have declared at once
     * (null: no limit). `alliances` and `aid` switch those two parts of the game off (default on; with alliances off
     * `alliance_size` is ignored).
     * @return array{require_war:bool, aid_turns:int, aid_daily:int, aid_share:float, alliance_size:?int, max_wars:?int,
     *     alliances:bool, aid:bool}
     */
    public function diplomacy(): array;

    /**
     * The `diplomacy.nations` section with its defaults filled in (docs/RULESETS.md#nations): `enabled` (off), the
     * `leader_title` (null: the language's `term.leader`), the `election` mode (`founder`: the leader stays the founder
     * and passes on by joining order; `vote`: the members elect), the `term_hours` of a leader (null: no term), how long
     * a vote stays open (`vote_hours`), what it takes to win (`win`: plurality or majority of the members), how a tie is
     * broken (`tie`: incumbent, networth or oldest member), `no_confidence` (null: no such vote; else the share of the
     * members who must file a motion to force an election) and whether alliances may have `relations` with each other.
     * @return array{enabled:bool, leader_title:?string, election:string, term_hours:?int, vote_hours:int, win:string,
     *     tie:string, no_confidence:?float, relations:bool}
     */
    public function nations(): array;

    /**
     * The `combat.group` section with its defaults filled in (docs/RULESETS.md#group-attacks): group attacks, where allies pool their
     * armies in one attack. `enabled` (off), the attack `types` that may be grouped (null: every one that sends units, goes at
     * once and targets empires), the join window in `window_minutes`, the fewest (`min_members`, 2) and most (`max_members`, null:
     * no limit) empires in one, whether `partners` with a treaty may join as well as alliance mates, whether a whole alliance
     * may be the target (`nations`, needs `diplomacy.nations`) and which of its members it is fought against
     * (`nation_target`: `strongest`, or `each` in turn), the `share` of the proportional gains each member gets, the `turns` each
     * pays on joining (null: the attack type's own cost), whether the opener may `launch_early` and may `cancel`.
     * @return array{enabled:bool, types:?list<string>, window_minutes:int, min_members:int, max_members:?int, partners:bool,
     *     nations:bool, nation_target:string, share:float, turns:?int, launch_early:bool, cancel:bool}
     */
    public function groupAttacks(): array;

    /**
     * The `navigation` section with its defaults filled in (docs/RULESETS.md#navigation): the keys of the top bar's links to
     * hide, the keys to put first, and the ruleset's own links (a key, the language key of its label, a path on this site
     * or an https:// address, and who sees it: all, players, empire or admin). Empty lists for a ruleset that sets nothing.
     * @return array{hide:list<string>, order:list<string>, links:list<array{key:string, label:string, path:string, audience:string}>}
     */
    public function navigation(): array;

    /**
     * The `paths` section (docs/RULESETS.md#paths): the web paths this ruleset gives the game's own pages, as engine path => its
     * own path, both without a leading slash (`'empire' => 'cart'` shows `/empire/bank` as `/cart/bank`). Entries that rename
     * nothing are left out. Empty for a ruleset that sets none: every page keeps the engine's path.
     * @return array<string,string>
     */
    public function paths(): array;

    /**
     * The engine columns the `rankings.hide` setting leaves out of the rankings table on the front page and the Rankings page
     * (docs/RULESETS.md#rankings): any of `land`, `population`, `networth` and `title_points`, each once. Empty for a ruleset
     * that sets nothing: every column the table always had.
     * @return list<string>
     */
    public function rankingsHide(): array;

    /**
     * The `layout` section with its defaults filled in (docs/RULESETS.md#layout): the page `width` (null when the ruleset sets
     * none: the engine's full width) and, per page with sections, its `columns`, `proportion` (null for equal columns) and
     * `place`: column name => the keys of the sections it holds, in order. No pages for a ruleset that sets nothing.
     * @return array{width:?string, pages:array<string,array{columns:int, proportion:?string, place:array<string,list<string>>}>}
     */
    public function layout(): array;

    /**
     * The `theme` and `themes` sections with their defaults filled in (docs/RULESETS.md#colours-and-themes): `base`, the
     * `theme` section (colours, font, stylesheet and background, each empty or null when not set; the one theme of a ruleset
     * with no `themes`, otherwise what every theme starts from), `themes` (key => the same four, the ruleset's own changes
     * only) and `default`, the `default_theme` key or null. Nothing set for a ruleset that sets nothing: the engine's colours.
     * @return array{base:array{colors:array<string,string>, font:?string, stylesheet:?string, background:?string},
     *   themes:array<string,array{colors:array<string,string>, font:?string, stylesheet:?string, background:?string}>, default:?string}
     */
    public function theme(): array;

    /**
     * The `images` section with its defaults filled in (docs/RULESETS.md#images): `logo`, `banner` and `favicon` (a file name in
     * the package's assets/ folder, or null), `logo_has_name` (a bool, false when not set: the logo carries the game's name) and, per kind (races, units, buildings, land_types, ops, attack_types, resources,
     * terrain), key => file name, empty for a kind with none. Nothing set for a ruleset that sets nothing.
     * @return array{logo:?string, banner:?string, favicon:?string, logo_has_name:bool, races:array<string,string>, units:array<string,string>,
     *   buildings:array<string,string>, land_types:array<string,string>, ops:array<string,string>,
     *   attack_types:array<string,string>, resources:array<string,string>, terrain:array<string,string>}
     */
    public function images(): array;

    /**
     * The `map` section with its defaults filled in (docs/RULESETS.md#map, MapSpec::normalize()), or null for a ruleset with
     * no map: nothing about such a game changes. The kind (grid, hex or graph), the size or places, the terrain with its
     * weights and colours, the smoothing, the name template, how empires are placed (`start`) and the `rules` (reach, travel
     * time and fog: `attack`, `op`, `travel` and `fog`, each with its defaults, which change nothing).
     * @return ?array<string,mixed>
     */
    public function map(): ?array;

    /**
     * The escape hatch for a map the built-in generator cannot make: the round's own layout, called once when the map is made
     * (at the round's start, or when the admin regenerates it) with the normalized section and the game's dice, which it must
     * use for any chance so the same dice give the same map. It returns `places` (each a `key`, whole `x` and `y` and a
     * `terrain` of the section; a grid or hex cell's key is its column and row such as `3_2`) and `links` (each [place, place,
     * weight], for a graph), within the limits (2,500 cells, 500 places); null (the default) uses the built-in generator.
     * @param array<string,mixed> $spec
     * @return ?array{places:list<array{key:string, x:int, y:int, terrain:string}>, links:list<array{0:string,1:string,2:int}>}
     */
    public function mapLayout(array $spec, Random $random): ?array;

    /**
     * The escape hatch for placement, called when `map.start.mode` is `class`: the key of the place a new occupant (kind
     * `empire`, `camp` or `item`, with the game's own id for it) goes on, chosen from $free (the places with room for it, each
     * a `key`, `seq`, `x`, `y` and `terrain`; $occupants is what stands on the map: `kind`, `ref` and `place`). Null (the
     * default) places it by the spread mode. It must name one of $free; anything else is a bug in the ruleset and stops the move.
     * @param list<array<string,mixed>> $free
     * @param list<array{kind:string, ref:int, place:string}> $occupants
     */
    public function mapPlace(string $kind, int $ref, array $free, array $occupants): ?string;

    /**
     * The escape hatch for reach (`map.rules`, docs/RULESETS.md#map-rules): may one thing act on another? $action is `attack` or
     * `op`, $type the attack type or op (null when any will do, as when the War page lists whom you may pick); $from and $to are
     * the empires (`kind`, `ref`) and the places they stand on (`place` the key, `x`, `y`, `terrain`); $distance is the steps, or link
     * weights, between them, null when no route joins them. True lets it through, false refuses it with `out_of_reach`, null (the
     * default) leaves it to the data rules. Called only when both stand on the map.
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     */
    public function mayReach(string $action, ?string $type, array $from, array $to, ?int $distance): ?bool;

    /**
     * The escape hatch for travel time: the minutes a trip takes, added to the attack type's own `travel_minutes` or the op's
     * `delay_minutes`. The arguments are those of mayReach(), and $minutes is what `map.rules.travel` gives. A whole number
     * (0 or more) replaces it; null (the default) keeps it.
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     */
    public function travelMinutes(string $action, ?string $type, array $from, array $to, ?int $distance, int $minutes): ?int;

    /**
     * The escape hatch for sight (fog of war): the keys of the places a viewer sees. $viewer is the empire (`kind`, `ref`) and its
     * `place`; $distances is every place key that can be reached from it with its distance (the viewer's own place is always
     * seen). A list of keys replaces the data rules, null (the default) keeps them. For the mode `explored`, the places returned are
     * the ones that become known.
     * @param array<string,mixed> $viewer
     * @param array<string,int> $distances
     * @return ?list<string>
     */
    public function sight(array $viewer, array $distances): ?array;

    /**
     * Message settings with their defaults filled in: `players` says whether players may write to each other (default
     * on). Off, the inbox stays for the game's own notices, read only.
     * @return array{players:bool}
     */
    public function messages(): array;

    /**
     * Protection settings with their defaults filled in: blocks, what protection keeps an empire out of (any of attack,
     * ops, trade, aid and market; default attack and ops).
     * @return array{blocks:list<string>}
     */
    public function protection(): array;

    /**
     * Defeat settings with their defaults filled in (docs/RULESETS.md#defeat-and-starting-over): `when` (the conditions
     * that bring an empire down: measure, at_most, state and reason), `rankings` (the rankings page lists the fallen),
     * `restart` (allowed, max, cooldown_hours, keeps, protection), `abdicate` (the state a player may give up to, or
     * null), and `idle_days` with `idle_action` (dead or delete). The defaults mean nobody ever falls.
     * @return array{when:list<array{measure:string, at_most:int|float, state:string, reason:string}>, rankings:bool,
     *     restart:array{allowed:bool, max:int, cooldown_hours:int, keeps:array<string,float>, protection:bool},
     *     abdicate:?string, idle_days:?int, idle_action:string}
     */
    public function defeat(): array;

    /**
     * The round's own rules with their defaults filled in (docs/RULESETS.md#rounds-that-end-from-play): `end`
     * (`remaining`: the round ends when this many empires or fewer are in play, null for never; `min_started`: not
     * unless it began with that many; `days_left`: in the last days of a round that has an end date the hook is asked
     * whatever the number in play, null for off), `join` (`close_below`: no new empire once the round had that many and
     * fewer are in play; `close_days_left`: none in the last days; `late`: `after_day` (0 is off), `scale` (resource, unit or
     * building => the share of its start amount kept, as a factor per day after `after_day`) and `floor`, the least share),
     * `ends_on_day` (1 to 28: a round ends at the end of the first such day at least `min_days` after it starts, or null
     * for a length in days), and `names` (the names the ruleset offers rounds that start on their own, after the admin's
     * own: a list of up to 64 characters each, empty for none). The defaults end a round only on its date, keep joining
     * open, scale nothing and name rounds by the server's pattern.
     * @return array{end:array{remaining:?int, min_started:int, days_left:?int},
     *     join:array{close_below:?int, close_days_left:?int, late:array{after_day:int, scale:array<string,float>, floor:float}},
     *     ends_on_day:?int, min_days:int, names:list<string>}
     */
    public function roundRules(): array;

    /**
     * The world market's goods (resource key => settings, with defaults filled in): price (money per unit at full
     * stock), stock, max_stock, refill_per_day, scarcity (how much dearer at empty stock: price x (1 + scarcity)),
     * holdings (how much the buyer's own holdings raise its price), sell_share (the share of the price paid when an
     * empire sells; 0: buying only). Empty: no world market.
     * @return array<string,array{price:float, stock:int, max_stock:int, refill_per_day:int, scarcity:float, holdings:float, sell_share:float}>
     */
    public function worldMarket(): array;

    /**
     * Player listings and trade deals, with defaults filled in, or null when the ruleset has neither. requires_treaty:
     * deals only between empires with a treaty in force (true: any; or a list of types); transport: unit => how much
     * one carries, so the goods each side sends in a deal must fit in its own units (empty: no limit); withdraw: false
     * keeps a listing up until it sells or runs out.
     * @return array{fee:float, listing_hours:int, max_listings:int, deal_hours:int, max_deals:int,
     *     requires_treaty:bool|list<string>, transport:array<string,float>, withdraw:bool}|null
     */
    public function trade(): ?array;

    /**
     * The action to auto-play for a turn the empire did not spend, or null for none: a WorldCalendar day slot with
     * nothing planned (null: a plain tick), and under DailyTurns a turn that would be lost (null: it is lost).
     */
    public function autoAction(EmpireState $state): ?string;

    /**
     * Whether autoAction() can name an action at all. Under DailyTurns the engine looks for turns to play only when
     * it does, so a ruleset with no automatic action costs nothing. ConfigRuleset says so when it has `autoplay`
     * rules, or a class overrides autoAction().
     */
    public function hasAutoplay(): bool;

    /** @return array<string,array<string,mixed>> op key => family (covert/magic), agent, cost, difficulty, effect */
    public function ops(): array;

    /**
     * Op groups (spell books), or null when ops need none: max (how many an empire may learn, plus its `+books` bonus)
     * and groups (group key => races, the races that may learn it; empty for all).
     * @return array{max:int, groups:array<string,array{races:list<string>}>}|null
     */
    public function opGroups(): ?array;

    /**
     * Treaty types: limit (null: none), binding_hours, peace (no attacks or hostile ops; default true), modifiers (for
     * both, while active), defend (share of the ally's army that joins a defence), covert (share of the ally's agents
     * that count against hostile ops), aid (may send aid), group (a key of treatyGroups(), whose limit covers every type
     * in it), and `proposer` and `acceptor`: the same settings for one side only (modifiers added to the shared ones;
     * defend and covert in place of the shared share), plus `tribute`, a share of that side's income each tick (one
     * number, or resource => share) paid to the other side.
     * @return array<string,array<string,mixed>>
     */
    public function treaties(): array;

    /** @return array<string,int> treaty group => most treaties of its types an empire may hold at once */
    public function treatyGroups(): array;

    /**
     * Modifiers a treaty gives one side on top of its settings, while it is in force: a treaty worth more with a bigger
     * partner, or the longer it lasts. $role is proposer or acceptor; $me and $partner are summaries (land, score,
     * networth) as last saved; $hoursHeld counts whole hours since it was signed.
     * @param array{land:int, score:int, networth:int} $me
     * @param array{land:int, score:int, networth:int} $partner
     * @return array<string,float> modifier => value, combined like the treaty's own
     */
    public function treatyModifiers(string $type, string $role, array $me, array $partner, int $hoursHeld): array;

    /**
     * Goods passing from one empire to another ($kind: deal, either side's part of a trade deal; or aid), before the
     * receiver gets them: return what arrives (some lost on the way, or turned into lesser goods) and the receiver's state
     * (changed, if the goods do more than add up). The sender has already paid; goods not returned are lost.
     * @param array<string,int> $goods item => count, resources and units
     * @return array{goods:array<string,int>, to:EmpireState}
     */
    public function onTransfer(array $goods, EmpireState $from, EmpireState $to, string $kind): array;

    /**
     * @return list<string> unrest levels from best to worst; an empire starts on the first. Empty when the ruleset
     *         has no unrest: the tick leaves the level alone and the pages hide it.
     */
    public function unrestLevels(): array;

    /**
     * @return array<string,mixed> population settings: start, growth, tax_rate (min, default, max), ... Empty when
     *         the ruleset has no people: the tick collects no tax, feeds nobody and grows nothing, and the pages hide
     *         the population and the tax rate.
     */
    public function population(): array;

    /**
     * Meters: figures an empire holds between a lowest and a highest value (popular support, morale, approval), with
     * defaults filled in: start, min, max, toward (null: no drift), drift (moved toward `toward` per tick), hungry
     * and unpaid (the change in a tick when the empire goes hungry or leaves upkeep unpaid). Empty: no meters.
     * @return array<string,array{start:float, min:float, max:float, toward:?float, drift:float, hungry:float, unpaid:float}>
     */
    public function meters(): array;

    /**
     * The daily cap on ops across all of them, or null for none: per_day, and the ops that do not count (exempt).
     * Each empire's `+ops` bonus raises its own cap.
     * @return array{per_day:int, exempt:list<string>}|null
     */
    public function opLimits(): ?array;

    /**
     * Military settings with defaults filled in: buy (false: units come only from production, never from training);
     * market: unit => how many the whole round may train a day (units not listed have no limit).
     * @return array{buy:bool, market:array<string,int>}
     */
    public function military(): array;

    /**
     * Turns a management step costs (0 when the ruleset sets none): build (a build order), train (a training order),
     * trade (offering or accepting a trade deal, listing goods or buying a listing) and treaty (proposing or accepting).
     * @return array{build:int, train:int, trade:int, treaty:int}
     */
    public function management(): array;

    /**
     * @return array<string,int|float>|null the shared land market (stock, max_stock, refill_per_day, price,
     *         price_per_acre, max_per_turn, starter_acres, and optionally window_minutes: the allowance resets on that
     *         window instead of on turns), or null when land only comes from exploring
     */
    public function landMarket(): ?array;

    // ---------------------------------------------------------------- questions the engine asks

    /** The key of the resource with this role (money, food), or null. */
    public function resourceWithRole(string $role): ?string;

    /** The product of every modifier with this name that applies to the empire (1.0 when none). */
    public function modifier(EmpireState $state, string $name, ?string $action = null): float;

    /**
     * The sum of every additive bonus with this name (a modifier named `+attacks`, `+turns` and so on) that applies
     * to the empire (0.0 when none). Bonuses come from the same places as modifiers.
     */
    public function bonus(EmpireState $state, string $name, ?string $action = null): float;

    /**
     * Where the empire's standing modifiers and bonuses come from, for the player to see: its race, each building it
     * owns that has any (with the share per_building gives for the count owned) and each option chosen in a choice
     * setting. A ruleset whose modifier() or bonus() adds modifiers of its own lists each of its rules as kind `rule`,
     * keyed by the rule's name (`tech`, `region:ridge`), so the player sees them and their totals. Timed effects and
     * treaties are the store's (EmpireStore::effectSources()); a turn's action boost, and modifiers that hold only
     * during an action, are not here. A round modifier's own modifiers (every empire gets them) are kind `round`, keyed
     * `round:<key>`, with its `name` when the ruleset gives one.
     * @return list<array{kind:'race'|'building'|'setting'|'rule'|'round', key:string, count:int,
     *     modifiers:array<string,float>, name?:?string}>
     */
    public function modifierSources(EmpireState $state): array;

    /**
     * The round modifiers a round may be started with (Rulesets\RoundModifiers::catalogue()): key => `name` and
     * `description` (null for a built-in, which the engine words in lang), whether it is `builtin`, and its `set`,
     * `scale`, `off` and `modifiers`. A look at the config; whether a built-in works with it is known by trying it
     * (chooseRoundModifiers()).
     * @return array<string,array{name:?string, description:?string, builtin:bool, set:array<string,mixed>,
     *     scale:array<string,int|float>, off:list<string>, modifiers:array<string,int|float>}>
     */
    public function roundModifiers(): array;

    /**
     * A choice of round modifiers checked as a whole against this ruleset as its package gives it, whether or not a
     * choice is applied to it now (docs/RULESETS.md#round-modifiers): the keys, each once, in the order they apply in.
     * @param array<int|string,mixed> $keys
     * @return list<string>
     * @throws InvalidRoundModifiers an unknown key, or a result that is not a good ruleset
     */
    public function chooseRoundModifiers(array $keys): array;

    /**
     * This ruleset with a choice of round modifiers applied (the same class, built from the changed config). The
     * choice replaces any already applied: it is made on the ruleset as its package gives it.
     * @param array<int|string,mixed> $keys
     * @throws InvalidRoundModifiers
     */
    public function withRoundModifiers(array $keys): RulesetInterface;

    /**
     * The round modifiers already applied to this ruleset, in the order they applied in (none for the ruleset as its
     * package gives it).
     * @return list<string>
     */
    public function activeRoundModifiers(): array;

    /**
     * The round goals a round may be started with (Rulesets\RoundGoals::catalogue()): key => `name` and `description`
     * (null for a built-in, which the engine words in lang), whether it is `builtin`, its `measure` and `kind`
     * (`first_to` or `best`) and the default `target` of a first-to goal (null for none).
     * @return array<string,array{name:?string, description:?string, builtin:bool, measure:string, kind:string, target:?int}>
     */
    public function roundGoals(): array;

    /**
     * A goal and its target checked for a round to start with (docs/RULESETS.md#round-goals): a first-to goal needs a
     * target, the number given or the goal's default; a `best` goal has none.
     * @return array{key:string, measure:string, kind:string, target:?int}
     * @throws \InvalidArgumentException an unknown key, or a first-to goal without a good target
     */
    public function chooseRoundGoal(mixed $key, mixed $target): array;

    /**
     * The ruleset's seasons (Rulesets\RoundSeasons::catalogue()): key => `name`, `description` (or null), the round's
     * length in `days` (null where the ruleset gives a set end day), its round `modifiers` (keys), its `goal` (a key and
     * a target) and whether it is a `tournament` (with its `signup_hours`).
     * @return array<string,array{name:string, description:?string, days:?int, modifiers:list<string>,
     *     goal:?array{key:string, target:?int}, tournament:bool, signup_hours:int}>
     */
    public function seasons(): array;

    /**
     * A season checked as a whole for a round to start with: its modifiers go through chooseRoundModifiers() (so the
     * ruleset class's refusal of the result counts) and its goal through chooseRoundGoal(). Returns what the round gets.
     * @return array{key:string, name:string, description:?string, days:?int, modifiers:list<string>,
     *     goal:?array{key:string, measure:string, kind:string, target:?int}, tournament:bool, signup_hours:int}
     * @throws InvalidRoundSeason not a season of this ruleset
     * @throws \InvalidArgumentException a goal that does not fit
     * @throws InvalidRoundModifiers modifiers that do not work together
     */
    public function chooseSeason(mixed $key): array;

    /**
     * The attack's power in one battle round, after the unit stats, modifiers, morale, the attack type's bonus and the
     * dice. Return it unchanged for an ordinary attack; a ruleset can scale it, say by the size of the defender's army.
     * The defender's units include any its allies lent.
     */
    public function attackPower(string $type, float $power, EmpireState $attacker, EmpireState $defender): float;

    /**
     * The defence's power in one battle round, after the unit stats, modifiers (against.<type> included), morale and
     * the dice. $units holds the units fighting this round: attackers and defenders (allies' and extra defenders
     * included). Return it unchanged for an ordinary battle.
     * @param array{attackers:array<string,int>, defenders:array<string,int>} $units
     */
    public function defencePower(string $type, float $power, EmpireState $attacker, EmpireState $defender, array $units): float;

    /** A side's morale in battle, a multiplier on its power; ConfigRuleset reads combat.morale by unrest level. */
    public function battleMorale(EmpireState $state): float;

    /**
     * An op on another empire: the chance it works (0 to 1) and the chance a failed caster is named to the target.
     * $ratio is the caster's strength over the target's (OpService::ratio(), INF when the target has no agents).
     * ConfigRuleset: the chance that ratio x a roll on combat.luck reaches the op's difficulty, and the op's exposure
     * (default 0.5) times the caster's `exposure` modifier.
     * @return array{chance:float, exposure:float}
     */
    public function opChance(string $op, float $ratio, EmpireState $caster, EmpireState $target): array;

    /**
     * Runs after an op, worked or failed, once its built-in effect is applied. Returns caster and target (the new
     * states; for an op on the caster's own empire $target is the caster too, and the engine keeps `caster`), effects
     * (timed: side caster or target, modifier, value, minutes), notices (private news: side, event, params) and
     * result (added to what the caster is told). It may also return `defeat`, a fall the numbers do not show, as
     * `['side' => 'caster'|'target', 'state' => 'dead'|'out', 'reason' => key]` (or a list of them), and `end_round`, an
     * end of the round as `['winner' => empire id|'caster'|'target'|null, 'reason' => key]`. ConfigRuleset changes nothing.
     * @return array{caster:EmpireState, target:EmpireState, effects:list<array{side:string, modifier:string,
     *     value:float, minutes:int}>, notices:list<array{side:string, event:string, params:array<string,mixed>}>,
     *     result:array<string,mixed>, defeat?:array<mixed>, end_round?:array<mixed>}
     */
    public function opOutcome(string $op, bool $success, float $ratio, EmpireState $caster, EmpireState $target): array;

    /**
     * Fight a battle. ConfigRuleset fights Engine\Battle; a ruleset may fight its own, returning the same shape (the
     * engine checks it): won, rounds, attack, defence, attacker_losses and defender_losses (unit => lost, never more
     * than fought), and defenders (the units that defended).
     * @param array<string,int> $sent the attacker's units
     * @return array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>, defenders:array<string,int>}
     */
    public function fight(string $type, EmpireState $attacker, array $sent, EmpireState $defender, Random $random): array;

    /**
     * Units that join the defence for this battle only (a draft), on top of the defender's own; none by default.
     * @return array<string,int>
     */
    public function extraDefenders(string $type, EmpireState $defender): array;

    /**
     * After a battle with extra defenders: what becomes of those that survived ($survivors, unit => count). The
     * defender's own losses are already taken off; by default the survivors go home and are not kept.
     * @param array<string,int> $extra @param array<string,int> $survivors
     */
    public function settleExtraDefenders(string $type, EmpireState $defender, array $extra, array $survivors): EmpireState;

    /**
     * What an attack does once its battle is over, won or lost. The engine has already brought the attacker's
     * survivors home and taken the defender's losses off; it saves the two states this returns.
     *
     * - attacker, defender: both empires' new states.
     * - gains: what moved from the defender to the attacker, per key (shown as taken).
     * - destroyed: what the defender lost without the attacker gaining it, per key.
     * - effects: timed effects for either side, stored like a spell's: side (attacker or defender), modifier, value
     *   (a multiplier) and minutes.
     * - defeat (optional): a fall the numbers do not show, as `['side' => 'attacker'|'defender', 'state' => 'dead'|'out',
     *   'reason' => key]` (or a list of them), such as a killed leader.
     * - end_round (optional): the battle ends the round, as `['winner' => empire id|'attacker'|'defender'|null,
     *   'reason' => key]`.
     *
     * @param array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>, defenders:array<string,int>} $battle
     * @param float $share the attack type's share after cuts for repeat attacks
     * @return array{attacker:EmpireState, defender:EmpireState, gains:array<string,int>, destroyed:array<string,int>,
     *     effects:list<array{side:string, modifier:string, value:float, minutes:int}>, defeat?:array<mixed>,
     *     end_round?:array<mixed>}
     */
    public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array;

    /**
     * Perform one of the ruleset's own actions (rulesetActions()). The engine has checked the parameters, the
     * protection and the round, and paid the turns and the cost; it saves what this returns in the same transaction.
     *
     * @param array{item?:string, amount?:int} $params the action's item and amount, when it takes them
     * @throws \RealmForge\Core\GameError to refuse (nothing is kept, the cost included)
     */
    public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult;

    /** Why the empire may not build one more of a building (race, requires, excluded, max), or null when it may. */
    public function cannotBuild(EmpireState $state, string $building): ?string;

    /** True when the empire's race may train the unit. */
    public function mayTrain(EmpireState $state, string $unit): bool;

    /**
     * The skill $count new workers in a job with `skill` start at; their hire pulls the job's average toward it. A
     * ruleset can raise it, say for an empire with a building that trains recruits.
     */
    public function onHire(EmpireState $state, string $job, int $count): float;

    /** True when the empire may cast the op now, beyond its group and tier (ConfigRuleset: always). */
    public function mayCast(EmpireState $state, string $op): bool;

    /**
     * The settings a player sets for the empire, with defaults filled in: key => kind (shares, rate or choice) and
     * for shares: targets (keys of resources or units), rest (the key that gets what is left), start (target =>
     * percent); for a rate: min, max, start; for a choice: options (option key => modifiers), made once for good.
     * @return array<string,array<string,mixed>>
     */
    public function empireSettings(): array;

    /**
     * A setting's value for the empire: the player's, or the default (shares: target => percent, the rest left out;
     * a rate; a choice: the option, or null before it is made).
     */
    public function setting(EmpireState $state, string $key): mixed;

    /**
     * The ruleset's own check on a new value for a setting, after the engine's (shares within 0-100%, a rate within
     * its bounds, a known option): a language error key to refuse it, or null to allow it. ConfigRuleset allows all.
     */
    public function validateSetting(string $key, mixed $value, EmpireState $state): ?string;

    // ---------------------------------------------------------------- hooks the engine calls

    /**
     * The state a new empire starts with. $choices holds what the sign-up form asked for (newEmpireChoices()).
     *
     * @param array<string,string> $choices
     * @throws \InvalidArgumentException when a choice is missing or not allowed
     */
    public function newEmpire(array $choices): EmpireState;

    /** @return array<string,array<array-key,string>> what the sign-up form must ask: choice name => allowed keys (e.g. race), as a list or keyed by name */
    public function newEmpireChoices(): array;

    /**
     * Whether the empire has fallen, asked after every change once its score is worked out: null to go on, or
     * `['state' => 'dead'|'out', 'reason' => key]` to take it out of play. ConfigRuleset reads `defeat.when`; a ruleset
     * class may judge by anything in the state. An action's result, a battle's outcome or an op's outcome may also say
     * `defeat` for a fall the numbers do not show.
     * @return ?array{state:string, reason:string}
     */
    public function defeated(EmpireState $state): ?array;

    /**
     * The state of an empire that starts again after falling (defeat.restart): $old is the state it fell with,
     * $choices the answers to newEmpireChoices() and $restarts how many times it has started again, this one included.
     * ConfigRuleset: newEmpire($choices) plus the share of each resource that `restart.keeps` names.
     * @param array<string,string> $choices
     * @throws \InvalidArgumentException when a choice is missing or not allowed
     */
    public function restartState(EmpireState $old, array $choices, int $restarts): EmpireState;

    /**
     * Whether an empire that has fallen may start again at all, asked once it is out of play and before the
     * `defeat.restart` settings (the allowed switch, the limit and the cooldown) are weighed: $old is the state it fell
     * with. Answer false to close the door on this empire, say because a phase of the game is over; it is then refused
     * with `restart_off`, and neither the empire's page nor the API offers a restart. Answer true to leave the decision
     * to the settings. ConfigRuleset always answers true.
     */
    public function mayRestart(EmpireState $old): bool;

    /**
     * A short note to print beside an empire in its round's final results, such as "Finalist": the lang key of the
     * wording, or null for no note. It is asked for every empire while the final standings are built, when the
     * round ends and before its empires are purged (more than once, so answer from the state alone), with the state the
     * empire ended with. The key is stored with the empire's result (`details.note`), so the past round's page and
     * the Hall of Fame word it in the ruleset's language, and the API carries the key. ConfigRuleset always answers
     * null, so no empire gets a note.
     */
    public function resultNote(EmpireState $s): ?string;

    /**
     * Public fields of a rival's own to add to its row in the target list that the computer players' strategies read (and
     * that the War page and `GET /api/v1/targets` show): extra key => value, each a string, number, bool or null (anything
     * else is dropped). A strategy sees only a rival's ranking columns otherwise, so this is how a ruleset lets it weigh
     * something of its own, such as how many of a rival's cooks a permit covers. $s is the rival's state. Only put in what a
     * person could already see on the public pages (the rankings, the empire's public page, the ruleset's own public
     * sections), never private state, since every player can read these fields. The engine's own keys (`empire_id`, `uid`,
     * `name`, `rank`, `score`, `land`, `protected`, `range`, `friend`, `distance`, `reach`, `war`, `race`, `columns`,
     * `population`, `networth`, `titles`, `title_points`) are never overwritten: an extra field with one of those names is
     * ignored. It is asked for every rival the list shows, so answer from the state alone. ConfigRuleset answers an empty
     * list.
     * @return array<string,string|int|float|bool|null>
     */
    public function targetFields(EmpireState $s): array;

    /**
     * What a new empire starts with when it is founded on day $day of the round (1 on the day the round starts; in-game
     * days with a WorldCalendar), after newEmpire() has built $state: a late joiner may start with less. ConfigRuleset
     * applies `round.join.late`. It runs for every new empire, not for a restart, which starts from restartState().
     */
    public function lateStart(EmpireState $state, int $day): EmpireState;

    /**
     * Asked when `round.end.remaining` or fewer empires are in play, after a fall and in the daily run (more than once
     * while a ruleset goes on): `['winner' => empire id or null, 'reason' => key]` ends the round (the reason is worded in
     * the language file as `reason.<key>`), null goes on, as a ruleset does that plays a final battle and ends the round
     * later from daily(). $live holds the empires in play, oldest first, as daily() sees them. ConfigRuleset ends it with
     * the best score among them as the winner and the reason `remaining`.
     * @param array<int,array{state:EmpireState, score:int, networth:int, name:string}> $live empire id => its state
     * @return ?array{winner:?int, reason:string}
     */
    public function fewRemain(array $live, World $world, Random $random): ?array;

    /** One tick for one empire: income, production, upkeep, food, growth, decay, meters, unrest. */
    public function tick(EmpireState $state, TickContext $context): TickReport;

    /**
     * What one land type makes in one tick, before the production modifiers: $produces is the land type's own
     * `produces` (target => amount per acre). Return it unchanged for ordinary land; a ruleset can make output
     * depend on a meter, the season or the dice ($context->random). The engine multiplies the result by the acres.
     *
     * @param array<string,int|float> $produces
     * @return array<string,int|float>
     */
    public function landOutput(EmpireState $state, string $landType, array $produces, TickContext $context): array;

    /** The empire's score for rankings. */
    public function score(EmpireState $state): int;

    /**
     * The empire's net worth: what everything it owns is worth. Worked out with the score whenever the empire is
     * saved, and ranked like it. 0 for a ruleset that doesn't value holdings; nothing shows it then.
     */
    public function networth(EmpireState $state): int;

    /**
     * The ruleset's own ranking columns for the empire, key => number, saved with it whenever it is saved. The
     * rankings page and the API show them, labelled from the language file as `ranking.<key>`, and can sort by any.
     *
     * @return array<string,int|float>
     */
    public function rankingColumns(EmpireState $state): array;

    /**
     * Once a day for the whole round, seeing every empire: a daily prize, a payout from a round pool, prices that
     * drift. Each item is news for the engine to post (public when it names no empire) and, for an empire, what to
     * change: resources to add (or take, below 0, down to none), meter changes, timed effects, and `change`, a
     * function the engine runs on the empire's state under its lock for anything else.
     *
     * @param array<int,array{state:EmpireState, score:int, networth:int, name:string}> $empires empire id => its state, oldest first
     * An item may also say `end_round` (`['winner' => empire id|null, 'reason' => key]`) to end the round; the run stops
     * there.
     *
     * @return list<array{event:string, empire:?int, params:array<string,int|float|string>, public?:bool, mail?:bool,
     *     resources?:array<string,int>, meters?:array<string,int|float>,
     *     effects?:list<array{modifier:string, value:float, minutes:int}>, change?:callable(EmpireState):EmpireState,
     *     end_round?:array<mixed>}>
     */
    public function daily(World $world, array $empires, Random $random): array;

    /**
     * Offers the ruleset wants to make today (shared feature `offers`), once a UTC day in the offers' own daily run,
     * after the chance of each kind has been rolled: it chooses who gets one and what is in it. Each item names the
     * empire (an id from $empires, which holds the empires in play, oldest first, as daily() gets them), the offer
     * `kind` (a key of the `offers` section), its `params` for the kind's action, and optionally a `price` (resource
     * => amount) and `hours` in place of the kind's. An empire that already has the kind's `max_open` is skipped. Use
     * $random for any dice. The default makes none.
     *
     * @param array<int,array{state:EmpireState, score:int, networth:int, name:string}> $empires empire id => its state
     * @return list<array{empire:int, kind:string, params?:array<string,mixed>, price?:?array<string,int>, hours?:?int}>
     */
    public function offersFor(World $world, array $empires, Random $random): array;

    /**
     * An event of the `events` section that says `hook: true` has struck (shared feature `events`): it returns what the
     * event does, in the shape of daily()'s items (news to post, and for an empire the resources, meters, timed effects
     * and `change` to apply, each empire in its own transaction; an item may end the round). $empires holds only the
     * empires in the event's scope, with the numbers daily() gets; an item for any other empire is left out. The same
     * event, with the same $random, is never asked twice for a round's year. The default returns nothing.
     *
     * @param array<int,array{state:EmpireState, score:int, networth:int, name:string}> $empires empire id => its state
     * @return list<array{event:string, empire:?int, params:array<string,int|float|string>, public?:bool, mail?:bool,
     *     resources?:array<string,int>, meters?:array<string,int|float>,
     *     effects?:list<array{modifier:string, value:float, minutes:int}>, change?:callable(EmpireState):EmpireState,
     *     end_round?:array<mixed>}>
     */
    public function worldEvent(string $key, World $world, array $empires, Random $random): array;

    /**
     * The ruleset's own fields for the admin's player editor (docs/RULESETS.md, "Fields in the admin's player editor"): state
     * the ruleset keeps in its own config section, in the empire's `extra` or in tables of its own, which the editor's
     * standard fields (resources, land, buildings, units, workers, meters, people and tax rate, turns, protection) do not
     * reach. Each field has a `name` (letters, digits and underscores; `cooks[downtown]` makes a nested one), a `label`, a
     * `type` and the current `value` (text). The types: `text` (at most `max_length` characters, 255 by default), `number`
     * (whole) and `decimal`, which may have `min` and `max`, `choice` (`options`: value => label; the value is one of its
     * keys), `checkbox` (an action, done when ticked; `value` is empty) and `note` (a paragraph in `label`, with no value). A
     * field may carry a `group` title (the sub-heading it is shown under; the ruleset's name when it has none) and a `note`
     * with a line of help. Only an administrator or gamemaster sees them. The default has none.
     *
     * This is the one hook with a database: `$context->db` is for a ruleset that keeps state in tables of its own.
     *
     * @return list<array{name:string, label:string, type:string, value:string, min?:string, max?:string, max_length?:int,
     *     options?:array<string,string>, group?:string, note?:string}>
     */
    public function editorFields(EmpireState $state, EditorContext $context): array;

    /**
     * Set one of the fields editorFields() listed, to a value the editor has already checked against the field's type and
     * bounds and found different from the current one (a checkbox: `true`, ticked). Called once for each field that changed,
     * in the form's order, inside one change of the empire (its lock, its score and defeat check and its save), with the
     * editor's transaction open. Return the empire's state with the change made (`$state` itself when the field lives in a
     * table of the ruleset's own, written through `$context->db`). Throw a `GameError` to refuse a value: the whole save is
     * rolled back, the other fields and the admin log included. The default refuses every field (`unknown_field`).
     *
     * @throws GameError
     */
    public function editorSet(string $field, string|int|float|bool $value, EmpireState $state, EditorContext $context): EmpireState;

    /** The hour (0-23, the server's UTC) of the nightly run, or null for none. */
    public function nightlyHour(): ?int;

    /**
     * The nightly run's step for one empire, once a day at nightlyHour() (TickContext::$nightly is true), after its
     * actions queued for the night are resolved: overnight earnings, resets. The events become the report the
     * player sees at the next visit.
     */
    public function nightly(EmpireState $state, TickContext $context): TickReport;

    /**
     * Hall of Fame honours: key => what is measured, one of land, population, military (all military units),
     * resource.<key>, unit.<key> or building.<key>. The empire with the most wins each.
     * @return array<string,string>
     */
    public function honours(): array;

    /**
     * How computer players play this ruleset (docs/RULESETS.md#computer-players), with the defaults filled in: `strategy` (the name of
     * a class in the ruleset's src/ that implements Core\ComputerStrategy, or null for the engine's own), `aggression` (a multiplier
     * on how readily they attack), `tax` (the tax rate they aim for, null for the strategy's own reading of the empire) and `settings`
     * (setting key => what they set it to), `personalities` (personality => its own `aggression` and `priorities`, activity => weight),
     * `build_order` and `unit_order` (keys they favour first), `names` (extra words for made-up account names and for what they
     * found) and `actions` (a hint for an action, focus or the ruleset's own, by key: `weight`, null for none; `target`, null or
     * `rival`, `ally` or `any`, whom an action that needs a target may be played on; and `never`). Empty lists and no strategy for a
     * ruleset that sets nothing.
     * @return array{strategy:?string, aggression:float, tax:?int, settings:array<string,mixed>, personalities:array<string,array{aggression:?float, priorities:array<string,float>}>,
     *     build_order:list<string>, unit_order:list<string>, names:array{players:list<string>, empires:list<string>},
     *     actions:array<string,array{weight:?float, target:?string, never:bool}>}
     */
    public function computer(): array;
}

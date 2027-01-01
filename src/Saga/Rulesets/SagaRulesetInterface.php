<?php

declare(strict_types=1);

namespace RealmForge\Saga\Rulesets;

use RealmForge\Core\Random;
use RealmForge\Saga\CharacterState;
use RealmForge\Saga\Combatant;
use RealmForge\Saga\CombatAction;
use RealmForge\Saga\CombatResult;
use RealmForge\Saga\CombatState;
use RealmForge\Saga\DayContext;
use RealmForge\Saga\DayReport;
use RealmForge\Saga\RoundOutcome;

/**
 * What the Saga engine asks of a ruleset (docs/SAGA_PLAN.md#sagarulesetinterface). A ruleset is mostly data: the sections below
 * are read from its config.php with their defaults filled in, and ConfigSagaRuleset implements all of it. A game with rules of its
 * own extends that class and overrides only the hooks it needs.
 *
 * The hooks are pure calculations on plain values, and they run inside the engine's transaction: they return what should change and
 * never write. This is the contract as phase 1 settled it; phase 2 added `advance()` and `spend()`, and phase 3 (items, shops and
 * combat) added `combatant()`, `regen()`, `flee()`, `reward()` and `duelPrize()`, the `pvp()` section, the `buff` an item may give and the
 * `cost` and `flee` of `combat()`. Later phases may add more as they build the services that call them.
 */
interface SagaRulesetInterface
{
    public function key(): string;

    public function name(): string;

    /** The family this ruleset belongs to: always `saga`. */
    public function family(): string;

    // ------------------------------------------------------------------ data

    /**
     * When a game day begins: `hour` (UTC, 0 to 23), `length_hours` (a divisor of 24, so 6 gives four game days to a real day),
     * `heal_percent` (the share of a character's hit points a new day restores, 0 to 100) and whether the dead come back to life
     * with it (`revive`).
     * @return array{hour:int, length_hours:int, heal_percent:int, revive:bool}
     */
    public function day(): array;

    /**
     * The daily budgets (fights, moves, searches...): how many a character gets each new day (`per_day`), and whether what is left
     * over `carry`s into the next day, up to `max`.
     * @return array<string,array{per_day:int, carry:bool, max:int}>
     */
    public function budgets(): array;

    /** @return array<string,array{min:int, max:int, start:int}> stat key => its range and its starting value */
    public function stats(): array;

    /**
     * How hit points are worked out: `base`, plus `per_level` for each level above the first, plus `per_stat` for each point of a stat.
     * @return array{base:int, per_level:int, per_stat:array<string,int>}
     */
    public function health(): array;

    /**
     * The classes a player may pick when a character begins (may be empty): each with the `stats` it adds at the start and the
     * `budgets` it adds to each day's. Classes are one choice group among several; see choices().
     * @return array<string,array{stats:array<string,int>, budgets:array<string,int>}>
     */
    public function classes(): array;

    /**
     * The other choices made when a character begins, group => option => what it gives, in the same shape as a class: a race, a
     * specialty, a calling, whatever the game calls it (the `origins` section; may be empty).
     * @return array<string,array<string,array{stats:array<string,int>, budgets:array<string,int>}>>
     */
    public function origins(): array;

    /**
     * Every choice group, `class` first when there are classes, then the origins: what newCharacter() needs a choice for.
     * @return array<string,list<string>> group => the option keys it offers
     */
    public function newCharacterChoices(): array;

    /**
     * The levels: `xp` is the experience a character has when it reaches each level, in order (so `xp[0]` is 0 and the top level is
     * the number of entries), and `points` is how many stat points each new level gives to spend.
     * @return array{xp:list<int>, max:int, points:int}
     */
    public function levels(): array;

    /**
     * The kinds of item: the `slot` one is worn or wielded in (null for none), how many of one item a character may hold at most
     * (`stack`, 1 for one of each: a spare is carried or worn, never both unless the stack allows two) and how many items of the kind it
     * may hold in all (`limit`, null for no limit). What is worn counts with what is carried.
     * @return array<string,array{slot:?string, stack:int, limit:?int}>
     */
    public function itemTypes(): array;

    /**
     * The catalogue: each item's `type`, `price`, the lowest `min_level` that may use it, the `bonus` it gives to stats while it is
     * worn, how much it `heal`s when it is used and the `buff` (a key of buffs()) it puts on the one who uses it, or null for none.
     * @return array<string,array{type:string, price:int, min_level:int, bonus:array<string,int>, heal:int, buff:?string}>
     */
    public function items(): array;

    /**
     * The monsters: `level`, `hp`, `stats` (the same keys as a character's; one left out counts as 0), the `xp` and the `gold` range
     * (low, high) a victory gives.
     * @return array<string,array{level:int, hp:int, stats:array<string,int>, xp:int, gold:array{0:int, 1:int}}>
     */
    public function monsters(): array;

    /**
     * The timed effects a fight or an event can put on a character (`buffs` section): how many `rounds` they last (-1 until removed),
     * what they `mods` (multipliers of attack, defense, damage and the enemy's, and `regen`) and whether they last through a new day.
     * A buff's rounds count down in fights, one for each round played, and it is gone at 0 (a buff with -1 lasts until the new day takes it,
     * or for good with `survives_day`). The mods are what a fight's blow and the start of its round read: see attack() and regen().
     * @return array<string,array{rounds:int, mods:array<string,int|float>, survives_day:bool}>
     */
    public function buffs(): array;

    /**
     * The places and what each offers: its `actions` (fight, shop, rest, bank, train, pvp), the places it `links` to, the `monsters` it
     * fights, the items it `sells`, whom it is `for` (`living`, `dead` or `both`), and what a character spends of its budgets (`cost`,
     * budget key => amount) to walk there from a place that links to it.
     * @return array<string,array{actions:list<string>, links:list<string>, monsters:list<string>, sells:list<string>, for:string, cost:array<string,int>}>
     */
    public function places(): array;

    /** The core's `map` section with its defaults filled in (MapSpec::normalize()), or null when the ruleset has none. @return ?array<string,mixed> */
    public function map(): ?array;

    /** Where a new character starts and with what. @return array{place:string, gold:int} */
    public function characters(): array;

    /**
     * The plain fight: `hit` (the `base` chance in percent, moved by `per_point` for each point of `stat` the attacker has over the
     * target, kept between `min` and `max`) and `damage` (the attacker's `stat` scaled by a roll between `low` and `high` percent, less
     * `guard` percent of the target's `guard_stat`, and never under `least`).
     *
     * Around the blow: `cost` is what meeting a monster spends (budget key => amount), and `flee` is the percent chance that running
     * from a fight works (0 when a fight cannot be fled).
     * @return array{hit:array{base:int, stat:?string, per_point:int, min:int, max:int}, damage:array{stat:string, low:int, high:int, guard_stat:?string, guard:int, least:int}, cost:array<string,int>, flee:int}
     */
    public function combat(): array;

    /**
     * Duels against another character's saved stats, or null for a game with none: what one `cost` (budget key => amount), the most
     * levels apart two may be (`level_range`), the lowest level that may fight or be fought (`min_level`), how long after a duel the
     * one who was attacked cannot be attacked again (`protect_seconds`), the rounds after which a duel is called a draw (`max_rounds`),
     * and the share of the loser's gold in hand (`gold_percent`) and of its experience (`xp_percent`) the winner takes.
     * @return ?array{cost:array<string,int>, level_range:int, min_level:int, protect_seconds:int, max_rounds:int, gold_percent:int, xp_percent:int}
     */
    public function pvp(): ?array;

    /**
     * Shops, the bank, loans and the lottery. `shop.sell_percent` is the share of the price a shop pays for an item; `bank`, `loans`
     * and `lottery` are null when the ruleset has none. The bank's interest is rolled each day between `interest_min` and
     * `interest_max` percent, and is not paid when the balance is `cap` or more, nor (when `needs_spent` is set) while more than
     * `needs_spent.left` of its budget is unused; `debt` says whether a negative balance is charged too.
     * @return array{shop:array{sell_percent:int}, bank:?array{interest_min:int, interest_max:int, cap:?int, debt:bool, needs_spent:?array{budget:string, left:int}}, loans:?array{max:int, interest_percent:int}, lottery:?array{ticket:int, prize_percent:int}}
     */
    public function economy(): array;

    /** What dying costs, in percent of the gold in hand and of the experience. @return array{gold_lost_percent:int, xp_lost_percent:int} */
    public function death(): array;

    /**
     * The cycle a character may finish and begin again (`cycle` section), or null for a game with none: the `points` a finished cycle
     * adds to the character's legacy.
     * @return ?array{points:int}
     */
    public function cycle(): ?array;

    /** Team, gang or clan rules, or null for a game with none. @return ?array{kind:string, max_size:int} */
    public function groups(): ?array;

    /** How a character scores: points for each `level`, and one point for each `gold_per_point` of gold and bank (null: gold does not count). @return array{level:int, gold_per_point:?int} */
    public function scoring(): array;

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
     * A character as it begins. $choices holds one option for each group newCharacterChoices() offers.
     * @param array<string,string> $choices
     * @throws \InvalidArgumentException when a choice is missing or is not one of the group's options
     */
    public function newCharacter(array $choices): CharacterState;

    /** The most hit points the character may have now. */
    public function maxHp(CharacterState $s): int;

    /**
     * The character after it has gained experience: the experience added, each level the table now says it has reached (never past the
     * top one) with the stat points that level gives to spend, and the hit points the higher maximum adds when it is alive.
     * @throws \InvalidArgumentException for experience below 0
     */
    public function advance(CharacterState $s, int $xp): CharacterState;

    /**
     * The character after it has spent stat points: each stat raised by the amount given, the points taken from what it has to spend, and
     * the hit points the higher maximum adds when it is alive. The service has checked that the stats exist, that the amounts are
     * whole and above 0, that they add up to no more than the character has and that no stat goes over its largest value.
     * @param array<string,int> $points stat key => points to put into it
     */
    public function spend(CharacterState $s, array $points): CharacterState;

    /**
     * A character as a fighter: its stats with what its gear adds, its hit points as they are now and its buffs. A monster needs no such
     * hook, since a monster's stats are what the config says; another player's saved character fights as this answers for it.
     */
    public function combatant(CharacterState $s): Combatant;

    /**
     * One blow of a fight: the actor named in $a strikes the target named in $a. The rolls are made through $random, so a test that
     * fixes it fixes the fight. The buffs of the two fighters count: the attacker's `attack` multiplies the blow it starts from and the
     * target's `defense` its guard, `damage` multiplies what is dealt, and what each says of the enemy (`enemy_attack`, `enemy_defense`,
     * `enemy_damage`) is the same multiplier on the other side. A ruleset class overrides this for kinds of action of its own.
     * @throws \InvalidArgumentException for an action the ruleset does not know, or an actor or target that is not in the fight
     */
    public function attack(CombatState $c, CombatAction $a, Random $random): CombatResult;

    /** The hit points a fighter's buffs give it (or take, when negative) at the start of a round. */
    public function regen(Combatant $c): int;

    /** Whether running from this fight works, rolled through $random. The engine has checked that the ruleset lets a fight be fled. */
    public function flee(CombatState $c, Random $random): bool;

    /**
     * What a victory over a monster pays the character: the experience, and the gold, which is rolled through $random between the
     * monster's low and high.
     * @return array{xp:int, gold:int}
     */
    public function reward(CharacterState $s, string $monster, Random $random): array;

    /**
     * What the winner of a duel takes, given both characters as they were before it: the gold it takes from the loser's hand and the
     * experience it gains. The engine never takes more gold than the loser has in hand. The loser's own cost is defeat()'s.
     * @return array{gold:int, xp:int}
     */
    public function duelPrize(CharacterState $winner, CharacterState $loser): array;

    /**
     * What a new day does to a character: budgets, hit points, the dead rising (and going back to where a new character starts when they
     * stood in a place for the dead only), buffs ending, the bank's interest.
     */
    public function daily(CharacterState $s, DayContext $ctx): DayReport;

    /**
     * The character after it has died: its gold and experience cut as `death()` says, its hit points gone, and, when the place it stands in
     * does not admit the dead, in the first place that is for the dead (or else for both).
     */
    public function defeat(CharacterState $s): CharacterState;

    /**
     * The character begun again after a finished cycle: the same choices, a fresh start, and a legacy that has grown by one cycle and
     * by the cycle's points.
     * @throws \LogicException when the ruleset has no cycle
     */
    public function restart(CharacterState $s): CharacterState;

    /** A character's score. */
    public function score(CharacterState $s): int;

    /**
     * Whether the round ends now: a winner or a reason, or null to go on.
     * @param array<int,CharacterState> $characters every character of the round, by character id
     */
    public function roundEnd(array $characters): ?RoundOutcome;
}

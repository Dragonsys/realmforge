<?php

declare(strict_types=1);

/**
 * Ruleset "sagatest": a made-up Saga game for the engine's tests, with numbers that mean nothing. Like `test` and `orderstest` it lives
 * under tests/, is never listed and is never offered by the installer; a test server may run it with game.ruleset set to "sagatest"
 * (Rulesets::load() reads this file for that key and for no other).
 *
 * A character is a fighter or a scout, and comes from the hills or the marshes. It has three stats, spends ten fights and twenty
 * moves a day (moves it does not spend carry over, up to forty), and rests at a camp that has a shop and a bank. The camp leads to a
 * thicket with two kinds of monsters in it, and from there to a barrow where the dead may wander; a shrine beside the camp is for the
 * dead alone. The thicket costs a move to walk to and the barrow two. Six levels, four items (a potion that heals and one that leaves a
 * buff), two buffs (one that outlasts the night), a share of gold and experience lost in a defeat, and a finished cycle that gives one
 * point to spend. Meeting a monster costs a fight, a character gets away half the time, and characters in the thicket may duel
 * for a fight each. A point of gold in thirty counts for the score.
 */
return [
    'key' => 'sagatest',
    'family' => 'saga',
    'name' => 'Saga Test',
    'tagline' => 'A small made-up game of characters and daily fights, for the engine tests.',

    'day' => ['hour' => 4, 'length_hours' => 24, 'heal_percent' => 50, 'revive' => true],

    'budgets' => [
        'fights' => ['per_day' => 10],
        'moves' => ['per_day' => 20, 'carry' => true, 'max' => 40],
    ],

    'stats' => [
        'strength' => ['min' => 1, 'max' => 50, 'start' => 5],
        'agility' => ['min' => 1, 'max' => 50, 'start' => 4],
        'vitality' => ['min' => 1, 'max' => 50, 'start' => 3],
    ],

    // 20 hit points, 6 more for each level after the first, and 3 for each point of vitality
    'health' => ['base' => 20, 'per_level' => 6, 'per_stat' => ['vitality' => 3]],

    'classes' => [
        'fighter' => ['stats' => ['strength' => 2, 'vitality' => 1]],
        'scout' => ['stats' => ['agility' => 3], 'budgets' => ['moves' => 5]],
    ],

    'origins' => [
        'folk' => [
            'hills' => ['stats' => ['vitality' => 1], 'budgets' => ['fights' => 1]],
            'marsh' => ['stats' => ['agility' => 1]],
        ],
    ],

    'levels' => ['xp' => [0, 100, 250, 450, 700, 1000], 'points' => 2],

    'item_types' => [
        'weapon' => ['slot' => 'hand'],
        'armor' => ['slot' => 'body'],
        'potion' => ['stack' => 20, 'limit' => 40],
    ],

    'items' => [
        'club' => ['type' => 'weapon', 'price' => 30, 'bonus' => ['strength' => 2]],
        'jerkin' => ['type' => 'armor', 'price' => 40, 'min_level' => 2, 'bonus' => ['vitality' => 1]],
        'tonic' => ['type' => 'potion', 'price' => 10, 'heal' => 15],
        'elixir' => ['type' => 'potion', 'price' => 25, 'min_level' => 2, 'buff' => 'ward'],
    ],

    'monsters' => [
        'rat' => ['level' => 1, 'hp' => 8, 'stats' => ['strength' => 3, 'agility' => 2, 'vitality' => 1], 'xp' => 10, 'gold' => [1, 4]],
        'wolf' => ['level' => 2, 'hp' => 18, 'stats' => ['strength' => 6, 'agility' => 5, 'vitality' => 3], 'xp' => 30, 'gold' => [5, 12]],
    ],

    'buffs' => [
        'ward' => ['rounds' => 5, 'mods' => ['defense' => 1.5, 'enemy_damage' => 0.8]],
        'vigil' => ['rounds' => -1, 'mods' => ['regen' => 2], 'survives_day' => true],
    ],

    'places' => [
        'camp' => ['actions' => ['shop', 'rest', 'bank'], 'links' => ['thicket', 'shrine'], 'sells' => ['club', 'jerkin', 'tonic', 'elixir']],
        'thicket' => ['actions' => ['fight', 'pvp'], 'links' => ['camp', 'barrow'], 'monsters' => ['rat', 'wolf'], 'cost' => ['moves' => 1]],
        'barrow' => ['actions' => ['rest'], 'links' => ['thicket'], 'for' => 'both', 'cost' => ['moves' => 2]],
        'shrine' => ['actions' => ['rest'], 'links' => ['camp'], 'for' => 'dead'],
    ],

    'characters' => ['place' => 'camp', 'gold' => 50],

    // a blow hits 75% of the time, 2 points more for each point of agility over the target's (never under 10 or over 95); it does 80 to
    // 120 percent of the attacker's strength, less 40 percent of the target's vitality, and never under 1
    'combat' => [
        'cost' => ['fights' => 1],
        'flee' => 50,
        'hit' => ['base' => 75, 'stat' => 'agility', 'per_point' => 2, 'min' => 10, 'max' => 95],
        'damage' => ['stat' => 'strength', 'low' => 80, 'high' => 120, 'guard_stat' => 'vitality', 'guard' => 40, 'least' => 1],
    ],

    // a duel costs a fight and is open to characters within two levels of each other, whatever their level; a character that was
    // challenged is left alone for a minute. It ends in a draw after 20 rounds, and the winner takes a tenth of the loser's gold in hand and of their experience
    'pvp' => ['cost' => ['fights' => 1], 'level_range' => 2, 'min_level' => 1, 'protect_seconds' => 60, 'max_rounds' => 20,
        'gold_percent' => 10, 'xp_percent' => 10],

    // the bank pays 1 to 3 percent a day, but not on 5,000 or more, and not to a character that left more than six fights unspent
    'economy' => [
        'shop' => ['sell_percent' => 40],
        'bank' => ['interest_min' => 1, 'interest_max' => 3, 'cap' => 5000, 'needs_spent' => ['budget' => 'fights', 'left' => 6]],
        'loans' => ['max' => 100, 'interest_percent' => 5],
        'lottery' => ['ticket' => 5, 'prize_percent' => 80],
    ],

    'death' => ['gold_lost_percent' => 100, 'xp_lost_percent' => 10],
    'cycle' => ['points' => 1],
    'groups' => ['kind' => 'team', 'max_size' => 4],
    'score' => ['level' => 100, 'gold_per_point' => 30],
];

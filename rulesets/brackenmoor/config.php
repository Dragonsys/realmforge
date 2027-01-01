<?php

declare(strict_types=1);

/**
 * Brackenmoor, the Saga family's demo (docs/SAGA_PLAN.md, docs/RULESETS.md). A character lives on a stretch of wet heath
 * around a hamlet: it spends a day's fights and journeys on the tracks and the high ground, sells what it finds, banks its
 * gold and challenges other characters on the tracks. Everything in this file is data: the family turns it into a game, and the
 * wording of every class, item, monster and place is in lang/en.php.
 *
 * It is small on purpose, and it grows with the family. This is what phases 1 to 3 can use (the contract, characters, places, the
 * new day, gear, the shop and the bank, fights against monsters and duels); each later phase adds the sections that phase builds, so
 * the demo keeps using every feature the family has.
 *
 * A character is a moorguard or a trapper, and comes from the fens, the uplands or the hamlet itself. It has three stats, spends
 * ten fights, two duels and twenty journeys a day (journeys it does not spend carry over, up to forty), and Kettlewick has
 * a shop and a bank. Kettlewick leads to the reed track and the old causeway; the track climbs to Heathrise, which leads on to
 * the cairns, and the causeway is a dead end. Walking out costs journeys (one for the track and the causeway, two for the high
 * ground), and walking home is free. The dead wait at the wake stone until the next day.
 */
return [
    // a game day begins at 04:00 UTC and lasts 24 hours; a new day restores 60% of a character's hit points and raises the dead
    'day' => ['hour' => 4, 'length_hours' => 24, 'heal_percent' => 60, 'revive' => true],

    'budgets' => [
        'fights' => ['per_day' => 10],
        'duels' => ['per_day' => 2],
        'moves' => ['per_day' => 20, 'carry' => true, 'max' => 40],
    ],

    'stats' => [
        'might' => ['min' => 1, 'max' => 60, 'start' => 5],
        'cunning' => ['min' => 1, 'max' => 60, 'start' => 4],
        'grit' => ['min' => 1, 'max' => 60, 'start' => 3],
    ],

    // 22 hit points, 7 more for each level after the first, and 3 for each point of grit
    'health' => ['base' => 22, 'per_level' => 7, 'per_stat' => ['grit' => 3]],

    'classes' => [
        'moorguard' => ['stats' => ['might' => 2, 'grit' => 1]],
        'trapper' => ['stats' => ['cunning' => 3], 'budgets' => ['moves' => 5]],
    ],

    'origins' => [
        'kin' => [
            'fenfolk' => ['stats' => ['grit' => 1], 'budgets' => ['moves' => 2]],
            'uplander' => ['stats' => ['might' => 1, 'cunning' => 1]],
            'townborn' => ['budgets' => ['fights' => 1]],
        ],
    ],

    // eight levels, and two stat points to spend on each new one
    'levels' => ['xp' => [0, 90, 220, 420, 700, 1060, 1500, 2050], 'points' => 2],

    'item_types' => [
        'weapon' => ['slot' => 'hand'],
        'armor' => ['slot' => 'body'],
        'charm' => ['slot' => 'neck'],
        'remedy' => ['stack' => 10, 'limit' => 30],
    ],

    'items' => [
        'ash_cudgel' => ['type' => 'weapon', 'price' => 25, 'bonus' => ['might' => 1]],
        'hand_axe' => ['type' => 'weapon', 'price' => 90, 'min_level' => 2, 'bonus' => ['might' => 3]],
        'bone_spear' => ['type' => 'weapon', 'price' => 260, 'min_level' => 4, 'bonus' => ['might' => 5, 'cunning' => 1]],
        'padded_coat' => ['type' => 'armor', 'price' => 30, 'bonus' => ['grit' => 1]],
        'hide_jerkin' => ['type' => 'armor', 'price' => 120, 'min_level' => 3, 'bonus' => ['grit' => 3]],
        'peat_charm' => ['type' => 'charm', 'price' => 60, 'min_level' => 2, 'bonus' => ['cunning' => 2]],
        'moss_poultice' => ['type' => 'remedy', 'price' => 8, 'heal' => 15, 'buff' => 'mended'],
        'bitterroot_draught' => ['type' => 'remedy', 'price' => 22, 'min_level' => 3, 'heal' => 40, 'buff' => 'bitter_strength'],
    ],

    // a poultice keeps knitting you together for six rounds, and a draught adds two fifths to the force of your blows for five
    'buffs' => [
        'mended' => ['rounds' => 6, 'mods' => ['regen' => 3]],
        'bitter_strength' => ['rounds' => 5, 'mods' => ['damage' => 1.4]],
    ],

    'monsters' => [
        'bog_rat' => ['level' => 1, 'hp' => 10, 'stats' => ['might' => 3, 'cunning' => 2, 'grit' => 1], 'xp' => 12, 'gold' => [1, 5]],
        'gaunt_hound' => ['level' => 2, 'hp' => 22, 'stats' => ['might' => 6, 'cunning' => 5, 'grit' => 3], 'xp' => 32, 'gold' => [5, 14]],
        'mire_wisp' => ['level' => 3, 'hp' => 34, 'stats' => ['might' => 8, 'cunning' => 9, 'grit' => 4], 'xp' => 60, 'gold' => [10, 26]],
        'cairn_stalker' => ['level' => 4, 'hp' => 52, 'stats' => ['might' => 12, 'cunning' => 8, 'grit' => 8], 'xp' => 105, 'gold' => [20, 48]],
    ],

    'places' => [
        'kettlewick' => ['actions' => ['shop', 'rest', 'bank'], 'links' => ['reed_track', 'old_causeway', 'wake_stone'],
            'sells' => ['ash_cudgel', 'hand_axe', 'padded_coat', 'peat_charm', 'moss_poultice', 'bitterroot_draught']],
        'reed_track' => ['actions' => ['fight', 'pvp'], 'links' => ['kettlewick', 'heathrise'], 'monsters' => ['bog_rat', 'gaunt_hound'],
            'cost' => ['moves' => 1]],
        'old_causeway' => ['actions' => ['fight'], 'links' => ['kettlewick'], 'monsters' => ['bog_rat', 'mire_wisp'], 'cost' => ['moves' => 1]],
        'heathrise' => ['actions' => ['fight', 'pvp'], 'links' => ['reed_track', 'cairns'], 'monsters' => ['gaunt_hound', 'mire_wisp'],
            'cost' => ['moves' => 2]],
        'cairns' => ['actions' => ['fight', 'shop'], 'links' => ['heathrise'], 'monsters' => ['mire_wisp', 'cairn_stalker'],
            'sells' => ['hide_jerkin', 'bone_spear'], 'cost' => ['moves' => 2]],
        'wake_stone' => ['actions' => ['rest'], 'links' => ['kettlewick'], 'for' => 'dead'],
    ],

    // a new character starts at Kettlewick with 40 gold
    'characters' => ['place' => 'kettlewick', 'gold' => 40],

    // a blow hits 70% of the time, 2 points more for each point of cunning over the target's (never under 10 or over 95); it does 80
    // to 120 percent of the attacker's might, less 35 percent of the target's grit, and never under 1. Meeting a monster costs a
    // fight, and a character gets away from one a little more often than not
    'combat' => [
        'cost' => ['fights' => 1],
        'flee' => 55,
        'hit' => ['base' => 70, 'stat' => 'cunning', 'per_point' => 2, 'min' => 10, 'max' => 95],
        'damage' => ['stat' => 'might', 'low' => 80, 'high' => 120, 'guard_stat' => 'grit', 'guard' => 35, 'least' => 1],
    ],

    // a duel costs one of the day's two and is open to characters from level 2 who stand within two levels of each other. A character
    // that was challenged is left alone for half an hour. Rounds are capped at 30, and the winner takes a tenth of the loser's gold in
    // hand and a twentieth of the experience
    'pvp' => ['cost' => ['duels' => 1], 'level_range' => 2, 'min_level' => 2, 'protect_seconds' => 1800, 'max_rounds' => 30,
        'gold_percent' => 10, 'xp_percent' => 5],

    // the shop buys at 45% of the price; the bank pays 1 to 2 percent a day, but not on 4,000 or more, and not to a character
    // that left more than five fights unspent
    'economy' => [
        'shop' => ['sell_percent' => 45],
        'bank' => ['interest_min' => 1, 'interest_max' => 2, 'cap' => 4000, 'needs_spent' => ['budget' => 'fights', 'left' => 5]],
    ],

    // a defeat costs half the gold carried and a twelfth of the experience, but never a level
    'death' => ['gold_lost_percent' => 50, 'xp_lost_percent' => 8],

    // a hundred points for each level, and one for every 25 gold held or banked
    'score' => ['level' => 100, 'gold_per_point' => 25],

    // heather and peat: a dim, cool look for the moor at dusk
    'theme' => [
        'font' => 'humanist',
        'colors' => ['bg' => '#18161a', 'panel' => '#242026', 'line' => '#443c48', 'text' => '#ebe5ec', 'muted' => '#a89dab',
            'accent' => '#b793c7', 'ok' => '#86c38c', 'bad' => '#e0817a', 'warn' => '#dfb45c'],
    ],
];

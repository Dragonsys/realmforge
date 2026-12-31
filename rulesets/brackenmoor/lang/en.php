<?php

declare(strict_types=1);

/**
 * Brackenmoor's wording. It names what config.php holds by key: the stats ('stat.<key>'), the budgets ('budget.<key>'), the classes
 * ('class.<key>'), the choices a character makes at the start ('origin.<group>' for the question and 'origin.<group>.<key>' for each
 * answer), the item types ('itemtype.<key>') and their slots ('slot.<slot>'), the items ('item.<key>'), the effects they leave ('buff.<key>'),
 * the monsters ('monster.<key>') and the places ('place.<key>', with a line about each in 'place.<key>.about'). Anything without a name here is shown as its key, capitalised.
 */
return [
    // the three things a character is made of
    'stat.might' => 'Might',
    'stat.cunning' => 'Cunning',
    'stat.grit' => 'Grit',

    // what a day gives
    'budget.fights' => 'Fights',
    'budget.duels' => 'Duels',
    'budget.moves' => 'Journeys',

    // the calling a character takes up
    'class.moorguard' => 'Moorguard',
    'class.moorguard.about' => 'A hired hand of the hamlet who keeps the tracks clear. Hits hard and takes a beating.',
    'class.trapper' => 'Trapper',
    'class.trapper.about' => 'Lives off snares and sharp eyes. Hits where it counts, and walks further each day than most.',

    // where a character comes from
    'origin.kin' => 'Where are you from?',
    'origin.kin.fenfolk' => 'The fens',
    'origin.kin.fenfolk.about' => 'Raised on stilts and wet boots: tougher than you look, and never lost in the reeds.',
    'origin.kin.uplander' => 'The uplands',
    'origin.kin.uplander.about' => 'Sheep country. Strong legs, a quick eye and a long memory for a path.',
    'origin.kin.townborn' => 'Kettlewick',
    'origin.kin.townborn.about' => 'Born in the hamlet, and glad of any excuse to be out of it. Always one more fight in you.',

    // what can be carried
    'slot.hand' => 'In hand',
    'slot.body' => 'On the body',
    'slot.neck' => 'Round the neck',
    'itemtype.weapon' => 'Weapon',
    'itemtype.armor' => 'Armour',
    'itemtype.charm' => 'Charm',
    'itemtype.remedy' => 'Remedy',

    'item.ash_cudgel' => 'Ash cudgel',
    'item.hand_axe' => 'Hand axe',
    'item.bone_spear' => 'Bone spear',
    'item.padded_coat' => 'Padded coat',
    'item.hide_jerkin' => 'Hide jerkin',
    'item.peat_charm' => 'Peat charm',
    'item.moss_poultice' => 'Moss poultice',
    'item.bitterroot_draught' => 'Bitterroot draught',

    // what a remedy leaves behind for a few rounds
    'buff.mended' => 'Mended',
    'buff.bitter_strength' => 'Bitter strength',

    // what lives out there
    'monster.bog_rat' => 'Bog rat',
    'monster.gaunt_hound' => 'Gaunt hound',
    'monster.mire_wisp' => 'Mire wisp',
    'monster.cairn_stalker' => 'Cairn stalker',

    // the places, from the hamlet outwards
    'place.kettlewick' => 'Kettlewick',
    'place.kettlewick.about' => 'A huddle of turf-roofed houses where the road gives up. There is a stall for gear and remedies, a bed to sleep in and a strongbox kept for the whole hamlet.',
    'place.reed_track' => 'The reed track',
    'place.reed_track.about' => 'A boardwalk through the rushes, rotten in places. Things move in the reeds on either side.',
    'place.old_causeway' => 'The old causeway',
    'place.old_causeway.about' => 'A line of flat stones across the bog, left by people nobody remembers. Pale lights drift over the water at dusk.',
    'place.heathrise' => 'Heathrise',
    'place.heathrise.about' => 'Open heather on the high ground, with a long view and nowhere to hide.',
    'place.cairns' => 'The cairns',
    'place.cairns.about' => 'Heaps of grey stones along the ridge. A hermit trades here, and nothing else stays for long.',
    'place.wake_stone' => 'The wake stone',
    'place.wake_stone.about' => 'A flat rock at the edge of the hamlet where the fallen are laid out. It is quiet, and the morning comes to everyone.',
];

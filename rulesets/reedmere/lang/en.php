<?php

declare(strict_types=1);

/**
 * Reedmere's wording. It overrides any line of the engine's lang/engine/en.php and names the ruleset's items: the houses
 * ('seat.<key>'), the unit types ('unit.<key>'), the terrain ('terrain.<key>') and every place of the map ('place.<column>_<row>').
 */
return [
    // names for things and pages: a game of rival houses
    'term.side' => 'house',
    'term.sides' => 'houses',
    'page.orders' => 'Orders',
    'page.reports' => 'Dispatches',

    // the houses that take a seat (a player may still name their house as they like)
    'seat.alder' => 'House Alderwick',
    'seat.heron' => 'House Heronsholm',
    'seat.otter' => 'House Otterbeck',
    'seat.sedge' => 'House Sedgewater',

    // what each house fields
    'unit.warband' => 'Warband',
    'unit.barge' => 'Reed barge',
    'unit.tower' => 'Watchtower',

    // the ground (the colours are in config.php)
    'terrain.reeds' => 'Reed bed',
    'terrain.fen' => 'Fen',
    'terrain.hills' => 'Low hills',
    'terrain.staithe' => 'Staithe',
    'terrain.channel' => 'Channel',

    // the places, row by row from the top left (column_row)
    'place.0_0' => 'Dunlin Point',
    'place.1_0' => 'Teal Run',
    'place.2_0' => 'Rushlight Bank',
    'place.3_0' => 'Upper Springs',
    'place.4_0' => 'Wellhead',
    'place.5_0' => 'Cress Bank',
    'place.6_0' => 'Marten Run',
    'place.7_0' => 'Wren Point',

    'place.0_1' => 'Lapwing Flat',
    'place.1_1' => 'Alder Knoll',
    'place.2_1' => 'Alder Staithe',
    'place.3_1' => 'Alder Water',
    'place.4_1' => 'Heron Water',
    'place.5_1' => 'Heron Staithe',
    'place.6_1' => 'Heron Knoll',
    'place.7_1' => 'Snipe Flat',

    'place.0_2' => 'Gorse Hill',
    'place.1_2' => 'Black Sallow',
    'place.2_2' => 'Mire Edge',
    'place.3_2' => 'Northwest Ford',
    'place.4_2' => 'Northeast Ford',
    'place.5_2' => 'Peat Slough',
    'place.6_2' => 'Bog Cotton',
    'place.7_2' => 'Bracken Hill',

    'place.0_3' => 'Hawthorn Hill',
    'place.1_3' => 'Cold Slough',
    'place.2_3' => 'Eel Mire',
    'place.3_3' => 'Southwest Ford',
    'place.4_3' => 'Southeast Ford',
    'place.5_3' => 'Lamprey Mire',
    'place.6_3' => 'Sallow Carr',
    'place.7_3' => 'Windle Hill',

    'place.0_4' => 'Curlew Flat',
    'place.1_4' => 'Otter Knoll',
    'place.2_4' => 'Otter Staithe',
    'place.3_4' => 'Otter Water',
    'place.4_4' => 'Sedge Water',
    'place.5_4' => 'Sedge Staithe',
    'place.6_4' => 'Sedge Knoll',
    'place.7_4' => 'Plover Flat',

    'place.0_5' => 'Sandpiper Point',
    'place.1_5' => 'Willow Run',
    'place.2_5' => 'Rushmat Bank',
    'place.3_5' => 'Lower Reach',
    'place.4_5' => 'Fenmouth',
    'place.5_5' => 'Osier Bank',
    'place.6_5' => 'Pike Run',
    'place.7_5' => 'Redshank Point',

    // the Orders page and the reports, in the delta's voice
    'orders.none' => 'The delta lies quiet. No round is running right now, so check back soon.',
    'orders.over' => 'The round is over and the reeds have gone still.',
    'orders.hint' => 'Your orders stay private until the turn is settled, and you may change them as often as you like before then. Only your own are shown here.',
    'orders.choose_seat' => 'Choose your house',
    'reports.intro' => 'Each dispatch tells what your units did when a turn was settled, and what you could see of the rest of the delta. Only your own house\'s dispatches are shown here.',
    'report.title' => 'Dispatch of turn {turn}',
    'report.seen_none' => 'Nothing else stirred within your sight.',
    'report.event.standoff' => 'Nobody got into {first}: {who} pushed in with equal strength, so the place stayed empty.',

    // how a round ended, as the line on its Hall of Fame: the engine's lines cover any other ending
    'hall.ended.time.first' => 'The floodwater fell on {round}, and {winner} came through with the most units still standing, on a score of {score}.',
    'hall.ended.time.shared' => 'The floodwater fell on {round} with {winner} level at the top, each on a score of {score}.',
    'hall.ended.time.none' => 'The floodwater fell on {round}, and no house was left among the reeds to be counted.',
    'hall.ended.admin.first' => 'The reeve called {round} off before the water had run its course, with {winner} ahead on a score of {score}.',
    'hall.ended.admin.shared' => 'The reeve called {round} off before the water had run its course, with {winner} level at the top, each on a score of {score}.',
    'hall.ended.admin.none' => 'The reeve called {round} off before the water had run its course, with no house left to count.',
];

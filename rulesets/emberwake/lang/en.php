<?php

declare(strict_types=1);

/**
 * Emberwake's wording. It names what config.php holds by key: the four zones of space ('terrain.<zone>', since a zone is a terrain of the
 * galaxy map). It also gives the game a voice of its own by setting some of the engine's keys again (the page names, the words of a ship
 * signing up and flying); anything not set here reads as the engine words it. The sectors' own names come from the `name` setting of the
 * universe section in config.php, where {n} is the sector's number.
 */
return [
    // the four kinds of space, as the galaxy map, the galaxy page and the Round page call them
    'terrain.open' => 'Open space',
    'terrain.concord' => 'Concord Space',
    'terrain.free_port' => 'Free-port zone',
    'terrain.conflict' => 'Conflict zone',

    // Emberwake's own voice for what a captain does and is told
    'page.galaxy' => 'Cluster',
    'page.ship' => 'Your ship',
    'page.navigate' => 'Lanes',
    'traders.sign_up' => 'Light a ship',
    'traders.no_ship' => 'You have no ship in this round yet. Give her a name and she will be waiting in sector 1, at the heart of the cluster, with a full tank of turns.',
    'traders.launch' => 'Cast off',
    'traders.ways_out' => 'Lanes out of here',
    'traders.jump' => 'Ride',
    'traders.plotter' => 'Lane plotter',
    'traders.autopilot' => 'Let the autopilot ride it',
    'traders.local_scan' => 'Read the local sky',
    'news.traders_joined' => 'The {name} has lit her drive and left the heart of the cluster.',
    'traders.done.create_ship' => 'The {name} is lit and waiting in sector 1. Mind the conflict zone.',
    'traders.done.move' => 'You ride the lane to {sector}.',
    'traders.done.free_flight' => 'You burn straight across to {sector}, {turns} turns of fuel and patience.',
    'traders.done.autopilot' => 'The autopilot rides the lanes and settles you in {sector} after {moved} jumps.',
    'traders.stop.turns' => 'Your turns are spent.',
];

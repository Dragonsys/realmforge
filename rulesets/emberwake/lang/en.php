<?php

declare(strict_types=1);

/**
 * Emberwake's wording. It names what config.php holds by key: the four zones of space ('terrain.<zone>', since a zone is a terrain of the
 * galaxy map). Anything without a name here is shown as its key, capitalised. The sectors' own names come from the `name` setting of the
 * universe section in config.php, where {n} is the sector's number.
 */
return [
    // the four kinds of space, as the galaxy map, the galaxy page and the Round page call them
    'terrain.open' => 'Open space',
    'terrain.concord' => 'Concord Space',
    'terrain.free_port' => 'Free-port zone',
    'terrain.conflict' => 'Conflict zone',
];

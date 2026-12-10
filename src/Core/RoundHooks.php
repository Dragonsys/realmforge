<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What a game family does at the fixed points of a round's life. Phase 8 adds the round end and the Hall of Fame. */
interface RoundHooks
{
    /** Set up a new round's own tables; runs inside the transaction that creates the round. */
    public function roundStarted(Database $db, int $roundId, int $now): void;
}

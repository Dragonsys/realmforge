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

    public function rounds(): RoundService;

    public function news(): NewsService;

    /**
     * The round's leaders, best first.
     * @return list<array<string,mixed>> rows with at least rank, name and score
     */
    public function rankings(int $roundId, int $limit): array;

    /** The page a signed-in player starts from, for example /empire. */
    public function homePath(): string;

    /** Register the family's timed tasks. */
    public function schedule(Scheduler $scheduler): void;

    /** Register the family's own pages. */
    public function routes(Router $router, Web $web): void;
}

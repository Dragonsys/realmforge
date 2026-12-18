<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * How the game sends its one small request to the game list (GameListRegistrar). An implementation posts $body to $url
 * with $headers, follows no redirect, gives up after $timeout seconds and reads at most a few KB of the answer. It never
 * throws: a failure comes back as a ListReply with an error. Tests use a fake.
 */
interface ListTransport
{
    public const MAX_BODY = 16384;

    /** @param list<string> $headers each as `Name: value` */
    public function post(string $url, string $body, array $headers, int $timeout): ListReply;
}

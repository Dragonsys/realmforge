<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What the game list answered to a request (ListTransport): the HTTP status and body, or why there was no answer. */
final class ListReply
{
    /** @param int $status the HTTP status, 0 when there was no answer; @param ?string $error why there was no answer */
    public function __construct(public readonly int $status, public readonly string $body, public readonly ?string $error = null) {}
}

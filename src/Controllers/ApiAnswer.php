<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

/** An API answer with its own status, such as one sent again for a repeated Idempotency-Key. */
final class ApiAnswer
{
    /** @param array<string,mixed> $data */
    public function __construct(public readonly int $status, public readonly array $data, public readonly bool $replayed = false) {}
}

<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

/**
 * Who holds something in a shared feature: an empire, a character, a ship. $kind is the family's word for it and
 * $id its id there; key() ("empire:12") is what shared tables store.
 */
final readonly class Owner
{
    public function __construct(
        public string $kind,
        public int $id,
        public int $roundId,
        public string $name = '',
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $kind) !== 1) {
            throw new \InvalidArgumentException("Bad owner kind: $kind");
        }
    }

    public function key(): string
    {
        return $this->kind . ':' . $this->id;
    }
}

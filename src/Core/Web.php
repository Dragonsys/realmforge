<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What a family's pages need from the request: built by App and handed to FamilyGame::routes(). */
final class Web
{
    /** @param array<string,mixed> $config the server settings */
    public function __construct(
        public readonly View $view,
        public readonly Csrf $csrf,
        public readonly Session $session,
        public readonly Lang $lang,
        public readonly PlayerAuth $players,
        public readonly array $config,
    ) {}
}

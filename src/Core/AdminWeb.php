<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What a family's own admin pages need from the request: built by App and handed to FamilyAdminPages::adminRoutes(). */
final class AdminWeb
{
    /** @param array<string,mixed> $config the server settings */
    public function __construct(
        public readonly View $view,
        public readonly AdminAuth $auth,
        public readonly Csrf $csrf,
        public readonly Session $session,
        public readonly Lang $lang,
        public readonly AdminLog $log,
        public readonly array $config,
    ) {}
}

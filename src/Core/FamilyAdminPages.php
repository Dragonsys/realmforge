<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Admin pages a family adds to the panel for its own kind of game (the Orders family's Turn page): the core's FamilyGame stays the
 * same for every family, and a game that also implements this interface gets its pages registered beside the core's own. A page
 * extends Controllers\AdminPage, so the sign-in, role and form-token checks are the panel's, and each path needs a role in
 * AdminRoles::PAGES (a path not listed there needs the admin role).
 */
interface FamilyAdminPages
{
    /** @return list<array{0:string,1:string}> the menu entries of the pages, each a local path and its label */
    public function adminLinks(): array;

    /** Register the pages' routes. */
    public function adminRoutes(Router $router, AdminWeb $web): void;
}

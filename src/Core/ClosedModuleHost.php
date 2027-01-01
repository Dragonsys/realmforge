<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The module host of a family whose games a module cannot play a move in yet (API 2's `host()`): both entries refuse with `module_off`,
 * which is also what a ruleset with no entry for the module gets. A family opens it up by writing a host of its own when its
 * calls exist.
 */
class ClosedModuleHost implements ModuleHost
{
    /** @param string $module the module this host is bound to (FamilyGame::moduleHost()) */
    public function __construct(private string $module) {}

    public function play(int $userId, string $kind, callable $move, array $options = []): array
    {
        throw new GameError('module_off', ['module' => $this->module]);
    }

    public function forEmpire(int $empireId, callable $change): void
    {
        throw new GameError('module_off', ['module' => $this->module]);
    }
}

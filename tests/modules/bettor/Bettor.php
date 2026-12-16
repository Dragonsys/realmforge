<?php

declare(strict_types=1);

namespace RealmForge\Modules\Bettor;

use RealmForge\Core\Module;
use RealmForge\Core\ModuleHost;
use RealmForge\Core\Play;

/**
 * A module on module API 2 for the host's tests (tests/php/ModuleHostTest.php): it adds no pages and does nothing by
 * itself; a test hands it the move to play, and the module runs it through the host as a real one would.
 */
final class Bettor extends Module
{
    /**
     * @param callable(Play):(array<string,mixed>|null) $move
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function run(int $userId, string $kind, callable $move, array $options = []): array
    {
        return $this->module->host()->play($userId, $kind, $move, $options);
    }

    public function host(): ModuleHost
    {
        return $this->module->host();
    }

    /** A listener for empire.defeated, a module API 2 point. @param array<string,mixed> $event */
    public function onDefeated(array $event): void
    {
    }
}

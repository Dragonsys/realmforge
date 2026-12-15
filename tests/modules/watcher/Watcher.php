<?php

declare(strict_types=1);

namespace RealmForge\Modules\Watcher;

use RealmForge\Core\Module;
use RealmForge\Core\ModuleContext;

/**
 * A module on module API 2 for the change tests (tests/php/ModuleChangeTest.php): it listens to `empire.turn_ended` and
 * `round.daily` and does nothing by itself; a test sets what each listener does, and it runs as a real module's would.
 */
final class Watcher extends Module
{
    /** @var ?callable(array<string,mixed>, ModuleContext):void */
    public static $onTurn = null;

    /** @var ?callable(array<string,mixed>, ModuleContext):void */
    public static $onDay = null;

    /** @param array<string,mixed> $event */
    public function onTurnEnded(array $event): void
    {
        if (self::$onTurn !== null) {
            (self::$onTurn)($event, $this->module);
        }
    }

    /** @param array<string,mixed> $event */
    public function onDaily(array $event): void
    {
        if (self::$onDay !== null) {
            (self::$onDay)($event, $this->module);
        }
    }
}

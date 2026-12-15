<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The changes every listener of one event asks for, kept together: the `change` entry of an `empire.turn_ended` event.
 * The engine applies them after the last listener has run. A listener does not use it directly: it asks its own
 * module's context for its part (`ModuleContext::change($event)`), so each change is known by the module that made it
 * and the ruleset's limits for that module apply.
 */
interface EmpireChangeSet
{
    /** The change as one module sees it. */
    public function by(string $module): EmpireChange;
}

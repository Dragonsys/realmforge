<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The base of every module's class (docs/MODULES.md). The class is named in the module's manifest and lives in
 * modules/<name>/, in the namespace RealmForge\Modules\<Name>. Its hook handlers are the public methods the manifest
 * names: a listener gets the event, a filter gets the value and the context and returns the value.
 */
abstract class Module
{
    public function __construct(protected ModuleContext $module) {}

    /** Add the module's pages, all under /m/<name>/. */
    public function routes(ModuleRoutes $routes, Web $web): void
    {
    }
}

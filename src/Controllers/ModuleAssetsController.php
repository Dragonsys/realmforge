<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AssetFiles;
use RealmForge\Core\Modules;

/**
 * Serves a picture from a module's `assets/` folder: GET /module/assets/{module}/{file}. Only for a module that is
 * installed, switched on, running on this server and whose file matches its tested version (Modules::assetPath()); every
 * other request, and any name that is not a plain image file name, is a plain 404 that says nothing about why.
 */
final class ModuleAssetsController
{
    public function __construct(private Modules $modules)
    {
    }

    /** The file with its type and an immutable cache header (its URL carries a version from its content), or a 404. */
    public function show(string $module, string $file): ?string
    {
        $path = preg_match(Modules::NAME_PATTERN, $module) === 1 ? $this->modules->assetPath($module, $file) : null;
        if ($path === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            return "Not found.\n";
        }
        AssetFiles::send($path, $file);
        return null;
    }
}

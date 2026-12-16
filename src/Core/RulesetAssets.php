<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The files a ruleset package ships in its `assets/` folder, which the engine serves (docs/RULESETS.md#its-own-stylesheet).
 * A file is served at /ruleset/assets/<name> for the running ruleset only, so a page under the strict
 * Content-Security-Policy can load it. One folder, no sub-folders, and only the types in TYPES: stylesheets (`.css`: the
 * ruleset's own sheet and a theme's) and the raster images a theme's background may be. The route, the name check and the
 * cache-busting version below are the same for every type. SVG is left out on purpose: it is a document that can carry
 * script, which would run on this site's own origin if someone opened the file's address; a raster image cannot.
 *
 * The files are part of the package, so config/rulesets.php hashes them with the rest (Modules::hashes()).
 */
final class RulesetAssets
{
    /** The path every asset is served under. */
    public const ROUTE = '/ruleset/assets/';

    /** @var array<string,string> the extension => the Content-Type it is served with */
    public const TYPES = [
        'css' => 'text/css; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    /** @var list<string> the extensions of TYPES that are images, which a theme may use as its background */
    public const IMAGES = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    /** The package's stylesheet, loaded after the engine's. */
    public const STYLESHEET = 'style.css';

    /** A file name: letters, digits, dots, dashes and underscores, one of the served extensions, no `..`. */
    public static function validName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) === 1 && !str_contains($name, '..')
            && isset(self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))]);
    }

    /** Whether a valid name is a stylesheet. */
    public static function isStylesheet(string $name): bool
    {
        return self::validName($name) && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'css';
    }

    /** Whether a valid name is one of the image types. */
    public static function isImage(string $name): bool
    {
        return self::validName($name) && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMAGES, true);
    }

    /** The Content-Type of a valid name. */
    public static function type(string $name): string
    {
        return self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * The path of an asset of the ruleset's package, or null: not a valid name, not a package (the test ruleset has
     * none), no such file, or a file that is not inside the package's assets folder.
     */
    public static function path(string $ruleset, string $name, ?string $dir = null): ?string
    {
        $package = Rulesets::path($ruleset, $dir);
        if ($package === null || !self::validName($name)) {
            return null;
        }
        $root = realpath($package . '/assets');
        $file = $root === false ? false : realpath($root . '/' . $name);
        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $file;
    }

    /**
     * The URL of an asset with a version made from its content (/ruleset/assets/style.css?v=3f2a9c...), so a cache in front
     * of the site (a browser, a CDN) fetches the file again as soon as it changes. Null when the package has no such file.
     */
    public static function url(string $ruleset, string $name = self::STYLESHEET, ?string $dir = null): ?string
    {
        $file = self::path($ruleset, $name, $dir);
        return $file === null ? null : self::ROUTE . $name . '?v=' . substr((string)hash_file('sha256', $file), 0, 12);
    }
}

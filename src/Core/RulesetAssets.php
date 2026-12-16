<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The files a ruleset package ships in its `assets/` folder, which the engine serves (docs/RULESETS.md#its-own-stylesheet).
 * A file is served at /ruleset/assets/<name> for the running ruleset only, so a page under the strict
 * Content-Security-Policy can load it: stylesheets (`.css`: the ruleset's own sheet and a theme's) and raster images (a
 * theme's background, and the pictures of the `images` section). The name check, the types, the cache headers and the
 * content-hash version in the URL are AssetFiles', the same for every package; this class finds the package of a ruleset.
 *
 * The files are part of the package, so config/rulesets.php hashes them with the rest (Modules::hashes()).
 */
final class RulesetAssets
{
    /** The path every asset is served under. */
    public const ROUTE = '/ruleset/assets/';

    /** @var array<string,string> the extension => the Content-Type it is served with */
    public const TYPES = AssetFiles::TYPES;

    /** @var list<string> the extensions of TYPES that are images, which a theme may use as its background */
    public const IMAGES = AssetFiles::IMAGES;

    /** The package's stylesheet, loaded after the engine's. */
    public const STYLESHEET = 'style.css';

    /** A file name: letters, digits, dots, dashes and underscores, one of the served extensions, no `..`. */
    public static function validName(string $name): bool
    {
        return AssetFiles::validName($name);
    }

    /** Whether a valid name is a stylesheet. */
    public static function isStylesheet(string $name): bool
    {
        return AssetFiles::isStylesheet($name);
    }

    /** Whether a valid name is one of the image types. */
    public static function isImage(string $name): bool
    {
        return AssetFiles::isImage($name);
    }

    /** The Content-Type of a valid name. */
    public static function type(string $name): string
    {
        return AssetFiles::type($name);
    }

    /**
     * The path of an asset of the ruleset's package, or null: not a valid name, not a package (the test ruleset has
     * none), no such file, or a file that is not inside the package's assets folder.
     */
    public static function path(string $ruleset, string $name, ?string $dir = null): ?string
    {
        $package = Rulesets::path($ruleset, $dir);
        return $package === null ? null : AssetFiles::path($package, $name);
    }

    /**
     * The URL of an asset with a version made from its content (/ruleset/assets/style.css?v=3f2a9c...), so a cache in front
     * of the site (a browser, a CDN) fetches the file again as soon as it changes. Null when the package has no such file.
     */
    public static function url(string $ruleset, string $name = self::STYLESHEET, ?string $dir = null): ?string
    {
        $package = Rulesets::path($ruleset, $dir);
        return $package === null ? null : AssetFiles::url(self::ROUTE, $package, $name);
    }
}

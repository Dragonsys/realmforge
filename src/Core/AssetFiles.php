<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The rules for serving files out of a package's `assets/` folder, shared by everything that serves such files (a ruleset
 * package now, a module's later): which names and types are allowed, how a name is turned into a path inside the folder,
 * the content-hash version in a file's URL, and the response headers.
 *
 * One folder, no sub-folders, and only the types in TYPES: stylesheets (`.css`) and the raster images a page or a theme
 * may show. SVG is left out on purpose: it is a document that can carry script, which would run on this site's own origin
 * if someone opened the file's address; a raster image cannot. RulesetAssets applies these rules to the running ruleset.
 */
final class AssetFiles
{
    /** @var array<string,string> the extension => the Content-Type it is served with */
    public const TYPES = [
        'css' => 'text/css; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    /** @var list<string> the extensions of TYPES that are images */
    public const IMAGES = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    /** What a stylesheet is served with: a day, since an edited sheet is rare and the version in its URL changes with it. */
    public const CACHE_STYLESHEET = 'public, max-age=86400';

    /** What an image is served with: a year, and never revalidated, since the version in its URL changes with the file. */
    public const CACHE_IMAGE = 'public, max-age=31536000, immutable';

    /** A file name: letters, digits, dots, dashes and underscores, one of the served extensions, no `..`. */
    public static function validName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) === 1 && !str_contains($name, '..')
            && isset(self::TYPES[self::extension($name)]);
    }

    /** Whether a valid name is a stylesheet. */
    public static function isStylesheet(string $name): bool
    {
        return self::validName($name) && self::extension($name) === 'css';
    }

    /** Whether a valid name is one of the image types. */
    public static function isImage(string $name): bool
    {
        return self::validName($name) && in_array(self::extension($name), self::IMAGES, true);
    }

    /** The Content-Type of a valid name. */
    public static function type(string $name): string
    {
        return self::TYPES[self::extension($name)] ?? 'application/octet-stream';
    }

    /** The Cache-Control header of a valid name: an image for a year, anything else (a stylesheet) for a day. */
    public static function cacheControl(string $name): string
    {
        return self::isImage($name) ? self::CACHE_IMAGE : self::CACHE_STYLESHEET;
    }

    /**
     * The path of a file in a package's assets folder, or null: not a valid name, no such file, or a file that is not
     * inside the folder (a link out of it).
     */
    public static function path(string $packageDir, string $name): ?string
    {
        if (!self::validName($name)) {
            return null;
        }
        $root = realpath($packageDir . '/assets');
        $file = $root === false ? false : realpath($root . '/' . $name);
        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $file;
    }

    /** A version made from the file's content (the first 12 characters of its SHA-256), so a changed file has a new URL. */
    public static function version(string $path): string
    {
        return substr((string)hash_file('sha256', $path), 0, 12);
    }

    /** The URL of a file under $route with its version (/ruleset/assets/style.css?v=3f2a9c...), or null when there is no such file. */
    public static function url(string $route, string $packageDir, string $name): ?string
    {
        $file = self::path($packageDir, $name);
        return $file === null ? null : $route . $name . '?v=' . self::version($file);
    }

    /** Send a file with its type, length and cache header. The caller has found it with path(). */
    public static function send(string $path, string $name): void
    {
        header('Content-Type: ' . self::type($name));
        header('Cache-Control: ' . self::cacheControl($name));
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}

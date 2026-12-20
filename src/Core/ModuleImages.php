<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The pictures of one module (its `images` section in module.json, docs/MODULES.md#images) as <img> tags, for the module's
 * class (`ModuleContext::image()`) and its views (`$modImg->tag('banner', 'banner')`). A picture is a file in the
 * module's own `assets/` folder, served by `/module/assets/{module}/{file}` for a module that is installed, switched on,
 * running on this server and whose file matches the tested version (Modules::assetPath()). The tag itself is Images'
 * (the same size classes, width and height, lazy loading and escaping as a ruleset's pictures).
 *
 * A tag comes with the text it goes with, never instead of it: a key the module has no picture for, a file that is missing
 * or cannot be read, a module that is not serving its files and an admin page (which shows none) all give an empty string.
 * The alt text is the one the caller gives, or empty (the page prints the words beside the picture); the banner's
 * default is the module's title.
 */
final class ModuleImages
{
    /** A key: a short lower-case word. `banner` (across the module's page) and `icon` (the module's own) are the usual two. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** At most this many different files a module should have, as for a ruleset. */
    public const MAX_IMAGES = Images::MAX_IMAGES;

    /**
     * @param array<string,string> $images key => file name in the module's assets/ folder (normalize())
     * @param string $title the module's title, the banner's default alt text
     */
    public function __construct(private string $module = '', private array $images = [], private ?Modules $modules = null,
        private string $title = '')
    {
    }

    /** Nothing to show: what the admin pages, a module with no images and an API 1 module get. */
    public static function none(): self
    {
        return new self();
    }

    /**
     * The keys of an `images` section with a file name; whatever does not have the right shape is left out (the manifest
     * check, problems(), refuses it before).
     * @return array<string,string>
     */
    public static function normalize(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $key => $file) {
            if (is_string($file)) {
                $out[(string)$key] = $file;
            }
        }
        return $out;
    }

    /**
     * What is wrong with a manifest's `images` section, in plain words: not an object, a key that is not a short lower-case
     * word, a value that is not a plain file name ending in png, jpg, jpeg, webp or gif (SVG and stylesheets are refused),
     * or a module on API 1. Empty when the section is absent or good.
     * @return list<string>
     */
    public static function problems(mixed $section, int $api, bool $present): array
    {
        if (!$present) {
            return [];
        }
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            return ['images must be an object of key => file name'];
        }
        $problems = [];
        if ($api < 2 && $section !== []) {
            $problems[] = 'images needs "api": 2, because module images came in module API 2';
        }
        foreach ($section as $key => $file) {
            if (preg_match(self::KEY_PATTERN, (string)$key) !== 1) {
                $problems[] = "images.$key: a key is a short lower-case word (letters, digits and _, starting with a letter)";
            } elseif (!is_string($file) || !AssetFiles::isImage($file)) {
                $problems[] = "images.$key must be a plain file name in assets/ ending in .png, .jpg, .jpeg, .webp or .gif";
            }
        }
        return $problems;
    }

    /**
     * What is wrong with a module's pictures, for the admin Modules page: a file that is missing (the text is shown instead),
     * not a readable image, over the size limits, or more than MAX_IMAGES files. Warnings only: the module still runs.
     * @param string $dir the module's folder
     * @return list<string>
     */
    public static function warnings(string $dir, mixed $section): array
    {
        /** @var array<string,array{use:string, banner_only:bool}> $files */
        $files = [];
        foreach (self::normalize($section) as $key => $file) {
            $files[$file] = isset($files[$file])
                ? ['use' => $files[$file]['use'], 'banner_only' => $files[$file]['banner_only'] && $key === 'banner']
                : ['use' => "images.$key", 'banner_only' => $key === 'banner'];
        }
        $out = [];
        if (count($files) > self::MAX_IMAGES) {
            $out[] = 'it lists ' . count($files) . ' images, over the ' . self::MAX_IMAGES . ' a module should have';
        }
        foreach ($files as $file => $info) {
            $path = AssetFiles::path($dir, $file);
            if ($path === null) {
                $out[] = "assets/$file is missing ({$info['use']}), so its text is shown without the picture";
                continue;
            }
            array_push($out, ...Images::fileWarnings($path, $file, $info['banner_only']));
        }
        return $out;
    }

    /** The file name of a picture, or null when the module has none for the key. */
    public function file(string $key): ?string
    {
        return $this->images[$key] ?? null;
    }

    /**
     * The <img> tag of one of the module's pictures, or '' when there is none to show.
     * @param string $key `banner`, `icon` or any other key of the module's `images`
     * @param string $size icon, card or banner (a leading img- is allowed)
     * @param ?string $alt the alt text; null is empty (the page prints the words beside the picture), except for the banner,
     *     whose default is the module's title
     */
    public function tag(string $key, string $size = 'icon', ?string $alt = null): string
    {
        $file = $this->file($key);
        if ($file === null || $this->modules === null) {
            return '';
        }
        $path = $this->modules->assetPath($this->module, $file);
        $url = $path === null ? null : $this->modules->assetUrl($this->module, $file);
        $dims = $path === null ? null : Images::dimensions($path);
        if ($url === null || $dims === null) {
            return '';
        }
        return Images::element($url, $dims, $size, $alt ?? ($key === 'banner' ? $this->title : ''));
    }
}

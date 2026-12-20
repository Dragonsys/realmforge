<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The pictures of a ruleset (its `images` section, docs/RULESETS.md#images) as <img> tags for the views, which get one as
 * `$img`: `$img->tag('races', 'elf', 'icon')`, `$img->tag('banner')`. A picture is a file in the package's assets/ folder,
 * served by the asset route with a version taken from its content (RulesetAssets, AssetFiles).
 *
 * A tag always comes with the text it goes with, never instead of it: a ruleset with no images, a thing with no picture,
 * a file that is missing or cannot be read, and the admin pages (which show none) all give an empty string, and the
 * page reads as it did before pictures existed. The tag carries its size class (img-icon, img-card or img-banner, in
 * public/assets/css/site.css) and never an inline style, since the Content-Security-Policy forbids one, with the file's own
 * width and height so the page does not jump while it loads, and loading="lazy".
 *
 * The alt text is the thing's name (the ruleset's wording, Lang::name()), or empty when the view prints that name beside
 * the picture ($named, the default), since a screen reader would read it twice. The banner's is the game's name.
 *
 * The logo in the header is different (headerLogo()): it is shown at the header's height like the engine's own logo, with no
 * lazy loading, and the game's name is printed beside it unless the ruleset says the logo already carries it (`logo_has_name`).
 */
final class Images
{
    /**
     * The single pictures: the logo in the header, the banner on the front page and the Round page, and the favicon, the
     * icon in the browser's tab (a square PNG that every page links, see favicon()).
     */
    public const SINGLE = ['logo', 'banner', 'favicon'];

    /**
     * The kinds that hold a picture per thing: the images kind => the Lang kind that names the thing. `terrain` is for the
     * map (0.5.0 batch 3); with a `map` section its keys must be terrain of the map, without one any key of the short lowercase form
     * is accepted.
     * @var array<string,string>
     */
    public const KEYED = ['races' => 'race', 'units' => 'unit', 'buildings' => 'building', 'land_types' => 'land_type',
        'ops' => 'op', 'attack_types' => 'attack_type', 'resources' => 'resource', 'terrain' => 'terrain'];

    /** The size classes a tag may have: img-icon beside a name, img-card in a card, img-banner across the page. */
    public const SIZES = ['icon', 'card', 'banner'];

    /** What a package should hold, checked by warnings(): files, bytes a file, pixels a side (the banner may be wider). */
    public const MAX_IMAGES = 300;
    public const MAX_BYTES = 524288;
    public const MAX_SIDE = 1024;
    /** A file used only as the banner or the logo (a wordmark is wide) may be this many pixels a side. */
    public const MAX_BANNER_SIDE = 2400;
    /** The favicon is square, with a side of MIN_FAVICON_SIDE to MAX_FAVICON_SIDE pixels. */
    public const MIN_FAVICON_SIDE = 16;
    public const MAX_FAVICON_SIDE = 512;

    /** @var array<string,?array{0:int,1:int}> path|size|mtime => the file's width and height (null when unreadable) */
    private static array $sizes = [];

    /**
     * @param array<string,mixed> $images the section as RulesetInterface::images() gives it (logo, banner and a list per kind)
     * @param string $gameName the game's name, the banner's alt text
     */
    public function __construct(private array $images = [], private string $ruleset = '', private ?Lang $lang = null,
        private string $gameName = '', private ?string $dir = null)
    {
    }

    /** The engine's own logo (the "RealmForge" wordmark) in the web root, and the name its alt text carries. */
    public const ENGINE_LOGO = '/assets/logo.png';
    public const ENGINE_NAME = 'RealmForge';

    /**
     * The <img> tag of the engine's own logo, which the header shows where the ruleset has no logo of its own (every admin
     * page, the installer, and a ruleset that sets none). The versioned URL, the file's width and height and no inline style;
     * no lazy loading, since it sits at the top of the page. '' when the file is missing or unreadable.
     */
    public static function engineLogo(): string
    {
        $dims = self::dimensions(dirname(__DIR__, 2) . '/public' . self::ENGINE_LOGO);
        return $dims === null ? '' : self::logoElement(asset(self::ENGINE_LOGO), $dims, self::ENGINE_NAME);
    }

    /** The header's logo <img>: the `img-logo` class (the header's height, see site.css), the file's size, no lazy loading, no style. @param array{0:int,1:int} $dims */
    private static function logoElement(string $url, array $dims, string $alt): string
    {
        return '<img class="img-logo" src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" width="' . $dims[0] . '" height="' . $dims[1]
            . '" alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * The <img> tag of the ruleset's own logo for the header, at the header's height like the engine's logo (a wordmark keeps
     * its width, a square logo sits at that height), or '' when there is no logo to show (none set, or a missing or unreadable
     * file). The alt text is empty while the game's name is printed beside the logo, so a screen reader does not read it
     * twice, and the game's name when `logo_has_name` hides that text (logoHasName()).
     */
    public function headerLogo(): string
    {
        $source = $this->source('logo');
        return $source === null ? '' : self::logoElement($source[0], [$source[1], $source[2]], $this->logoHasName() ? $this->gameName : '');
    }

    /**
     * Whether the header leaves out the game's name because the logo carries it: `images.logo_has_name` is true (off by default)
     * and there is a logo to show. A ruleset whose logo file is missing keeps its name in the header.
     */
    public function logoHasName(): bool
    {
        return ($this->images['logo_has_name'] ?? false) === true && $this->source('logo') !== null;
    }

    /** Nothing to show: what the admin pages and a game with no ruleset package get. */
    public static function none(): self
    {
        return new self();
    }

    /**
     * An `images` section with its defaults filled in: `logo`, `banner` and `favicon` (a file name or null), `logo_has_name`
     * (a bool, false when not set) and every keyed kind (key => file name, empty when not set). What does not have the right
     * shape is left out; RulesetSchema refuses it before.
     * @return array{logo:?string, banner:?string, favicon:?string, logo_has_name:bool, races:array<string,string>, units:array<string,string>,
     *   buildings:array<string,string>, land_types:array<string,string>, ops:array<string,string>,
     *   attack_types:array<string,string>, resources:array<string,string>, terrain:array<string,string>}
     */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = [];
        foreach (self::SINGLE as $kind) {
            $out[$kind] = is_string($raw[$kind] ?? null) ? $raw[$kind] : null;
        }
        $out['logo_has_name'] = ($raw['logo_has_name'] ?? false) === true;
        foreach (array_keys(self::KEYED) as $kind) {
            $out[$kind] = [];
            foreach (is_array($raw[$kind] ?? null) ? $raw[$kind] : [] as $key => $file) {
                if (is_string($file)) {
                    $out[$kind][(string)$key] = $file;
                }
            }
        }
        return $out;
    }

    /** The file name of a picture, or null when the ruleset has none for it. */
    public function file(string $kind, ?string $key = null): ?string
    {
        if (in_array($kind, self::SINGLE, true)) {
            $file = $this->images[$kind] ?? null;
        } elseif ($key !== null && is_array($this->images[$kind] ?? null)) {
            $file = $this->images[$kind][$key] ?? null;
        } else {
            $file = null;
        }
        return is_string($file) ? $file : null;
    }

    /**
     * The favicon's versioned asset URL, or null when the ruleset sets none or the file is missing or not a readable image;
     * the page then links the engine's own icon (public/assets/favicon.png).
     */
    public function favicon(): ?string
    {
        return $this->source('favicon')[0] ?? null;
    }

    /**
     * The <img> tag of a picture, or '' when there is none to show.
     * @param string $kind logo, banner, or a keyed kind (KEYED)
     * @param ?string $key the thing's key (null for the logo and the banner)
     * @param string $size icon, card or banner (a leading img- is allowed)
     * @param bool $named whether the view prints the thing's name beside the picture, which then has an empty alt text
     */
    public function tag(string $kind, ?string $key = null, string $size = 'icon', bool $named = true): string
    {
        $source = $this->source($kind, $key);
        return $source === null ? '' : self::element($source[0], [$source[1], $source[2]], $size, $this->alt($kind, $key, $named));
    }

    /**
     * Where a picture is served from: its versioned URL and the file's own width and height, or null when there is none to
     * show (no picture set, a file that is missing or cannot be read). The map's SVG draws its terrain pictures from this.
     * @return ?array{0:string,1:int,2:int}
     */
    public function source(string $kind, ?string $key = null): ?array
    {
        $file = $this->file($kind, $key);
        $path = $file === null ? null : RulesetAssets::path($this->ruleset, $file, $this->dir);
        $url = $path === null ? null : RulesetAssets::url($this->ruleset, (string)$file, $this->dir);
        $dims = $path === null ? null : self::dimensions($path);
        return $url === null || $dims === null ? null : [$url, $dims[0], $dims[1]];
    }

    /**
     * One <img> tag, which every package's pictures share (a ruleset's here, a module's in ModuleImages): the size class (a
     * leading img- is allowed; an unknown size is an icon), the versioned URL, the file's own width and height, the alt
     * text escaped, lazy loading and no inline style.
     * @param array{0:int,1:int} $dims
     */
    public static function element(string $url, array $dims, string $size, string $alt): string
    {
        $size = preg_replace('/^img-/', '', $size) ?? $size;
        $size = in_array($size, self::SIZES, true) ? $size : 'icon';
        return '<img class="img-' . $size . '" src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" width="' . $dims[0]
            . '" height="' . $dims[1] . '" alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '" loading="lazy">';
    }

    /** The alt text: the game's name for the banner, the thing's name unless it is printed beside the picture, else empty. */
    private function alt(string $kind, ?string $key, bool $named): string
    {
        if ($kind === 'banner') {
            return $this->gameName;
        }
        if ($named) {
            return '';
        }
        if ($kind === 'logo') {
            return $this->gameName;
        }
        if ($key === null) {
            return '';
        }
        $lang = self::KEYED[$kind] ?? 'name';
        return $this->lang?->name($key, $lang) ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** A file's width and height, read once per request; null when it is not a readable image. @return ?array{0:int,1:int} */
    public static function dimensions(string $path): ?array
    {
        $key = $path . '|' . (int)filesize($path) . '|' . (int)filemtime($path);
        if (!array_key_exists($key, self::$sizes)) {
            $info = @getimagesize($path);
            self::$sizes[$key] = $info === false || $info[0] < 1 || $info[1] < 1 ? null : [(int)$info[0], (int)$info[1]];
        }
        return self::$sizes[$key];
    }

    /**
     * What is wrong with a package's pictures, as plain sentences, for the admin Ruleset page: a file that is missing (the
     * text is shown instead), not a readable image, or over the limits (MAX_*). Warnings only: a package with any of them
     * still runs. Empty when the ruleset has no images or all is well.
     * @param mixed $section the config's `images` section
     * @return list<string>
     */
    public static function warnings(string $ruleset, mixed $section, ?string $dir = null): array
    {
        $images = self::normalize($section);
        /** @var array<string,array{use:string, banner_only:bool, favicon:bool}> $files */
        $files = [];
        foreach ($images as $kind => $value) {
            foreach (is_array($value) ? $value : [$kind => $value] as $key => $file) {
                if (!is_string($file)) {
                    continue;
                }
                if (!isset($files[$file])) {
                    $files[$file] = ['use' => is_array($value) ? "$kind.$key" : $kind, 'banner_only' => in_array($kind, ['banner', 'logo'], true),
                        'favicon' => $kind === 'favicon'];
                } else {
                    $files[$file]['banner_only'] = $files[$file]['banner_only'] && in_array($kind, ['banner', 'logo'], true);
                    $files[$file]['favicon'] = $files[$file]['favicon'] || $kind === 'favicon';
                }
            }
        }
        $out = [];
        if (count($files) > self::MAX_IMAGES) {
            $out[] = 'it lists ' . count($files) . ' images, over the ' . self::MAX_IMAGES . ' a package should have';
        }
        foreach ($files as $file => $info) {
            $path = RulesetAssets::path($ruleset, $file, $dir);
            if ($path === null) {
                $out[] = "assets/$file is missing ({$info['use']}), so its text is shown without the picture";
                continue;
            }
            array_push($out, ...self::fileWarnings($path, $file, $info['banner_only']));
            if ($info['favicon']) {
                array_push($out, ...self::faviconWarnings($path, $file));
            }
        }
        return $out;
    }

    /**
     * What is wrong with a file used as the favicon, as plain sentences: not a PNG, not square, or a side outside
     * MIN_FAVICON_SIDE to MAX_FAVICON_SIDE pixels. A file the server cannot read is reported by fileWarnings() already.
     * @return list<string>
     */
    public static function faviconWarnings(string $path, string $file): array
    {
        $dims = self::dimensions($path);
        if ($dims === null) {
            return [];
        }
        $out = [];
        $info = @getimagesize($path);
        if ($info === false || $info[2] !== IMAGETYPE_PNG) {
            $out[] = "assets/$file is the favicon and is not a PNG";
        }
        if ($dims[0] !== $dims[1]) {
            $out[] = "assets/$file is the favicon and is {$dims[0]} x {$dims[1]} pixels, which is not square";
        } elseif ($dims[0] < self::MIN_FAVICON_SIDE || $dims[0] > self::MAX_FAVICON_SIDE) {
            $out[] = "assets/$file is the favicon and is {$dims[0]} pixels a side, outside " . self::MIN_FAVICON_SIDE . ' to '
                . self::MAX_FAVICON_SIDE;
        }
        return $out;
    }

    /**
     * What is wrong with one image file, as plain sentences: over MAX_BYTES, not an image the server can read, or more than
     * MAX_SIDE pixels a side (MAX_BANNER_SIDE for a file used only as a banner or a logo). Shared by every package's check.
     * @return list<string>
     */
    public static function fileWarnings(string $path, string $file, bool $bannerOnly): array
    {
        $out = [];
        $bytes = (int)filesize($path);
        if ($bytes > self::MAX_BYTES) {
            $out[] = "assets/$file is " . intdiv($bytes + 1023, 1024) . ' KB, over the ' . intdiv(self::MAX_BYTES, 1024) . ' KB limit';
        }
        $dims = self::dimensions($path);
        if ($dims === null) {
            $out[] = "assets/$file is not an image the server can read";
            return $out;
        }
        $limit = $bannerOnly ? self::MAX_BANNER_SIDE : self::MAX_SIDE;
        if (max($dims) > $limit) {
            $out[] = "assets/$file is {$dims[0]} x {$dims[1]} pixels, over the $limit a side";
        }
        return $out;
    }
}

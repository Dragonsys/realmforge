<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A ruleset's colours and the themes a player may choose from (docs/RULESETS.md#colours-and-themes).
 *
 * A theme is `colors` (some of COLORS, each a hex colour), a `font` (a key of FONTS), and optionally a `stylesheet` and a
 * `background` image from the package's assets/ folder. The ruleset's `theme` section is the base every theme starts from
 * (or, with no `themes`, its one and only theme, which has no choice to offer); each entry of `themes` changes some of it.
 * The engine writes the colours as the CSS variables its stylesheet already uses, in a generated stylesheet served at
 * /theme.css (ThemeController), so the page needs no inline style, and a colour or font that is not in the theme stays the
 * engine's own. Admin pages never link it.
 *
 * The generated stylesheet is keyed by theme (/theme.css?t=<key>&v=<hash of its text>), so it is the same for every player
 * who has that theme and a cache in front of the site (a browser, a CDN) can keep it: what varies per player is the
 * address the page links, not the file behind one address. It holds the swatch class of every theme too (`swatch-<key>`),
 * so the Preferences page can show each choice's colours without a style attribute.
 *
 * Which theme a visitor sees: the one they chose (a player setting, SETTING), when it exists and is offered; else the
 * server's default (the admin's `themes.default`), else the ruleset's `default_theme`, else the first one. The admin may
 * limit what is offered (`themes.offered`, theme keys split by commas; empty for all).
 */
final class Themes
{
    /** The colours a theme may set: the CSS variables of public/assets/css/site.css. */
    public const COLORS = ['bg', 'panel', 'line', 'text', 'muted', 'accent', 'ok', 'bad', 'warn'];

    /** @var array<string,string> the engine's own colours (site.css), which a swatch shows for a colour a theme leaves out */
    public const ENGINE_COLORS = ['bg' => '#14161a', 'panel' => '#1e2127', 'line' => '#333842', 'text' => '#e6e3dc',
        'muted' => '#9a9890', 'accent' => '#d9a441', 'ok' => '#6fbf73', 'bad' => '#e06c5a', 'warn' => '#e0a83a'];

    /** A colour: #rgb or #rrggbb. */
    public const COLOR_PATTERN = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D';

    /** @var array<string,string> the fonts a theme may name, each a stack of fonts every system has one of */
    public const FONTS = [
        'system' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        'humanist' => 'Optima, Candara, "Segoe UI", "Trebuchet MS", "Gill Sans", sans-serif',
        'serif' => 'Georgia, "Iowan Old Style", "Palatino Linotype", Palatino, "Times New Roman", serif',
        'mono' => 'ui-monospace, "Cascadia Mono", Consolas, "Liberation Mono", Menlo, monospace',
    ];

    /** The settings of a theme. */
    public const KEYS = ['colors', 'font', 'stylesheet', 'background'];

    /** A theme's key: the class of its swatch and the value a player's choice stores. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/D';

    /** The most themes a ruleset may have. */
    public const MAX_THEMES = 12;

    /** The key of a ruleset's one theme, when it sets `theme` and no `themes`. */
    public const SINGLE = 'default';

    /** The player setting that stores the choice (PlayerSettings). */
    public const SETTING = 'ui.theme';

    /** The path of the generated stylesheet. */
    public const ROUTE = '/theme.css';

    /** @var array<string,array{colors:array<string,string>, font:?string, stylesheet:?string, background:?string}> */
    private array $themes;
    /** @var list<string> */
    private array $offered;
    private string $default;

    /**
     * @param array<string,mixed> $theme RulesetInterface::theme(): `base`, `themes` and `default` (anything else is ignored)
     * @param array<string,mixed> $config the settings in force: themes.offered and themes.default
     */
    public function __construct(array $theme, private string $ruleset = '', array $config = [], private ?string $dir = null)
    {
        $base = self::definition($theme['base'] ?? []);
        $themes = [];
        foreach ((array)($theme['themes'] ?? []) as $key => $def) {
            if (is_string($key) && preg_match(self::KEY_PATTERN, $key) === 1) {
                $own = self::definition($def);
                $themes[$key] = ['colors' => $own['colors'] + $base['colors'], 'font' => $own['font'] ?? $base['font'],
                    'stylesheet' => $own['stylesheet'] ?? $base['stylesheet'], 'background' => $own['background'] ?? $base['background']];
            }
        }
        if ($themes === [] && ($base['colors'] !== [] || $base['font'] !== null || $base['stylesheet'] !== null || $base['background'] !== null)) {
            $themes[self::SINGLE] = $base;
        }
        $this->themes = $themes;
        $set = (array)($config['themes'] ?? []);
        $asked = array_values(array_intersect(array_keys($themes), self::keyList($set['offered'] ?? '')));
        $this->offered = $asked !== [] ? $asked : array_keys($themes);
        $this->default = $this->offered === [] ? '' : $this->pickDefault((string)($set['default'] ?? ''), (string)($theme['default'] ?? ''));
    }

    /**
     * A theme's settings, keeping only what is valid (so a ruleset class that skips the schema cannot put anything but a
     * colour, a known font and a file name into a stylesheet).
     * @return array{colors:array<string,string>, font:?string, stylesheet:?string, background:?string}
     */
    public static function definition(mixed $def): array
    {
        $def = is_array($def) ? $def : [];
        $colors = [];
        foreach (self::COLORS as $name) {
            $value = is_array($def['colors'] ?? null) ? ($def['colors'][$name] ?? null) : null;
            if (is_string($value) && preg_match(self::COLOR_PATTERN, $value) === 1) {
                $colors[$name] = strtolower($value);
            }
        }
        $font = $def['font'] ?? null;
        $sheet = $def['stylesheet'] ?? null;
        $image = $def['background'] ?? null;
        return ['colors' => $colors, 'font' => is_string($font) && isset(self::FONTS[$font]) ? $font : null,
            'stylesheet' => is_string($sheet) && RulesetAssets::isStylesheet($sheet) ? $sheet : null,
            'background' => is_string($image) && RulesetAssets::isImage($image) ? $image : null];
    }

    /**
     * The asset files a ruleset config's theme settings name, which its package must hold.
     * @param array<string,mixed> $config
     * @return list<string>
     */
    public static function files(array $config): array
    {
        $defs = [$config['theme'] ?? null];
        foreach (is_array($config['themes'] ?? null) ? $config['themes'] : [] as $def) {
            $defs[] = $def;
        }
        $out = [];
        foreach ($defs as $def) {
            foreach (['stylesheet', 'background'] as $k) {
                if (is_array($def) && is_string($def[$k] ?? null)) {
                    $out[] = $def[$k];
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> keys split by commas or spaces, in order, once each */
    public static function keyList(mixed $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', is_string($text) ? $text : '', -1, PREG_SPLIT_NO_EMPTY) ?: [] as $key) {
            if (!in_array($key, $out, true)) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** Every theme's key, in the ruleset's order. @return list<string> */
    public function keys(): array
    {
        return array_keys($this->themes);
    }

    /** The keys of the themes players may choose from. @return list<string> */
    public function offered(): array
    {
        return $this->offered;
    }

    /** The theme a visitor sees who has not chosen one: the admin's, else the ruleset's, else the first offered. '' with no theme. */
    public function defaultKey(): string
    {
        return $this->default;
    }

    /** Whether there is a choice to show: two or more themes offered. */
    public function hasChoice(): bool
    {
        return count($this->offered) > 1;
    }

    /** The key of the theme to show a visitor whose saved choice is $choice (null: none, as for a visitor not signed in). */
    public function resolve(mixed $choice): string
    {
        return is_string($choice) && in_array($choice, $this->offered, true) ? $choice : $this->default;
    }

    /**
     * The links a page needs for a theme: `style`, the generated stylesheet (null when the theme sets nothing the engine
     * does not already have), and `sheet`, the stylesheet from the package (null when it has none).
     * @return array{style:?string, sheet:?string}
     */
    public function links(string $key): array
    {
        $css = $this->css($key);
        $sheet = $this->themes[$key]['stylesheet'] ?? null;
        return ['style' => $css === null || $css === '' ? null : self::ROUTE . '?t=' . $key . '&v=' . substr(hash('sha256', $css), 0, 12),
            'sheet' => $sheet === null ? null : RulesetAssets::url($this->ruleset, $sheet, $this->dir)];
    }

    /**
     * The generated stylesheet of a theme: its colours and font as the variables of site.css, its background image, and
     * the swatch class of every theme. Empty when the theme sets none of those and there is nothing to choose; null for a
     * key that is not a theme.
     */
    public function css(string $key): ?string
    {
        $t = $this->themes[$key] ?? null;
        if ($t === null) {
            return null;
        }
        $lines = [];
        foreach ($t['colors'] as $name => $value) {
            $lines[] = "    --$name: $value;";
        }
        if ($t['font'] !== null) {
            $lines[] = '    --font: ' . self::FONTS[$t['font']] . ';';
        }
        if (isset($t['colors']['accent'])) {
            // the text on a button, which is the accent colour: dark on a light one, white on a dark one
            $lines[] = '    --on-accent: ' . (self::light($t['colors']['accent']) ? '#1a1a1a' : '#ffffff') . ';';
        }
        if (isset($t['colors']['bg'])) {
            $lines[] = '    color-scheme: ' . (self::light($t['colors']['bg']) ? 'light' : 'dark') . ';';
        }
        $out = $lines === [] ? '' : ":root {\n" . implode("\n", $lines) . "\n}\n";
        $image = $t['background'] === null ? null : RulesetAssets::url($this->ruleset, $t['background'], $this->dir);
        if ($image !== null) {
            $out .= "body {\n    background-image: url(\"$image\");\n    background-size: cover;\n"
                . "    background-position: center;\n    background-attachment: fixed;\n}\n";
        }
        if (count($this->themes) > 1) {
            foreach ($this->themes as $name => $other) {
                $c = $other['colors'] + self::ENGINE_COLORS;
                $out .= ".swatch-$name {\n    background: linear-gradient(90deg, {$c['bg']} 0 34%, {$c['panel']} 34% 67%, {$c['accent']} 67% 100%);\n"
                    . "    border-color: {$c['line']};\n}\n";
            }
        }
        return $out === '' ? '' : "/* Generated by the engine from the ruleset's theme settings. */\n" . $out;
    }

    /** Whether a hex colour is light (a relative luminance above 0.18, where black text reads better than white). */
    private static function light(string $hex): bool
    {
        $h = substr($hex, 1);
        if (strlen($h) === 3) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        }
        $lin = static function (string $pair): float {
            $v = hexdec($pair) / 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $lin(substr($h, 0, 2)) + 0.7152 * $lin(substr($h, 2, 2)) + 0.0722 * $lin(substr($h, 4, 2)) > 0.18;
    }

    private function pickDefault(string $admin, string $ruleset): string
    {
        foreach ([$admin, $ruleset] as $key) {
            if (in_array($key, $this->offered, true)) {
                return $key;
            }
        }
        return $this->offered[0];
    }
}

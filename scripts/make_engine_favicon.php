<?php

declare(strict_types=1);

/**
 * Generates the engine's own favicon, which every page links when its ruleset sets none (docs/RULESETS.md#images): an anvil
 * with a spark on a dark tile, drawn from shapes in code with PHP's GD (no source art, no third-party file):
 *
 *   php scripts/make_engine_favicon.php            writes public/assets/favicon.png (192 pixels) and public/favicon.ico
 *   php scripts/make_engine_favicon.php some/dir   writes both to another folder
 *
 * favicon.png is the icon the layout links (also as the apple-touch-icon). favicon.ico is the same picture at 64 pixels
 * inside an ICO file (an ICO may hold a PNG), for a browser or a tool that asks for /favicon.ico directly. The output is
 * the same every run.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!extension_loaded('gd')) {
    fwrite(STDERR, "This script needs PHP's gd extension.\n");
    exit(1);
}

require __DIR__ . '/art_canvas.php';

$root = rtrim((string)($argv[1] ?? dirname(__DIR__)), '/\\');
$assets = isset($argv[1]) ? $root : "$root/public/assets";
$icoDir = isset($argv[1]) ? $root : "$root/public";
foreach ([$assets, $icoDir] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot make $dir\n");
        exit(1);
    }
}

/** The icon on a 64 by 64 grid, drawn at $scale times that size and saved to $path. */
$draw = static function (int $scale, string $path): void {
    $c = new Canvas(64 * $scale, 64 * $scale);
    $pts = static fn(array $list): array => array_map(static fn(array $p): array => [$p[0] * $scale, $p[1] * $scale], $list);
    $c->tile('#2b3445', 12 * $scale);
    // the anvil: horn, face, waist and foot
    $c->poly($pts([[8, 26], [18, 22], [50, 22], [50, 30], [40, 30], [35, 35], [35, 43], [45, 48], [45, 53], [19, 53], [19, 48],
        [29, 43], [29, 35], [24, 30], [18, 30]]), '#b9c3d1');
    $c->poly($pts([[18, 22], [50, 22], [50, 25], [18, 25]]), '#e6ebf2');
    $c->poly($pts([[29, 43], [35, 43], [45, 48], [19, 48]]), '#8d99ab');
    // a spark above the face
    $c->poly($pts([[40, 8], [44, 15], [51, 17], [44, 19], [40, 26], [36, 19], [29, 17], [36, 15]]), '#e8742a');
    $c->poly($pts([[40, 12], [42, 16], [46, 17], [42, 18], [40, 22], [38, 18], [34, 17], [38, 16]]), '#f6d768');
    $c->save($path);
};

$draw(3, "$assets/favicon.png");

// the same picture at 64 pixels, as the one image of an ICO file
$small = tempnam(sys_get_temp_dir(), 'rfico');
if ($small === false) {
    fwrite(STDERR, "Cannot make a temporary file\n");
    exit(1);
}
$draw(1, $small);
$png = (string)file_get_contents($small);
unlink($small);
// header (reserved, type 1 = icon, one image), then the entry (64 x 64, no palette, 1 plane, 32 bits, size, offset 22)
file_put_contents("$icoDir/favicon.ico", pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 64, 64, 0, 0, 1, 32, strlen($png), 22) . $png);

echo "Wrote the engine's favicon to $assets and $icoDir\n";

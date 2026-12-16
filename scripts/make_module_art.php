<?php

declare(strict_types=1);

/**
 * Generates the pictures of the modules shipped with RealmForge (docs/MODULES.md#images): today the war chronicle's banner,
 * modules/chronicle/assets/banner.png, a 960 by 120 pixel field at dusk with two standards and crossed swords. Like the
 * demo ruleset's art (make_demo_art.php) it is generated from shapes in code with PHP's GD, with no source art, so anyone
 * can generate it again. The output is the same every run.
 *
 *   php scripts/make_module_art.php            writes modules/chronicle/assets/
 *   php scripts/make_module_art.php some/dir   writes to another folder
 *
 * After changing a picture, bump the module's version and print its new tested-version entry for config/modules.php
 * (php scripts/module_hashes.php modules/chronicle).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!extension_loaded('gd')) {
    fwrite(STDERR, "This script needs PHP's gd extension.\n");
    exit(1);
}

require __DIR__ . '/art_canvas.php';

$dir = rtrim((string)($argv[1] ?? dirname(__DIR__) . '/modules/chronicle/assets'), '/\\');
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot make $dir\n");
    exit(1);
}

// ---- the war chronicle's banner: a field at dusk, two standards and crossed swords, 960 by 120 (drawn at twice the size)
$banner = new Canvas(960, 120, 2);
$sky = ['#2a2440', '#3b2f55', '#52396a', '#6d4272', '#8a4c70', '#a85a68', '#c46e60', '#d98a5c', '#e5a65e'];
foreach ($sky as $i => $hex) {
    $banner->rect(0, $i * 9, 960, 11, $hex);
}
$banner->rect(0, 81, 960, 39, '#e5a65e');
foreach ([[70, 14], [210, 30], [380, 12], [520, 36], [700, 18], [860, 32]] as [$x, $y]) {
    $banner->ellipse($x, $y, 2.4, 2.4, '#f2e8cf');
}
$banner->ellipse(790, 66, 70, 70, '#e5a65e');
$banner->poly([[0, 92], [120, 70], [260, 86], [420, 62], [580, 84], [720, 66], [860, 88], [960, 72], [960, 120], [0, 120]], '#3d3050');
$banner->poly([[0, 106], [200, 90], [400, 104], [620, 88], [820, 104], [960, 94], [960, 120], [0, 120]], '#2b2438');

// two standards on the left and right of the medallion
foreach ([[300, '#a33a3a'], [660, '#3a5fa3']] as [$x, $cloth]) {
    $banner->rect($x, 22, 2.4, 90, '#e8e2d0');
    $banner->poly([[$x + 2.4, 24], [$x + 40, 28], [$x + 32, 38], [$x + 40, 48], [$x + 2.4, 46]], $cloth);
    $banner->ellipse($x + 1.2, 21, 5, 5, '#d9a441');
}

// the medallion: crossed swords on a shield
$banner->poly([[450, 14], [510, 14], [510, 62], [480, 100], [450, 62]], '#d9a441');
$banner->poly([[454, 18], [506, 18], [506, 60], [480, 94], [454, 60]], '#2b2438');
$banner->line(458, 26, 502, 74, 4, '#e6e9ee');
$banner->line(502, 26, 458, 74, 4, '#e6e9ee');
$banner->line(456, 66, 470, 80, 3.4, '#d9a441');
$banner->line(504, 66, 490, 80, 3.4, '#d9a441');
$banner->save("$dir/banner.png");

echo "Wrote the chronicle's banner to $dir\n";

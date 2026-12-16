<?php

declare(strict_types=1);

/**
 * Generates the pictures of the demo ruleset (rulesets/demo/assets/): flat 48 pixel icons for its races, land types,
 * buildings, units, ops, resources and two attack types, a 64 pixel logo and a banner. They are generated from shapes in code
 * with PHP's GD (no source art, no third-party file), so anyone can generate them again, change a colour and see the
 * ruleset's `images` section at work (docs/RULESETS.md#images):
 *
 *   php scripts/make_demo_art.php            writes rulesets/demo/assets/
 *   php scripts/make_demo_art.php some/dir   writes to another folder
 *
 * Every shape is on a 48 by 48 grid and is generated four times larger, then scaled down so the edges are smooth. The output is
 * the same every run. After changing a picture, record the package's new hashes (scripts/ruleset_hashes.php) in
 * config/rulesets.php.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!extension_loaded('gd')) {
    fwrite(STDERR, "This script needs PHP's gd extension.\n");
    exit(1);
}

/** A canvas that shapes are put on in grid units and that is saved smaller. */
final class Canvas
{
    public \GdImage $im;
    private int $k;

    public function __construct(private int $w, private int $h, int $k = 4)
    {
        $this->k = $k;
        $this->im = imagecreatetruecolor($w * $k, $h * $k);
        imagealphablending($this->im, false);
        imagesavealpha($this->im, true);
        imagefill($this->im, 0, 0, imagecolorallocatealpha($this->im, 0, 0, 0, 127));
        imagealphablending($this->im, true);
    }

    public function color(string $hex): int
    {
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        return (int)imagecolorallocate($this->im, (int)$r, (int)$g, (int)$b);
    }

    public function rect(float $x, float $y, float $w, float $h, string $hex): void
    {
        $k = $this->k;
        imagefilledrectangle($this->im, (int)round($x * $k), (int)round($y * $k), (int)round(($x + $w) * $k) - 1, (int)round(($y + $h) * $k) - 1,
            $this->color($hex));
    }

    public function ellipse(float $cx, float $cy, float $w, float $h, string $hex): void
    {
        $k = $this->k;
        imagefilledellipse($this->im, (int)round($cx * $k), (int)round($cy * $k), (int)round($w * $k), (int)round($h * $k), $this->color($hex));
    }

    /** @param list<array{0:float,1:float}> $points */
    public function poly(array $points, string $hex): void
    {
        $flat = [];
        foreach ($points as [$x, $y]) {
            $flat[] = (int)round($x * $this->k);
            $flat[] = (int)round($y * $this->k);
        }
        imagefilledpolygon($this->im, $flat, $this->color($hex));
    }

    /** A line as a polygon of the given thickness. */
    public function line(float $x1, float $y1, float $x2, float $y2, float $thick, string $hex): void
    {
        $len = max(0.001, hypot($x2 - $x1, $y2 - $y1));
        $dx = -($y2 - $y1) / $len * $thick / 2;
        $dy = ($x2 - $x1) / $len * $thick / 2;
        $this->poly([[$x1 + $dx, $y1 + $dy], [$x2 + $dx, $y2 + $dy], [$x2 - $dx, $y2 - $dy], [$x1 - $dx, $y1 - $dy]], $hex);
    }

    /** A ring: an outline of the given thickness. */
    public function ring(float $cx, float $cy, float $d, float $thick, string $hex): void
    {
        $k = $this->k;
        imagesetthickness($this->im, (int)round($thick * $k));
        imagearc($this->im, (int)round($cx * $k), (int)round($cy * $k), (int)round($d * $k), (int)round($d * $k), 0, 360, $this->color($hex));
        imagesetthickness($this->im, 1);
    }

    /** An arc of a circle, in degrees (0 is to the right, growing clockwise). */
    public function arc(float $cx, float $cy, float $d, int $from, int $to, float $thick, string $hex): void
    {
        $k = $this->k;
        imagesetthickness($this->im, (int)round($thick * $k));
        imagearc($this->im, (int)round($cx * $k), (int)round($cy * $k), (int)round($d * $k), (int)round($d * $k), $from, $to, $this->color($hex));
        imagesetthickness($this->im, 1);
    }

    /** The rounded tile every icon sits on. */
    public function tile(string $hex, float $r = 9): void
    {
        $this->rect($r, 0, $this->w - 2 * $r, $this->h, $hex);
        $this->rect(0, $r, $this->w, $this->h - 2 * $r, $hex);
        foreach ([[$r, $r], [$this->w - $r, $r], [$r, $this->h - $r], [$this->w - $r, $this->h - $r]] as [$x, $y]) {
            $this->ellipse($x, $y, 2 * $r, 2 * $r, $hex);
        }
    }

    /** A star with $n points. */
    public function star(float $cx, float $cy, float $outer, float $inner, int $n, string $hex, float $turn = -M_PI / 2): void
    {
        $pts = [];
        for ($i = 0; $i < 2 * $n; $i++) {
            $r = $i % 2 === 0 ? $outer : $inner;
            $a = $turn + $i * M_PI / $n;
            $pts[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
        }
        $this->poly($pts, $hex);
    }

    public function save(string $path): void
    {
        $out = imagecreatetruecolor($this->w, $this->h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $this->im, 0, 0, 0, 0, $this->w, $this->h, $this->w * $this->k, $this->h * $this->k);
        imagepng($out, $path, 9);
    }
}

$dir = rtrim((string)($argv[1] ?? dirname(__DIR__) . '/rulesets/demo/assets'), '/\\');
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot make $dir\n");
    exit(1);
}

/** Generate one 48 pixel icon: a tile in $tile, then whatever $draw puts on it. */
$icon = static function (string $file, string $tile, callable $draw) use ($dir): void {
    $c = new Canvas(48, 48);
    $c->tile($tile);
    $draw($c);
    $c->save("$dir/$file");
};

// a person: head and shoulders, in the given skin and cloth colours
$person = static function (Canvas $c, string $skin, string $cloth, float $y = 0): void {
    $c->ellipse(24, 17 + $y, 12, 12, $skin);
    $c->poly([[10, 42], [12, 31 + $y], [18, 27 + $y], [30, 27 + $y], [36, 31 + $y], [38, 42]], $cloth);
};

// ---- races
$icon('race-human.png', '#4a6fa5', static function (Canvas $c) use ($person): void {
    $person($c, '#f1c9a0', '#2e4a78');
    $c->poly([[17.5, 15], [19, 8], [29, 8], [30.5, 15], [24, 12]], '#6b4423');
});
$icon('race-elf.png', '#3f8f5a', static function (Canvas $c) use ($person): void {
    $person($c, '#f4dcc0', '#1f5c36');
    $c->poly([[18.5, 15], [10, 10], [18.5, 20]], '#f4dcc0');
    $c->poly([[29.5, 15], [38, 10], [29.5, 20]], '#f4dcc0');
    $c->poly([[17.5, 14], [24, 6], [30.5, 14], [24, 11]], '#e8d36a');
});
$icon('race-dwarf.png', '#8a5a36', static function (Canvas $c) use ($person): void {
    $person($c, '#e8b88c', '#5b3a20');
    $c->poly([[17.5, 20], [30.5, 20], [27, 36], [24, 40], [21, 36]], '#d98a32');
    $c->poly([[17, 14], [19, 7], [29, 7], [31, 14]], '#a9a9a9');
    $c->rect(16, 13, 16, 2.5, '#7a7a7a');
});

// ---- land types
$icon('land-plains.png', '#7cb7e0', static function (Canvas $c): void {
    $c->ellipse(35, 14, 9, 9, '#f5d65a');
    $c->rect(0, 28, 48, 20, '#6aa84f');
    foreach ([8, 17, 26, 35, 43] as $x) {
        $c->poly([[$x - 2, 36], [$x, 26], [$x + 2, 36]], '#a8d672');
    }
    $c->rect(0, 38, 48, 10, '#4f8a3a');
});
$icon('land-hills.png', '#9cc4d8', static function (Canvas $c): void {
    $c->poly([[0, 40], [14, 14], [28, 40]], '#7a8f4a');
    $c->poly([[16, 40], [32, 18], [48, 40]], '#5f7a38');
    $c->poly([[14, 14], [10.5, 21], [14, 19], [17.5, 22]], '#e8eef2');
    $c->rect(0, 38, 48, 10, '#4d6330');
});
$icon('land-marsh.png', '#4f7f78', static function (Canvas $c): void {
    $c->ellipse(24, 34, 36, 12, '#2f5a56');
    $c->ellipse(18, 36, 12, 4, '#6fa39a');
    foreach ([[14, 30], [20, 26], [31, 29], [36, 24]] as [$x, $h]) {
        $c->line($x, 36, $x + 0.5, $h, 1.8, '#a3b86a');
        $c->ellipse($x + 0.5, $h, 3.4, 5.6, '#7a5a3a');
    }
});

// ---- buildings
$icon('building-house.png', '#8aa4c4', static function (Canvas $c): void {
    $c->rect(11, 22, 26, 20, '#e6d3a8');
    $c->poly([[7, 24], [24, 8], [41, 24]], '#b5493a');
    $c->rect(21, 30, 7, 12, '#6b4423');
    $c->rect(14, 26, 5, 5, '#7cb7e0');
});
$icon('building-farm.png', '#9bbf6a', static function (Canvas $c): void {
    $c->poly([[9, 42], [9, 24], [24, 11], [39, 24], [39, 42]], '#b5493a');
    $c->rect(17, 28, 14, 14, '#f0e4d0');
    $c->line(17, 28, 31, 42, 1.6, '#b5493a');
    $c->line(31, 28, 17, 42, 1.6, '#b5493a');
    $c->rect(21, 17, 6, 4, '#f0e4d0');
});
$icon('building-temple.png', '#9a8fc4', static function (Canvas $c): void {
    $c->poly([[6, 20], [24, 7], [42, 20]], '#efe9d8');
    $c->rect(8, 20, 32, 3, '#d8cfae');
    foreach ([11, 19, 27, 35] as $x) {
        $c->rect($x, 24, 4, 14, '#efe9d8');
    }
    $c->rect(6, 38, 36, 4, '#d8cfae');
    $c->ellipse(24, 16, 5, 5, '#d9a441');
});
$icon('building-barracks.png', '#7a8590', static function (Canvas $c): void {
    $c->rect(8, 22, 32, 20, '#b8b2a4');
    foreach ([8, 16, 24, 32] as $x) {
        $c->rect($x, 17, 6, 6, '#b8b2a4');
    }
    $c->poly([[19, 42], [19, 32], [24, 28], [29, 32], [29, 42]], '#4a4036');
    $c->line(24, 7, 24, 17, 1.4, '#4a4036');
    $c->poly([[24, 7], [33, 10], [24, 13]], '#c0392b');
});
$icon('building-granary.png', '#c9a96a', static function (Canvas $c): void {
    $c->rect(14, 20, 20, 22, '#e2c27a');
    $c->ellipse(24, 20, 20, 16, '#d9a441');
    $c->rect(14, 20, 20, 5, '#e2c27a');
    $c->line(14, 30, 34, 30, 1.2, '#b08a3a');
    $c->line(14, 36, 34, 36, 1.2, '#b08a3a');
    $c->poly([[21, 42], [21, 35], [27, 35], [27, 42]], '#6b4423');
});
$icon('building-grove.png', '#5f9f6a', static function (Canvas $c): void {
    foreach ([[14, 30, 7], [34, 31, 6.5], [24, 22, 9]] as [$x, $y, $r]) {
        $c->rect($x - 1.2, $y, 2.4, 14, '#6b4423');
        $c->ellipse($x, $y - 2, $r * 2, $r * 2, '#2f7a3f');
        $c->ellipse($x - 2, $y - 4, $r, $r, '#4aa05a');
    }
});
$icon('building-watchtower.png', '#8c9eb0', static function (Canvas $c): void {
    $c->poly([[15, 42], [17, 18], [31, 18], [33, 42]], '#aeb4bc');
    foreach ([13, 20, 27] as $x) {
        $c->rect($x, 11, 6, 8, '#aeb4bc');
    }
    $c->poly([[21, 42], [21, 34], [24, 31], [27, 34], [27, 42]], '#4a4036');
    $c->rect(22, 22, 4, 6, '#2c3440');
});

// ---- units
$icon('unit-soldier.png', '#a9574a', static function (Canvas $c): void {
    $c->line(14, 36, 33, 11, 4.2, '#e6e9ee');
    $c->poly([[33, 11], [38, 7], [36, 14]], '#e6e9ee');
    $c->line(14, 22, 23, 33, 3, '#6b4423');
    $c->line(11, 37, 17, 31, 4, '#d9a441');
});
$icon('unit-archer.png', '#4f8a5a', static function (Canvas $c): void {
    $c->arc(20, 24, 30, 290, 70, 2.8, '#7a4f2a');
    $c->line(27.3, 10.7, 27.3, 37.3, 1, '#e8e2d0');
    $c->line(10, 24, 40, 24, 1.6, '#d8d2c0');
    $c->poly([[43, 24], [37, 20.5], [37, 27.5]], '#e6e9ee');
    $c->poly([[10, 24], [14, 20], [14, 24], [14, 28]], '#c0392b');
});
$icon('unit-spy.png', '#4a4a5e', static function (Canvas $c): void {
    $c->poly([[24, 6], [36, 20], [40, 42], [8, 42], [12, 20]], '#22222e');
    $c->ellipse(24, 22, 12, 13, '#f1c9a0');
    $c->poly([[24, 6], [35, 21], [24, 15], [13, 21]], '#22222e');
    $c->rect(15, 20, 18, 4, '#22222e');
    $c->ellipse(20, 22, 3, 2, '#f0e4d0');
    $c->ellipse(28, 22, 3, 2, '#f0e4d0');
});
$icon('unit-mage.png', '#5a4a9a', static function (Canvas $c): void {
    $c->poly([[24, 3], [34, 24], [14, 24]], '#3a2f78');
    $c->ellipse(24, 25, 24, 5, '#3a2f78');
    $c->ellipse(24, 32, 11, 11, '#f1c9a0');
    $c->poly([[14, 42], [17, 36], [31, 36], [34, 42]], '#3a2f78');
    $c->star(24, 15, 4, 1.7, 5, '#f5d65a');
});

// ---- ops
$icon('op-scout.png', '#4a7a9a', static function (Canvas $c): void {
    $c->line(30, 30, 40, 40, 5, '#6b4423');
    $c->ellipse(21, 21, 24, 24, '#d9a441');
    $c->ellipse(21, 21, 17, 17, '#bfe3f2');
    $c->poly([[14, 17], [18, 12], [20, 13], [16, 19]], '#ffffff');
});
$icon('op-bless.png', '#c9983a', static function (Canvas $c): void {
    $c->star(24, 24, 18, 4.5, 4, '#fff3b0');
    $c->star(24, 24, 11, 3.5, 4, '#ffffff', M_PI / 4);
    $c->ellipse(37, 11, 5, 5, '#fff3b0');
    $c->ellipse(11, 37, 4, 4, '#fff3b0');
});
$icon('op-blight.png', '#5a3f7a', static function (Canvas $c): void {
    $c->ellipse(24, 29, 18, 18, '#8ccf5a');
    $c->poly([[24, 5], [14.5, 25], [33.5, 25]], '#8ccf5a');
    $c->ellipse(19, 31, 5, 7, '#c8ef9a');
});

// ---- resources
$icon('resource-gold.png', '#7a6a3a', static function (Canvas $c): void {
    $c->ellipse(24, 24, 32, 32, '#e8b83a');
    $c->ellipse(24, 24, 24, 24, '#f6d768');
    $c->star(24, 24, 7, 3, 5, '#d9a441');
});
$icon('resource-food.png', '#5a8a4a', static function (Canvas $c): void {
    foreach ([16, 24, 32] as $x) {
        $c->line($x, 40, $x, 14, 1.4, '#d8c050');
        for ($y = 15; $y < 30; $y += 4.5) {
            $c->ellipse($x - 2.6, $y + 1, 4.2, 6, '#e8c84a');
            $c->ellipse($x + 2.6, $y + 1, 4.2, 6, '#e8c84a');
        }
        $c->ellipse($x, 11, 4.2, 7, '#e8c84a');
    }
    $c->rect(11, 33, 26, 3, '#8a5a36');
});
$icon('resource-ore.png', '#5d6670', static function (Canvas $c): void {
    $c->poly([[6, 40], [10, 22], [20, 16], [30, 24], [32, 40]], '#8e98a4');
    $c->poly([[20, 16], [30, 24], [24, 28], [14, 24]], '#b4bcc6');
    $c->poly([[26, 40], [30, 28], [38, 24], [44, 34], [42, 40]], '#6f7984');
    $c->poly([[38, 24], [44, 34], [38, 31]], '#98a2ae');
    $c->ellipse(16, 30, 3, 3, '#c8956a');
});
$icon('resource-deposits.png', '#6a5a4a', static function (Canvas $c): void {
    $c->rect(8, 18, 32, 22, '#8a5a36');
    $c->rect(8, 18, 32, 6, '#a8703f');
    $c->rect(8, 28, 32, 2.4, '#d9a441');
    $c->rect(20, 24, 8, 10, '#d9a441');
    $c->ellipse(24, 28, 3, 3, '#4a3320');
    $c->rect(23, 28, 2, 4, '#4a3320');
});

// ---- attack types
$icon('attack-raid.png', '#9a4a4a', static function (Canvas $c): void {
    $c->line(10, 38, 38, 10, 4, '#e6e9ee');
    $c->line(38, 38, 10, 10, 4, '#e6e9ee');
    $c->line(8, 31, 17, 40, 3.6, '#d9a441');
    $c->line(40, 31, 31, 40, 3.6, '#d9a441');
});
$icon('attack-volley.png', '#4a6a9a', static function (Canvas $c): void {
    foreach ([[10, 38], [20, 38], [30, 38]] as [$x, $y]) {
        $c->line($x, $y, $x + 8, $y - 24, 2, '#e8e2d0');
        $c->poly([[$x + 8.8, $y - 27], [$x + 4, $y - 21], [$x + 12, $y - 19]], '#e6e9ee');
        $c->poly([[$x - 1, $y + 1], [$x + 1, $y - 4], [$x + 3, $y]], '#c0392b');
    }
});

// ---- the logo: a hearth fire in a shield, 64 pixels
$logo = new Canvas(64, 64);
$logo->poly([[10, 6], [54, 6], [54, 34], [32, 60], [10, 34]], '#2f4f6f');
$logo->poly([[14, 10], [50, 10], [50, 33], [32, 55], [14, 33]], '#4a7aa8');
$logo->poly([[32, 14], [42, 30], [40, 44], [32, 50], [24, 44], [22, 30], [28, 36]], '#e8742a');
$logo->poly([[32, 26], [37, 36], [36, 44], [32, 47], [28, 44], [27, 36]], '#f6d768');
$logo->rect(18, 48, 28, 3, '#6b4423');
$logo->save("$dir/logo.png");

// ---- the banner: a valley at dusk, 1200 by 240 (generated at twice the size, scaled down)
$banner = new Canvas(1200, 240, 2);
$sky = ['#1b2a4a', '#243a60', '#2f4a76', '#41608c', '#5a7a9e', '#7a94ae', '#a4aab0', '#d6b88a', '#cfa57c', '#bf8c70', '#9a7468', '#6a5460', '#443f58'];
foreach ($sky as $i => $hex) {
    $banner->rect(0, $i * 18, 1200, 20, $hex);
}
foreach ([[90, 22], [260, 50], [420, 18], [560, 62], [780, 30], [940, 54], [1080, 20], [700, 84], [150, 90]] as [$x, $y]) {
    $banner->ellipse($x, $y, 3, 3, '#f5f0d8');
}
$banner->ellipse(960, 104, 84, 84, '#6f7f9e');
$banner->ellipse(960, 104, 56, 56, '#f6edc4');
$banner->poly([[0, 170], [140, 110], [300, 160], [470, 100], [640, 160], [820, 120], [1000, 165], [1200, 118], [1200, 240], [0, 240]], '#3a4a64');
$banner->poly([[0, 196], [180, 150], [380, 190], [560, 150], [760, 192], [960, 154], [1200, 194], [1200, 240], [0, 240]], '#2f5a4a');
$banner->poly([[0, 222], [260, 190], [560, 220], [880, 192], [1200, 220], [1200, 240], [0, 240]], '#244a3a');
foreach ([[300, 196], [352, 202], [820, 196], [880, 200], [930, 194]] as [$x, $y]) {
    $banner->rect($x, $y, 26, 18, '#d9c9a0');
    $banner->poly([[$x - 4, $y], [$x + 13, $y - 14], [$x + 30, $y]], '#8a3f33');
    $banner->rect($x + 10, $y + 7, 6, 11, '#f2c14e');
}
foreach ([[600, 205], [640, 210], [680, 203]] as [$x, $y]) {
    $banner->rect($x - 1.5, $y, 3, 12, '#4a3320');
    $banner->ellipse($x, $y - 4, 18, 22, '#1f4a33');
}
$banner->save("$dir/banner.png");

echo "Wrote the demo's pictures to $dir\n";

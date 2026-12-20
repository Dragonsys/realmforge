<?php

declare(strict_types=1);

/**
 * The canvas the picture scripts draw on (make_demo_art.php, make_module_art.php): shapes in grid units, drawn four times
 * larger and scaled down on save, so the edges are smooth. Needs PHP's gd extension.
 */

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

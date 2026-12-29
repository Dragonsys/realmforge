<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Where everything of a map is drawn: the numbers behind the page's inline SVG (src/Views/map.php), worked out on the server
 * from the map's view (GameMap::view()). The Content-Security-Policy forbids inline style, so every position is an attribute of
 * an SVG element (x, y, points, cx, cy, r), never a style; colours come from the terrain's `color` (a presentation attribute) and the
 * stylesheet. A grid cell is a square, a hex cell a pointy-top hexagon, a graph place a circle with lines for its links.
 */
final class MapDrawing
{
    /** A grid cell's side, a hex cell's radius, a graph place's radius, and the width a graph is drawn in. */
    private const SIDE = 36;
    private const RADIUS = 22;
    private const NODE = 14;
    private const SPREAD = 560;
    private const PAD = 40;
    /** The most markers drawn on one place (the list below the map names them all) and the most names a graph labels. */
    private const MARKS = 4;
    private const LABELS = 60;
    /** The colours that tell holders apart (the Okabe-Ito set, which stays distinct for most kinds of colour blindness); the tone of a holder picks one, going round when there are more holders. */
    private const TONES = ['#e69f00', '#56b4e9', '#009e73', '#f0e442', '#0072b2', '#d55e00', '#cc79a7', '#999999'];

    /** The colour of a holder's tone: the page tints a held place with it and the key shows it. */
    public static function tone(int $tone): string
    {
        return self::TONES[abs($tone) % count(self::TONES)];
    }

    /**
     * @param array<string,mixed> $view the map's view
     * @param ?string $selected the place whose details are shown, which is outlined
     * @return array{width:int, height:int, lines:list<array{x1:float,y1:float,x2:float,y2:float}>,
     *   cells:list<array{key:string, shape:string, attrs:array<string,string|int|float>, cx:float, cy:float, box:float, color:string,
     *     terrain:string, held:?string, title:string, label:?string, here:bool, selected:bool, seen:bool, marks:list<array{kind:string, mine:bool, cx:float, cy:float, r:float}>}>}
     */
    public static function draw(array $view, ?string $selected = null): array
    {
        $kind = (string)$view['kind'];
        $places = $view['places'];
        if ($places === []) {   // fog: a viewer with no place sees none
            return ['width' => 2, 'height' => 2, 'lines' => [], 'cells' => []];
        }
        $at = match ($kind) {
            'graph' => self::graph($places),
            'hex' => self::hex($places),
            default => self::grid($places),
        };
        $cells = [];
        $center = [];
        foreach ($places as $i => $p) {
            [$cx, $cy] = $at['centers'][$i];
            $center[$p['key']] = [$cx, $cy];
            $shape = match ($kind) {
                'graph' => ['circle', ['cx' => $cx, 'cy' => $cy, 'r' => self::NODE]],
                'hex' => ['polygon', ['points' => self::hexagon($cx, $cy)]],
                default => ['rect', ['x' => $cx - self::SIDE / 2, 'y' => $cy - self::SIDE / 2, 'width' => self::SIDE, 'height' => self::SIDE]],
            };
            $names = array_map(static fn(array $o): string => $o['name'] !== '' ? $o['name'] : $o['kind'], $p['occupants']);
            $held = is_array($p['holder'] ?? null) ? $p['holder'] : null;
            $cells[] = ['key' => $p['key'], 'shape' => $shape[0], 'attrs' => $shape[1], 'cx' => $cx, 'cy' => $cy,
                'box' => match ($kind) { 'graph' => self::NODE * 1.4, 'hex' => self::RADIUS * 1.2, default => self::SIDE * 0.8 },
                'color' => (string)($view['terrain'][$p['terrain']]['color'] ?? '#888888'), 'terrain' => $p['terrain'],
                'held' => $held === null ? null : self::tone((int)$held['tone']),
                'title' => $p['name'] . ' (' . $p['terrain_name'] . ')' . ($held === null ? '' : ', ' . $held['label'])
                    . ($names === [] ? '' : ': ' . implode(', ', $names)),
                'label' => $kind === 'graph' && count($places) <= self::LABELS ? $p['name'] : null,
                'here' => $view['you'] === $p['key'], 'selected' => $selected === $p['key'], 'seen' => !($p['visible'] ?? true),
                'marks' => self::marks($p['occupants'], $cx, $cy, $kind)];
        }
        $lines = [];
        foreach ($view['links'] as $l) {
            $lines[] = ['x1' => $center[$l['a']][0], 'y1' => $center[$l['a']][1], 'x2' => $center[$l['b']][0], 'y2' => $center[$l['b']][1]];
        }
        return ['width' => $at['width'], 'height' => $at['height'], 'lines' => $lines, 'cells' => $cells];
    }

    /**
     * @param list<array<string,mixed>> $places
     * @return array{width:int, height:int, centers:list<array{0:float,1:float}>}
     */
    private static function grid(array $places): array
    {
        $out = [];
        $w = $h = 0;
        foreach ($places as $p) {
            $out[] = [($p['x'] + 0.5) * self::SIDE + 1, ($p['y'] + 0.5) * self::SIDE + 1];
            $w = max($w, $p['x'] + 1);
            $h = max($h, $p['y'] + 1);
        }
        return ['width' => $w * self::SIDE + 2, 'height' => $h * self::SIDE + 2, 'centers' => $out];
    }

    /**
     * @param list<array<string,mixed>> $places
     * @return array{width:int, height:int, centers:list<array{0:float,1:float}>}
     */
    private static function hex(array $places): array
    {
        $col = self::RADIUS * sqrt(3);
        $out = [];
        $w = $h = 0.0;
        foreach ($places as $p) {
            $cx = round($col * ($p['x'] + $p['y'] / 2 + 0.5) + 1, 1);
            $cy = round(self::RADIUS * (1.5 * $p['y'] + 1) + 1, 1);
            $out[] = [$cx, $cy];
            $w = max($w, $cx + $col / 2 + 1);
            $h = max($h, $cy + self::RADIUS + 1);
        }
        return ['width' => (int)ceil($w), 'height' => (int)ceil($h), 'centers' => $out];
    }

    /**
     * @param list<array<string,mixed>> $places
     * @return array{width:int, height:int, centers:list<array{0:float,1:float}>}
     */
    private static function graph(array $places): array
    {
        $xs = array_column($places, 'x');
        $ys = array_column($places, 'y');
        $dx = max(1, max($xs) - min($xs));
        $dy = max(1, max($ys) - min($ys));
        $scale = self::SPREAD / max($dx, $dy);
        $out = [];
        foreach ($places as $p) {
            $out[] = [round(self::PAD + ($p['x'] - min($xs)) * $scale, 1), round(self::PAD + ($p['y'] - min($ys)) * $scale, 1)];
        }
        return ['width' => (int)ceil(2 * self::PAD + $dx * $scale), 'height' => (int)ceil(2 * self::PAD + $dy * $scale), 'centers' => $out];
    }

    private static function hexagon(float $cx, float $cy): string
    {
        $points = [];
        for ($i = 0; $i < 6; $i++) {
            $a = deg2rad(60 * $i + 30);
            $points[] = round($cx + self::RADIUS * cos($a), 1) . ',' . round($cy + self::RADIUS * sin($a), 1);
        }
        return implode(' ', $points);
    }

    /**
     * The markers of what stands on a place, side by side along its lower part.
     * @param list<array{kind:string, mine:bool}> $occupants
     * @return list<array{kind:string, mine:bool, cx:float, cy:float, r:float}>
     */
    private static function marks(array $occupants, float $cx, float $cy, string $kind): array
    {
        $shown = array_slice($occupants, 0, self::MARKS);
        $r = $kind === 'graph' ? 4.0 : 5.0;
        $y = $kind === 'graph' ? $cy : $cy + ($kind === 'hex' ? self::RADIUS : self::SIDE) * 0.3;
        $out = [];
        foreach ($shown as $i => $o) {
            $out[] = ['kind' => $o['kind'], 'mine' => $o['mine'], 'cx' => round($cx + ($i - (count($shown) - 1) / 2) * $r * 2.4, 1),
                'cy' => round($y, 1), 'r' => $r];
        }
        return $out;
    }
}

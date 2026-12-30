<?php

declare(strict_types=1);

namespace RealmForge\Orders\Computer;

/**
 * What a computer player's side knows of the board when it plans its orders, read from the view the host gives it
 * (OrdersHost::computerView()): the side's own units with the places each may reach, the terrain of the places the side knows, which of
 * them it can see right now, who is next to whom, who holds each place the ruleset says someone holds (`owners`, public like the rankings,
 * and so known for a place out of sight too), and the units of other sides in the places it can see. It holds nothing else. A unit
 * that stands where the side cannot see is not here, and no order of another side is, so a plan made from it knows only what a player
 * looking at the map page would.
 *
 * The rest is arithmetic on that: how much force the units of other sides next to a place could bring against it (`threat()`), what a
 * unit standing on a place holds with (`defence()`), how many steps lie between two places for a unit that may enter only some terrain
 * (`distances()`), whether the side holds a place (`holds()`) and which known place is the best connected to the rest (`hub()`, the
 * middle of a map that has none of its own).
 *
 * A unit of another side shows only its name, and a name that was given to it hides its kind, so its power is a guess: the power of its
 * type when the name is the type's own, else 1 (`known` says which). A careful player adds `$doubt` to what it does not know.
 */
final class Picture
{
    /** @var array<int,array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>}> the side's own units in play, by id */
    public array $units = [];

    /** @var array<string,list<array{side:int, power:int, known:bool, type:?string}>> the units of other sides on the places in sight */
    public array $foes = [];

    /** @var array<string,string> place => its terrain, for the places the side knows */
    public array $terrain = [];

    /** @var array<string,true> the places in sight now */
    public array $visible = [];

    /** @var array<string,list<string>> place => the places next to it, for the places the side knows and the neighbours of its units */
    public array $adjacent = [];

    /** @var array<string,int> place => the id of the side that holds it, for the places the ruleset says someone holds (public, in sight or not) */
    public array $owners = [];

    /** @var array<string,int> place => the side's own unit standing on it */
    public array $ownAt = [];

    /** @var array<string,array{x:int, y:int}> */
    public array $coords = [];

    public int $width = 0;
    public int $height = 0;
    public string $kind = 'grid';

    /** The side that leads the rankings when it is not this one. */
    public ?int $leader = null;

    public int $sideId = 0;

    /** @var array<string,array<string,int>> steps from a place to every other, by "place|terrain" */
    private array $steps = [];

    /** @var array<string,?string> the best connected place for each set of terrain, by the terrain */
    private array $hubs = [];

    /**
     * @param array<string,mixed> $view the computer's view (see OrdersHost::computerView())
     * @param array<string,array{power:int, moves:bool, terrain:list<string>, limit:?int}> $types the ruleset's unit types
     * @param bool $foreign whether a unit may support another side's (a rival's help counts as a threat then)
     * @param int $doubt what a careful player adds to a rival unit whose kind it does not know
     */
    public function __construct(array $view, private array $types, private bool $foreign, private int $doubt = 0)
    {
        $side = is_array($view['side'] ?? null) ? $view['side'] : [];
        $this->sideId = (int)($side['side_id'] ?? 0);
        foreach (is_array($side['units'] ?? null) ? $side['units'] : [] as $u) {
            if (!is_array($u) || !isset($u['unit_id'], $u['place'])) {
                continue;
            }
            $type = (string)($u['type'] ?? '');
            $id = (int)$u['unit_id'];
            $this->units[$id] = ['id' => $id, 'type' => $type, 'place' => (string)$u['place'], 'power' => (int)($u['power'] ?? 1),
                'moves' => (bool)($u['can_move'] ?? false), 'reach' => array_values(array_map('strval', (array)($u['reach'] ?? []))),
                'terrain' => $this->types[$type]['terrain'] ?? []];
            $this->ownAt[(string)$u['place']] = $id;
        }
        $map = is_array($view['map'] ?? null) ? $view['map'] : [];
        $this->kind = (string)($map['kind'] ?? 'grid');
        $this->width = (int)($map['width'] ?? 0);
        $this->height = (int)($map['height'] ?? 0);
        foreach (is_array($map['places'] ?? null) ? $map['places'] : [] as $key => $p) {
            if (!is_array($p)) {
                continue;
            }
            $key = (string)$key;
            $this->terrain[$key] = (string)($p['terrain'] ?? '');
            $this->coords[$key] = ['x' => (int)($p['x'] ?? 0), 'y' => (int)($p['y'] ?? 0)];
            if (!empty($p['visible'])) {
                $this->visible[$key] = true;
            }
            if (isset($p['owner']) && is_int($p['owner']) && $p['owner'] > 0) {
                $this->owners[$key] = $p['owner'];
            }
            foreach (is_array($p['units'] ?? null) ? $p['units'] : [] as $o) {
                if (!is_array($o) || !empty($o['mine'])) {
                    continue;
                }
                $type = isset($o['type']) && is_string($o['type']) && isset($this->types[$o['type']]) ? $o['type'] : null;
                $this->foes[$key][] = ['side' => (int)($o['side'] ?? 0), 'power' => $type !== null ? $this->types[$type]['power'] : 1, 'known' => $type !== null, 'type' => $type];
            }
        }
        foreach (is_array($map['adjacent'] ?? null) ? $map['adjacent'] : [] as $key => $near) {
            $this->adjacent[(string)$key] = array_values(array_map('strval', (array)$near));
        }
        // a unit always knows its own neighbours, whatever the map shows of them
        foreach ($this->units as $u) {
            foreach ($u['reach'] as $to) {
                $this->link($u['place'], $to);
            }
        }
        $first = null;
        foreach (is_array($view['rankings'] ?? null) ? $view['rankings'] : [] as $row) {
            if (is_array($row) && (int)($row['rank'] ?? 0) === 1) {
                $first = (int)($row['side_id'] ?? 0);
            }
        }
        $this->leader = $first !== null && $first !== $this->sideId ? $first : null;
    }

    private function link(string $a, string $b): void
    {
        if (!in_array($b, $this->adjacent[$a] ?? [], true)) {
            $this->adjacent[$a][] = $b;
        }
        if (!in_array($a, $this->adjacent[$b] ?? [], true)) {
            $this->adjacent[$b][] = $a;
        }
    }

    /**
     * Whether a unit of another side could enter a place: not when its kind is known and it does not move, or may not stand on that
     * terrain (a tower never comes down from its hill). A unit of unknown kind might.
     * @param array{side:int, power:int, known:bool, type:?string} $foe
     */
    private function mayEnter(array $foe, string $place): bool
    {
        $type = $foe['type'] === null ? null : ($this->types[$foe['type']] ?? null);
        if ($type === null) {
            return true;
        }
        return $type['moves'] && (!isset($this->terrain[$place]) || in_array($this->terrain[$place], $type['terrain'], true));
    }

    /**
     * The most force the units of one other side next to the place could bring against it: its strongest unit that could enter, and one
     * for each other of its units there that could back the move (and, where a unit may back another side's, half the units of the rest).
     * With $except a place whose units are left out (the place being attacked, when asking about a supporter's own place).
     */
    public function threat(string $place, ?string $except = null): int
    {
        /** @var array<int,array{max:int, n:int}> $by */
        $by = [];
        $all = 0;
        foreach ($this->adjacent[$place] ?? [] as $near) {
            if ($near === $except) {
                continue;
            }
            foreach ($this->foes[$near] ?? [] as $foe) {
                if (!$this->mayEnter($foe, $place)) {
                    continue;
                }
                $by[$foe['side']] ??= ['max' => 0, 'n' => 0];
                $by[$foe['side']]['max'] = max($by[$foe['side']]['max'], $foe['power'] + ($foe['known'] ? 0 : $this->doubt));
                $by[$foe['side']]['n']++;
                $all++;
            }
        }
        $best = 0;
        foreach ($by as $one) {
            $help = $one['n'] - 1 + ($this->foreign ? intdiv($all - $one['n'], 2) : 0);
            $best = max($best, $one['max'] + $help);
        }
        return $best;
    }

    /**
     * What the unit of another side on a place holds it with: its power, and its neighbours of the same side that could back it, as many
     * as a careful player fears (`hard`: all of them; `normal`: one; `easy`: none).
     */
    public function defence(string $place, string $difficulty): int
    {
        $foe = $this->foes[$place][0] ?? null;
        if ($foe === null) {
            return 0;
        }
        $mates = 0;
        foreach ($this->adjacent[$place] ?? [] as $near) {
            foreach ($this->foes[$near] ?? [] as $other) {
                $mates += $other['side'] === $foe['side'] ? 1 : 0;
            }
        }
        $backing = match ($difficulty) {
            'hard' => $mates,
            'easy' => 0,
            default => min(1, $mates),
        };
        return $foe['power'] + ($foe['known'] ? 0 : $this->doubt) + $backing;
    }

    /** How many units of other sides stand next to the place. */
    public function neighbours(string $place): int
    {
        $n = 0;
        foreach ($this->adjacent[$place] ?? [] as $near) {
            $n += count($this->foes[$near] ?? []);
        }
        return $n;
    }

    /**
     * The steps from $from to each place a unit that may enter only the terrain in $enter could walk to over the places the side knows.
     * @param list<string> $enter
     * @return array<string,int>
     */
    public function distances(string $from, array $enter): array
    {
        $key = $from . '|' . implode(',', $enter);
        if (isset($this->steps[$key])) {
            return $this->steps[$key];
        }
        $dist = [$from => 0];
        $queue = [$from];
        for ($i = 0; $i < count($queue); $i++) {
            $here = $queue[$i];
            foreach ($this->adjacent[$here] ?? [] as $next) {
                if (!isset($dist[$next]) && isset($this->terrain[$next]) && in_array($this->terrain[$next], $enter, true)) {
                    $dist[$next] = $dist[$here] + 1;
                    $queue[] = $next;
                }
            }
        }
        return $this->steps[$key] = $dist;
    }

    /** Whether the ruleset says this side holds the place (a place with no holder, or one that a rival holds, is not held). */
    public function holds(string $place): bool
    {
        return ($this->owners[$place] ?? null) === $this->sideId;
    }

    /**
     * The known place from which a unit that may enter only the terrain in $enter reaches the others in the fewest steps on average: the
     * most connected place of a graph, which has no middle to head for. A place that reaches more of the known map beats one that sits
     * close to only a few places, and a tie goes to the lower key, so the same board always gives the same place.
     * @param list<string> $enter
     */
    public function hub(array $enter): ?string
    {
        $key = implode(',', $enter);
        if (array_key_exists($key, $this->hubs)) {
            return $this->hubs[$key];
        }
        $places = [];
        foreach ($this->terrain as $place => $terrain) {
            if (in_array($terrain, $enter, true)) {
                $places[] = (string)$place;
            }
        }
        sort($places, SORT_STRING);
        $best = null;
        $most = 0.0;
        foreach ($places as $place) {
            $steps = $this->distances($place, $enter);
            $others = count($steps) - 1;
            $total = array_sum($steps);
            if ($others < 1) {
                continue;
            }
            $closeness = ($others / $total) * ($others / max(1, count($places) - 1));
            if ($closeness > $most) {
                [$best, $most] = [$place, $closeness];
            }
        }
        return $this->hubs[$key] = $best;
    }

    /** The known place nearest the middle of a grid or hex map, or null on a graph (which has no middle). */
    public function centre(): ?string
    {
        if ($this->kind === 'graph' || $this->width < 1 || $this->height < 1 || $this->coords === []) {
            return null;
        }
        $best = null;
        $least = PHP_FLOAT_MAX;
        foreach ($this->coords as $key => $c) {
            $d = abs($c['x'] - ($this->width - 1) / 2) + abs($c['y'] - ($this->height - 1) / 2);
            if ($d < $least) {
                [$best, $least] = [(string)$key, $d];
            }
        }
        return $best;
    }
}

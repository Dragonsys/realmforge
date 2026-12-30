<?php

declare(strict_types=1);

namespace RealmForge\Orders\Rulesets;

use RealmForge\Core\Images;
use RealmForge\Core\MapSpec;
use RealmForge\Core\Random;
use RealmForge\Core\RoundNames;
use RealmForge\Core\Themes;
use RealmForge\Orders\Board;
use RealmForge\Orders\BoardView;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\RoundOutcome;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\SideSeat;
use RealmForge\Orders\SideStart;
use RealmForge\Orders\SideState;
use RealmForge\Orders\TurnOutcome;
use RealmForge\Rulesets\InvalidRulesetException;

/**
 * An Orders ruleset that runs entirely from its config file. Most games need nothing more; one with rules of its own extends
 * this class (rulesets/<key>/src/<Class>.php, named by the manifest's "class") and overrides the hooks it needs.
 *
 * The config is checked by OrdersRulesetSchema when the ruleset is built, so every accessor can trust what it reads and only has
 * to fill in the defaults. The default hooks are the plain game: a seat starts with the units its config lists, an order of a type
 * the ruleset declared as extra is refused until the ruleset's class checks it (but one a side gives as a whole, or one given to a unit
 * whose type says its `place`, is accepted when it carries no values of its own, since the config says all there is to check), a turn
 * adds nothing of its own, a side scores a
 * set number of points for each unit it has, and the round goes on until the admin or the clock ends it.
 */
class ConfigOrdersRuleset implements OrdersRulesetInterface
{
    /** How many sides must be in play before a round can be won, when `sides.min_to_win` is not set. */
    public const MIN_TO_WIN = 2;

    /** @var array<string,mixed> */
    protected readonly array $config;

    /** @throws InvalidRulesetException when the config is not a whole, sound Orders game */
    public function __construct(array $config)
    {
        $problems = (new OrdersRulesetSchema())->validate($config);
        if ($problems !== []) {
            throw new InvalidRulesetException((string)($config['key'] ?? '?'), $problems);
        }
        $this->config = $config;
    }

    public function key(): string
    {
        return (string)$this->config['key'];
    }

    public function name(): string
    {
        return (string)$this->config['name'];
    }

    public function family(): string
    {
        return 'orders';
    }

    // ------------------------------------------------------------------ data

    public function turns(): array
    {
        $t = $this->config['turns'];
        $length = (int)($t['length_hours'] ?? 24);
        return ['hour' => (int)$t['hour'], 'length_hours' => $length,
            'first_window_hours' => (int)($t['first_window_hours'] ?? intdiv($length, 2)), 'lock_seconds' => (int)($t['lock_seconds'] ?? 0)];
    }

    public function sides(): array
    {
        $s = $this->config['sides'];
        $seats = [];
        foreach ($s['seats'] ?? [] as $key => $def) {
            $seats[(string)$key] = ['start' => array_map('strval', $def['start'])];
        }
        return ['mode' => (string)$s['mode'], 'seats' => $seats, 'spawn' => array_map('strval', $s['spawn'] ?? []),
            'max' => isset($s['max']) ? (int)$s['max'] : null, 'rename_units' => (bool)($s['rename_units'] ?? false),
            'min_to_win' => (int)($s['min_to_win'] ?? self::MIN_TO_WIN)];
    }

    public function unitTypes(): array
    {
        $all = array_keys($this->map()['terrain']);
        $out = [];
        foreach ($this->config['units'] as $key => $def) {
            $out[(string)$key] = ['power' => (int)($def['power'] ?? 1), 'moves' => (bool)($def['moves'] ?? true),
                'terrain' => array_map('strval', $def['terrain'] ?? $all), 'limit' => isset($def['limit']) ? (int)$def['limit'] : null];
        }
        return $out;
    }

    public function orderTypes(): array
    {
        $o = $this->config['orders'] ?? [];
        $enabled = (bool)($o['support']['enabled'] ?? true);
        $extra = array_map(static fn(mixed $e): string => (string)(is_array($e) ? $e['type'] : $e), $o['extra'] ?? []);
        return ['types' => ['hold', 'move', ...($enabled ? ['support'] : []), ...$extra],
            'support' => ['enabled' => $enabled, 'foreign' => (bool)($o['support']['foreign'] ?? true)], 'extra' => $extra];
    }

    public function sideOrders(): array
    {
        $out = [];
        foreach ($this->config['orders']['extra'] ?? [] as $e) {
            if (is_array($e) && ($e['scope'] ?? 'unit') === 'side') {
                $out[(string)$e['type']] = ['place' => (string)($e['place'] ?? 'required'), 'per_turn' => (int)($e['per_turn'] ?? 1)];
            }
        }
        return $out;
    }

    public function unitOrders(): array
    {
        $out = [];
        foreach ($this->config['orders']['extra'] ?? [] as $e) {
            if (!is_array($e)) {
                $out[(string)$e] = ['place' => null];
            } elseif (($e['scope'] ?? 'unit') === 'unit') {
                $out[(string)$e['type']] = ['place' => isset($e['place']) ? (string)$e['place'] : null];
            }
        }
        return $out;
    }

    public function resolution(): array
    {
        $r = $this->config['resolution'] ?? [];
        return ['dislodged' => (string)($r['dislodged'] ?? 'destroy'), 'retreat_choices' => (int)($r['retreat']['max_choices'] ?? 3)];
    }

    public function idle(): array
    {
        $i = $this->config['idle'] ?? [];
        return ['dormant_after' => isset($i['dormant_after']) ? (int)$i['dormant_after'] : null,
            'out_after' => isset($i['out_after']) ? (int)$i['out_after'] : null];
    }

    public function reports(): array
    {
        $r = $this->config['reports'] ?? [];
        return ['reveal' => (string)($r['reveal'] ?? 'seen'), 'keep' => (string)($r['keep'] ?? 'round')];
    }

    public function scoring(): array
    {
        return ['unit' => (int)($this->config['score']['unit'] ?? 1)];
    }

    public function rankings(): array
    {
        return ['tiebreak' => (string)($this->config['rankings']['tiebreak'] ?? 'units')];
    }

    public function map(): array
    {
        return MapSpec::normalize($this->config['map']) ?? throw new \LogicException('The map of a checked Orders ruleset is sound');
    }

    // ------------------------------------------------------------------ the core's sections

    public function navigation(): array
    {
        $n = $this->config['navigation'] ?? [];
        $links = [];
        foreach ($n['links'] ?? [] as $l) {
            $links[] = ['key' => (string)$l['key'], 'label' => (string)$l['label'], 'path' => (string)$l['path'],
                'audience' => (string)($l['audience'] ?? 'all')];
        }
        return ['hide' => array_map('strval', $n['hide'] ?? []), 'order' => array_map('strval', $n['order'] ?? []), 'links' => $links];
    }

    public function paths(): array
    {
        $out = [];
        foreach (is_array($this->config['paths'] ?? null) ? $this->config['paths'] : [] as $from => $to) {
            if (is_string($to) && (string)$from !== $to) {
                $out[(string)$from] = $to;
            }
        }
        return $out;
    }

    public function rankingsHide(): array
    {
        return [];
    }

    public function layout(): array
    {
        $l = $this->config['layout'] ?? [];
        $pages = [];
        foreach ($l['pages'] ?? [] as $page => $set) {
            $place = [];
            foreach ($set['place'] ?? [] as $column => $keys) {
                $place[(string)$column] = array_map('strval', $keys);
            }
            $pages[(string)$page] = ['columns' => (int)($set['columns'] ?? 1),
                'proportion' => isset($set['proportion']) ? (string)$set['proportion'] : null, 'place' => $place];
        }
        return ['width' => isset($l['width']) ? (string)$l['width'] : null, 'pages' => $pages];
    }

    public function theme(): array
    {
        $themes = [];
        foreach (is_array($this->config['themes'] ?? null) ? $this->config['themes'] : [] as $key => $def) {
            $themes[(string)$key] = Themes::definition($def);
        }
        return ['base' => Themes::definition($this->config['theme'] ?? null), 'themes' => $themes,
            'default' => isset($this->config['default_theme']) ? (string)$this->config['default_theme'] : null];
    }

    public function images(): array
    {
        return Images::normalize($this->config['images'] ?? null);
    }

    public function messages(): array
    {
        return ['players' => (bool)($this->config['messages']['players'] ?? true)];
    }

    public function roundNames(): array
    {
        $names = $this->config['round']['names'] ?? [];
        return RoundNames::parseList(is_array($names) || is_string($names) ? $names : []);
    }

    public function modules(): mixed
    {
        return $this->config['modules'] ?? null;
    }

    public function computer(): array
    {
        $c = is_array($this->config['computer'] ?? null) ? $this->config['computer'] : [];
        $personalities = [];
        foreach (is_array($c['personalities'] ?? null) ? $c['personalities'] : [] as $key => $p) {
            $personalities[(string)$key] = ['aggression' => is_array($p) && isset($p['aggression']) ? (float)$p['aggression'] : null];
        }
        $values = is_array($c['values'] ?? null) ? $c['values'] : [];
        $orders = [];
        foreach (is_array($c['orders'] ?? null) ? $c['orders'] : [] as $type => $hint) {
            $hint = is_array($hint) ? $hint : [];
            $extra = [];
            foreach (is_array($hint['extra'] ?? null) ? $hint['extra'] : [] as $name => $value) {
                $extra[(string)$name] = is_int($value) ? $value : (string)$value;
            }
            $orders[(string)$type] = ['weight' => isset($hint['weight']) ? (int)$hint['weight'] : null, 'never' => (bool)($hint['never'] ?? false),
                'place' => isset($hint['place']) ? (string)$hint['place'] : null, 'extra' => $extra];
        }
        $names = is_array($c['names'] ?? null) ? $c['names'] : [];
        return [
            'strategy' => is_string($c['strategy'] ?? null) ? $c['strategy'] : null,
            'aggression' => (float)($c['aggression'] ?? 1.0),
            'personalities' => $personalities,
            'values' => ['terrain' => array_map('intval', is_array($values['terrain'] ?? null) ? $values['terrain'] : []),
                'places' => array_map('intval', is_array($values['places'] ?? null) ? $values['places'] : [])],
            'orders' => $orders,
            'names' => ['players' => array_values(array_map('strval', is_array($names['players'] ?? null) ? $names['players'] : [])),
                'sides' => array_values(array_map('strval', is_array($names['sides'] ?? null) ? $names['sides'] : []))],
        ];
    }

    // ------------------------------------------------------------------ hooks

    public function startSide(SideSeat $seat, array $choices): SideStart
    {
        $sides = $this->sides();
        $start = $seat->start !== [] ? $seat->start : ($seat->key !== null ? ($sides['seats'][$seat->key]['start'] ?? []) : []);
        $units = [];
        foreach ($start as $place => $type) {
            $units[] = ['type' => $type, 'place' => (string)$place];
        }
        if ($units === []) {
            foreach ($sides['spawn'] as $type) {
                $units[] = ['type' => $type, 'place' => null];
            }
        }
        return new SideStart($units);
    }

    public function checkOrder(OrderDraft $order, BoardView $board): ?string
    {
        // an order a side gives as a whole is accepted as the engine checked it (its type, its place and its count), and so is an order given to
        // a unit whose type says where its place may be (`place` in `orders.extra`), but neither with values of its own, whose meaning only the
        // ruleset's class can know
        $declared = $order->isForSide() || ($this->unitOrders()[$order->type]['place'] ?? null) !== null;
        return $declared && $order->extra === [] ? null : 'bad_order';
    }

    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult
    {
        return SettleResult::none();
    }

    public function orderPlaces(BoardView $board, string $type): ?array
    {
        return null;
    }

    public function placeOwners(Board $board, array $sides): array
    {
        return [];
    }

    public function beaten(SideState $side, Board $board): bool
    {
        return false;
    }

    public function score(SideState $side): int
    {
        return $side->units * $this->scoring()['unit'];
    }

    public function roundEnd(array $sides, Board $board): ?RoundOutcome
    {
        return null;
    }
}

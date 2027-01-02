<?php

declare(strict_types=1);

namespace RealmForge\Traders\Rulesets;

use RealmForge\Core\MapSpec;
use RealmForge\Core\Random;
use RealmForge\Rulesets\ConfigFamilySections;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Traders\Universe;
use RealmForge\Traders\UniverseGenerator;
use RealmForge\Traders\Zone;

/**
 * A Traders ruleset that runs entirely from its config file. Most games need little more; one with rules of its own extends this class
 * (rulesets/<key>/src/<Class>.php, named by the manifest's "class") and overrides the hooks it needs.
 *
 * The config is checked by TradersRulesetSchema when the ruleset is built, so every accessor can trust what it reads and only has to
 * fill in the defaults. The default hook is the plain game: a random web of sectors with Concord Space, a free-port zone and a
 * conflict zone (UniverseGenerator).
 */
class ConfigTradersRuleset implements TradersRulesetInterface
{
    use ConfigFamilySections;

    /** The universe a section leaves unsaid: a thousand sectors in a disc of a thousand light-years. */
    public const DEFAULT_SECTORS = 1000;
    public const DEFAULT_RADIUS = 1000;
    public const DEFAULT_MAX_LINKS = 10;
    public const DEFAULT_EXTRA_LINKS = ['min' => 2, 'max' => 5];
    public const DEFAULT_SECTOR_NAME = 'Sector {n}';
    /** A sized zone, when the `zones` section leaves it unsaid: 8 percent of the sectors, and at least 3. */
    public const DEFAULT_ZONE = ['percent' => 8, 'min' => 3];
    /** Turns: 2 every 2 minutes up to 2,500, while the captain has played in the last 30 days, with a warning from 90 percent of the cap. */
    public const DEFAULT_TURNS = ['per_tick' => 2, 'tick_minutes' => 2, 'cap' => 2500, 'active_days' => 30, 'warn_percent' => 90];
    /** A new ship: 150 turns, and one turn for each jump. */
    public const DEFAULT_SHIP = ['start_turns' => 150, 'turn_multiplier' => 1];
    /** Travel: courses of up to 20 jumps; free flight and the long-range scan are off, and the scan costs a turn, reaches 2 jumps and lists 150 sectors. */
    public const DEFAULT_MAX_JUMPS = 20;
    public const DEFAULT_FREE_FLIGHT = ['enabled' => false, 'speed' => 12, 'cost_multiplier' => 1];
    public const DEFAULT_LONG_SCAN = ['enabled' => false, 'cost' => 1, 'reach' => 2, 'limit' => 150];

    /** @var array<string,mixed> */
    protected readonly array $config;

    /** @throws InvalidRulesetException when the config is not a whole, sound Traders game */
    public function __construct(array $config)
    {
        $problems = (new TradersRulesetSchema())->validate($config);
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
        return 'traders';
    }

    // ------------------------------------------------------------------ data

    public function universe(): array
    {
        $u = $this->config['universe'];
        $extra = $u['extra_links'] ?? [];
        return ['sectors' => (int)($u['sectors'] ?? self::DEFAULT_SECTORS), 'radius' => (int)($u['radius'] ?? self::DEFAULT_RADIUS),
            'layout' => (string)($u['layout'] ?? 'web'),
            'extra_links' => ['min' => (int)($extra['min'] ?? self::DEFAULT_EXTRA_LINKS['min']), 'max' => (int)($extra['max'] ?? self::DEFAULT_EXTRA_LINKS['max'])],
            'max_links' => (int)($u['max_links'] ?? self::DEFAULT_MAX_LINKS), 'name' => (string)($u['name'] ?? self::DEFAULT_SECTOR_NAME)];
    }

    public function zones(): array
    {
        $z = is_array($this->config['zones'] ?? null) ? $this->config['zones'] : [];
        $sized = static fn(string $key): array => ['percent' => $z[$key]['percent'] ?? self::DEFAULT_ZONE['percent'],
            'min' => (int)($z[$key]['min'] ?? self::DEFAULT_ZONE['min'])];
        $colors = [];
        foreach (Zone::cases() as $zone) {
            $colors[$zone->value] = strtolower((string)($z['colors'][$zone->value] ?? $zone->color()));
        }
        return ['free_port' => $sized('free_port'), 'conflict' => $sized('conflict'), 'colors' => $colors];
    }

    public function turns(): array
    {
        $t = is_array($this->config['turns'] ?? null) ? $this->config['turns'] : [];
        $out = [];
        foreach (self::DEFAULT_TURNS as $key => $default) {
            $out[$key] = (int)($t[$key] ?? $default);
        }
        return $out;
    }

    public function ship(): array
    {
        $s = is_array($this->config['ship'] ?? null) ? $this->config['ship'] : [];
        return ['start_turns' => (int)($s['start_turns'] ?? self::DEFAULT_SHIP['start_turns']),
            'turn_multiplier' => $s['turn_multiplier'] ?? self::DEFAULT_SHIP['turn_multiplier']];
    }

    public function travel(): array
    {
        $t = is_array($this->config['travel'] ?? null) ? $this->config['travel'] : [];
        $flight = ($t['free_flight'] ?? []) + self::DEFAULT_FREE_FLIGHT;
        $scan = ($t['long_range_scan'] ?? []) + self::DEFAULT_LONG_SCAN;
        return ['max_jumps' => (int)($t['max_jumps'] ?? self::DEFAULT_MAX_JUMPS),
            'free_flight' => ['enabled' => (bool)$flight['enabled'], 'speed' => $flight['speed'], 'cost_multiplier' => $flight['cost_multiplier']],
            'long_range_scan' => ['enabled' => (bool)$scan['enabled'], 'cost' => (int)$scan['cost'], 'reach' => (int)$scan['reach'],
                'limit' => (int)$scan['limit']],
            'fog' => (string)($t['fog'] ?? 'none')];
    }

    public function map(): array
    {
        $terrain = [];
        foreach ($this->zones()['colors'] as $zone => $color) {
            $terrain[$zone] = ['weight' => 1, 'color' => $color, 'start' => true];
        }
        $universe = $this->universe();
        // every ship starts in sector 1, which is the first map place; a fog of `explored` shows a captain only the sector it is in and what it has seen
        $section = ['kind' => 'graph', 'count' => $universe['sectors'], 'terrain' => $terrain, 'name' => $universe['name'],
            'start' => ['mode' => 'random', 'per_place' => MapSpec::MAX_WEIGHT]];
        if ($this->travel()['fog'] === 'explored') {
            $section['rules'] = ['fog' => ['mode' => 'explored', 'radius' => 0]];
        }
        $map = MapSpec::normalize($section, MapSpec::MAX_PLACES_LARGE);
        return $map ?? throw new \LogicException('The universe section passed the schema, so its map must be whole');
    }

    // ------------------------------------------------------------------ hooks

    public function makeUniverse(Random $random): Universe
    {
        $zones = $this->zones();
        return UniverseGenerator::web($this->universe(), ['free_port' => $zones['free_port'], 'conflict' => $zones['conflict']], $random);
    }
}

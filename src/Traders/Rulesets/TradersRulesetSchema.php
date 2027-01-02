<?php

declare(strict_types=1);

namespace RealmForge\Traders\Rulesets;

use RealmForge\Core\MapSpec;
use RealmForge\Rulesets\FamilySchemaChecks;
use RealmForge\Traders\TradersFamily;
use RealmForge\Traders\UniverseGenerator;
use RealmForge\Traders\Zone;

/**
 * The shape of a Traders ruleset's config (rulesets/<key>/config.php), and the checks that catch a bad file before a game runs on it
 * (docs/TRADERS_PLAN.md, docs/RULESETS.md#traders-rulesets). validate() returns a list of problems, each naming the config path
 * ("universe.sectors must be ..."), so a mistake in a balance change shows up as one clear line rather than a universe that cannot be
 * built; an empty list means the file is good.
 *
 * This is phase 2: the `universe` and `zones` sections are checked in full, and so are the numbers they must agree on (the most links a
 * sector may have against the extra links it is given, the zones against the size of the universe), and so are the `turns`, `ship` and
 * `travel` sections (a new ship may not start with more turns than the cap). The core's page
 * sections (`navigation`, `layout`, `theme`, `themes`, `images`, `messages`, `modules`, `round`) are checked for their shape only for now,
 * and so are the `paths`, until the family has more pages to check them against. The core's `map` is no setting here: the universe makes it.
 */
final class TradersRulesetSchema
{
    use FamilySchemaChecks;

    /** The top-level settings a config may have. */
    public const SECTIONS = ['key', 'name', 'tagline', 'family', 'version', 'class', 'universe', 'zones', 'round', 'messages', 'navigation',
        'paths', 'layout', 'theme', 'themes', 'default_theme', 'images', 'modules', 'turns', 'ship', 'travel'];

    /** The sections that make it a game and not only an identity. */
    public const GAME_SECTIONS = ['universe', 'zones'];

    /** The layouts of a universe that are built: the others (rings, gauntlet, dead end) come with the round modes. */
    public const LAYOUTS = ['web'];

    /** How much of the galaxy map a captain sees: all of it, or what its ship has explored. */
    public const FOGS = ['none', 'explored'];

    public const MIN_SECTORS = 10;
    private const MAX_RADIUS = 10000;
    private const MAX_EXTRA_LINKS = 8;
    private const MAX_LINK_LIMIT = 20;
    private const MAX_ZONE_PERCENT = 30;
    /** The two sized zones together may take this share of the sectors at most, so Concord Space and open space have room. */
    private const MAX_ZONED_PERCENT = 60;

    /** @return list<string> every problem in a whole ruleset; empty when it is playable */
    public function validate(array $c): array
    {
        $this->startChecks($c, 'a Traders');
        $universe = $this->checkUniverse($c['universe'] ?? null);
        $this->checkZones($c['zones'] ?? null, $universe['sectors']);
        $cap = $this->checkTurns($c['turns'] ?? null);
        $this->checkShip($c['ship'] ?? null, $cap);
        $this->checkTravel($c['travel'] ?? null);
        $this->checkCore($c);
        return $this->errors;
    }

    // ------------------------------------------------------------------ identity

    private function checkIdentity(array $c): void
    {
        $this->checkIdentityFields($c);
        $this->checkFamily($c, TradersFamily::KEY, 'Traders');
    }

    // ------------------------------------------------------------------ the universe

    /**
     * The `universe` section. Returns the numbers the zones are checked against: the sectors the universe has.
     * @return array{sectors:int}
     */
    private function checkUniverse(mixed $u): array
    {
        $sectors = ConfigTradersRuleset::DEFAULT_SECTORS;
        if (!$this->settings($u, 'universe', ['sectors', 'radius', 'layout', 'extra_links', 'max_links', 'name'], true)) {
            return ['sectors' => $sectors];
        }
        $this->int($u, 'sectors', 'universe', self::MIN_SECTORS, false, MapSpec::MAX_PLACES_LARGE);
        $this->int($u, 'radius', 'universe', 10, false, self::MAX_RADIUS);
        if (is_int($u['sectors'] ?? null) && $u['sectors'] >= self::MIN_SECTORS && $u['sectors'] <= MapSpec::MAX_PLACES_LARGE) {
            $sectors = $u['sectors'];
        }
        if (array_key_exists('layout', $u) && !in_array($u['layout'], self::LAYOUTS, true)) {
            $this->error('universe.layout', 'must be ' . implode(' or ', self::LAYOUTS) . ' (the only layout built so far; the others come with the round modes)');
        }
        $extra = $this->checkExtraLinks($u['extra_links'] ?? null, $sectors);
        $this->int($u, 'max_links', 'universe', 3, false, self::MAX_LINK_LIMIT);
        $limit = $u['max_links'] ?? ConfigTradersRuleset::DEFAULT_MAX_LINKS;
        if (is_int($limit) && $extra !== null && $extra + 2 > $limit) {
            $this->error('universe.max_links', "must be at least $extra + 2, the most extra links a sector gets and the two the chain gives every sector");
        }
        if (array_key_exists('name', $u)) {
            $this->checkSectorName($u['name']);
        }
        return ['sectors' => $sectors];
    }

    /** The `extra_links` setting; returns its `max` (or the default's) when it is a number, so the link limit can be checked against it. */
    private function checkExtraLinks(mixed $extra, int $sectors): ?int
    {
        $max = ConfigTradersRuleset::DEFAULT_EXTRA_LINKS['max'];
        if ($extra === null) {
            return $max;
        }
        if (!$this->settings($extra, 'universe.extra_links', ['min', 'max'], true)) {
            return null;
        }
        $this->int($extra, 'min', 'universe.extra_links', 0, false, self::MAX_EXTRA_LINKS);
        $this->int($extra, 'max', 'universe.extra_links', 0, false, self::MAX_EXTRA_LINKS);
        $min = $extra['min'] ?? ConfigTradersRuleset::DEFAULT_EXTRA_LINKS['min'];
        $max = $extra['max'] ?? ConfigTradersRuleset::DEFAULT_EXTRA_LINKS['max'];
        if (!is_int($min) || !is_int($max)) {
            return null;
        }
        if ($min > $max) {
            $this->error('universe.extra_links.min', 'must not be more than max');
        }
        if ($max + 3 > $sectors) {
            $this->error('universe.extra_links.max', 'leaves no sector to link to in a universe of ' . $sectors . ' sectors');
        }
        return $max;
    }

    /** The sector's name: text with its number in it ({n}), within what the core's map allows of a place's name. */
    private function checkSectorName(mixed $name): void
    {
        if (!is_string($name) || !str_contains($name, '{n}')) {
            $this->error('universe.name', 'must be text with the sector\'s number in it, such as "Sector {n}"');
            return;
        }
        foreach (MapSpec::problems(['kind' => 'graph', 'count' => 2, 'name' => $name]) as [$path, $message]) {
            if ($path === 'map.name') {
                $this->error('universe.name', $message);
            }
        }
    }

    // ------------------------------------------------------------------ the zones

    /** The `zones` section, when there is one. */
    private function checkZones(mixed $zones, int $sectors): void
    {
        if ($zones === null) {
            return;
        }
        if (!$this->settings($zones, 'zones', [...Zone::SIZED, 'colors'], false)) {
            return;
        }
        $taken = 0;
        foreach (Zone::SIZED as $key) {
            if (!array_key_exists($key, $zones)) {
                $taken += UniverseGenerator::zoneSize($sectors, ConfigTradersRuleset::DEFAULT_ZONE);
                continue;
            }
            $size = $this->checkSizedZone($zones[$key], "zones.$key", $sectors);
            $taken += $size ?? 0;
        }
        if ($taken * 100 > $sectors * self::MAX_ZONED_PERCENT) {
            $this->error('zones', "take $taken of the $sectors sectors; the free-port and conflict zones together may have at most " . self::MAX_ZONED_PERCENT . ' percent of them');
        }
        if (array_key_exists('colors', $zones)) {
            $this->checkColors($zones['colors']);
        }
    }

    /** One sized zone: its share and its least size. Returns how many sectors it takes when both are good. */
    private function checkSizedZone(mixed $zone, string $path, int $sectors): ?int
    {
        if (!$this->settings($zone, $path, ['percent', 'min'], true)) {
            return null;
        }
        $percent = $zone['percent'] ?? ConfigTradersRuleset::DEFAULT_ZONE['percent'];
        if (!(is_int($percent) || is_float($percent)) || $percent < 0 || $percent > self::MAX_ZONE_PERCENT) {
            $this->error("$path.percent", 'must be a number from 0 to ' . self::MAX_ZONE_PERCENT . ' (the share of the sectors the zone takes)');
            $percent = null;
        }
        $this->int($zone, 'min', $path, 0, false, 200);
        $min = $zone['min'] ?? ConfigTradersRuleset::DEFAULT_ZONE['min'];
        return $percent === null || !is_int($min) ? null : UniverseGenerator::zoneSize($sectors, ['percent' => $percent, 'min' => $min]);
    }

    private function checkColors(mixed $colors): void
    {
        if (!$this->settings($colors, 'zones.colors', Zone::keys(), true)) {
            return;
        }
        foreach ($colors as $zone => $color) {
            if (!is_string($color) || preg_match('/^#[0-9a-fA-F]{6}$/', $color) !== 1) {
                $this->error("zones.colors.$zone", 'must be a colour such as #4d9b6e');
            }
        }
    }

    // ------------------------------------------------------------------ turns, the ship and travel

    /** The `turns` section, when there is one. Returns the cap, which the ship's starting turns are checked against. */
    private function checkTurns(mixed $turns): int
    {
        $cap = ConfigTradersRuleset::DEFAULT_TURNS['cap'];
        if (!$this->settings($turns, 'turns', array_keys(ConfigTradersRuleset::DEFAULT_TURNS), false)) {
            return $cap;
        }
        $this->int($turns, 'per_tick', 'turns', 1, false, 1000);
        $this->int($turns, 'tick_minutes', 'turns', 1, false, 1440);
        $this->int($turns, 'cap', 'turns', 1, false, 100000);
        $this->int($turns, 'active_days', 'turns', 1, false, 365);
        $this->int($turns, 'warn_percent', 'turns', 1, false, 100);
        return is_int($turns['cap'] ?? null) && $turns['cap'] >= 1 && $turns['cap'] <= 100000 ? $turns['cap'] : $cap;
    }

    /** The `ship` section: the turns a new ship starts with (at most the cap) and what a jump costs it. */
    private function checkShip(mixed $ship, int $cap): void
    {
        if (!$this->settings($ship, 'ship', array_keys(ConfigTradersRuleset::DEFAULT_SHIP), false)) {
            return;
        }
        $this->int($ship, 'start_turns', 'ship', 0, false, $cap);
        if (array_key_exists('turn_multiplier', $ship)) {
            $this->hundredths($ship['turn_multiplier'], 'ship.turn_multiplier', 0.01, 10.0, 'the turns one jump costs: 1 is a turn a jump, 0.5 a turn for every two');
        }
    }

    /** The `travel` section: the plotter's reach, free flight, the long-range scan and the fog of the galaxy map. */
    private function checkTravel(mixed $travel): void
    {
        if (!$this->settings($travel, 'travel', ['max_jumps', 'free_flight', 'long_range_scan', 'fog'], false)) {
            return;
        }
        $this->int($travel, 'max_jumps', 'travel', 1, false, 100);
        if (array_key_exists('fog', $travel) && !in_array($travel['fog'], self::FOGS, true)) {
            $this->error('travel.fog', 'must be ' . implode(' or ', self::FOGS));
        }
        if ($this->settings($travel['free_flight'] ?? null, 'travel.free_flight', array_keys(ConfigTradersRuleset::DEFAULT_FREE_FLIGHT), false)) {
            $flight = $travel['free_flight'];
            $this->flag($flight, 'travel.free_flight.enabled');
            $this->hundredths($flight['speed'] ?? 1, 'travel.free_flight.speed', 0.1, 10000.0, 'light-years a turn');
            $this->hundredths($flight['cost_multiplier'] ?? 1, 'travel.free_flight.cost_multiplier', 0.1, 100.0, 'what the cost of a flight is multiplied by');
        }
        if ($this->settings($travel['long_range_scan'] ?? null, 'travel.long_range_scan', array_keys(ConfigTradersRuleset::DEFAULT_LONG_SCAN), false)) {
            $scan = $travel['long_range_scan'];
            $this->flag($scan, 'travel.long_range_scan.enabled');
            $this->int($scan, 'cost', 'travel.long_range_scan', 0, false, 10);
            $this->int($scan, 'reach', 'travel.long_range_scan', 1, false, 6);
            $this->int($scan, 'limit', 'travel.long_range_scan', 1, false, 500);
        }
    }

    /** A switch that is given must be true or false. @param array<mixed> $section */
    private function flag(array $section, string $path): void
    {
        if (array_key_exists('enabled', $section) && !is_bool($section['enabled'])) {
            $this->error($path, 'must be true or false');
        }
    }

    /** A number of at most two decimals (the game keeps hundredths) from $min to $max. */
    private function hundredths(mixed $value, string $path, float $min, float $max, string $what): void
    {
        $ok = (is_int($value) || is_float($value)) && $value >= $min && $value <= $max && abs($value * 100 - round($value * 100)) < 1e-6;
        if (!$ok) {
            $this->error($path, "must be a number from $min to $max with at most two decimals ($what)");
        }
    }
}

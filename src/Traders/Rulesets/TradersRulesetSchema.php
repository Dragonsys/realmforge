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
 * This is part 1 of phase 2: the `universe` and `zones` sections are checked in full, and so are the numbers they must agree on (the
 * most links a sector may have against the extra links it is given, the zones against the size of the universe). The core's page
 * sections (`navigation`, `layout`, `theme`, `themes`, `images`, `messages`, `modules`, `round`) are checked for their shape only for now,
 * and so are the `paths`, until the family has more pages to check them against. The core's `map` is no setting here: the universe makes it.
 */
final class TradersRulesetSchema
{
    use FamilySchemaChecks;

    /** The top-level settings a config may have. */
    public const SECTIONS = ['key', 'name', 'tagline', 'family', 'version', 'class', 'universe', 'zones', 'round', 'messages', 'navigation',
        'paths', 'layout', 'theme', 'themes', 'default_theme', 'images', 'modules'];

    /** The sections that make it a game and not only an identity. */
    public const GAME_SECTIONS = ['universe', 'zones'];

    /** The layouts of a universe that are built: the others (rings, gauntlet, dead end) come with the round modes. */
    public const LAYOUTS = ['web'];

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

    // ------------------------------------------------------------------ the core's sections

    /** The core's page sections: their shape only (see the class comment). */
    private function checkCore(array $c): void
    {
        $this->checkCoreShape($c);
        $paths = $c['paths'] ?? null;
        if ($paths !== null && (!is_array($paths) || ($paths !== [] && array_is_list($paths)))) {
            $this->error('paths', 'must be a list of engine path => path');
        } elseif (is_array($paths)) {
            foreach ($paths as $from => $to) {
                if (!is_string($to) || $to === '') {
                    $this->error("paths.$from", 'must be the ruleset\'s own path for the page');
                }
            }
        }
    }
}

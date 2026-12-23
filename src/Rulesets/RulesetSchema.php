<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\ComputerSettings;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Images;
use RealmForge\Core\MapSpec;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\Navigation;
use RealmForge\Core\Modules;
use RealmForge\Core\RoundNames;
use RealmForge\Core\RulesetAssets;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Sections;
use RealmForge\Core\Themes;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\DayClock;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\EmpirePaths;
use RealmForge\Engine\EmpireService;
use RealmForge\Shared\Features;

/**
 * The shape of a ruleset's config (rulesets/<key>/config.php), and the checks that catch a bad file before a game runs on it.
 * docs/RULESETS.md#the-config-file documents every section; this class is the authority.
 *
 * validate() returns a list of problems, each naming the config path ("units.knight.cost.gems"), so a mistake in a
 * balance change shows up as one clear line rather than a broken round. An empty list means the file is good.
 *
 * Two levels: identity() checks only what the installer shows (key, name, tagline, turn model), which is all a
 * ruleset holds before its build phase; validate() checks the whole game.
 */
final class RulesetSchema
{
    /** The engine columns of the rankings table a ruleset may hide with `rankings.hide`. */
    public const RANKING_HIDE = ['land', 'population', 'networth', 'title_points'];

    /** Keys inside a section: short lowercase words. */
    public const ITEM_KEY = '/^[a-z][a-z0-9_]{0,31}$/';

    /** Modifier names: multipliers that races, buildings and actions apply. */
    public const MODIFIERS = ['income', 'food_consumption', 'growth', 'housing', 'attack', 'defence', 'covert', 'magic',
        'build_cost', 'unit_cost', 'explore', 'wage', 'covert_defence', 'magic_defence', 'exposure'];

    /**
     * Prefixed modifiers: production.<resource or unit>, upkeep.<resource>, decay.<resource> (its decay rate),
     * price.<resource> (what the empire pays for it on the world market), attack.<unit> and defence.<unit> (one unit's
     * strength), against.<attack type> (the defence against that attack type), and covert.<op group> and
     * magic.<op group> (the caster's strength with the ops of one group, a spell book).
     */
    public const MODIFIER_PREFIXES = ['production', 'upkeep', 'decay', 'price', 'attack', 'defence', 'against', 'covert', 'magic'];

    /** How a battle on fronts is won: most fronts, or all of them. */
    public const FRONT_WINS = ['most', 'all'];

    /** Modifiers that may be 0 (no wages, no decay); every other multiplier must be above 0. */
    public const MAY_BE_ZERO = ['wage', 'decay'];

    /** What a ruleset action may ask for: a target empire, an item from its list, an amount. */
    public const ACTION_PARAMS = ['target', 'item', 'amount'];

    /** Bonuses: a modifier named + and a short key adds rather than multiplies (+attacks, +ops, +turns, +books...). */
    public const BONUS = '/^\+[a-z][a-z0-9_]{0,31}$/';

    /** Bonuses the engine reads itself; a ruleset may name others for its own rules. */
    public const ENGINE_BONUSES = ['+attacks', '+ops', '+turns', '+books'];

    public const UNIT_ROLES = ['military', 'agent', 'mage'];
    public const ATTACK_TAKES = ['land', 'people', 'resources', 'buildings', 'none'];
    public const OP_FAMILIES = ['covert', 'magic'];
    /** What an order does when it arrives. */
    public const ORDER_EFFECTS = ['explore'];
    /** What a covert op or spell does when it succeeds. */
    public const OP_EFFECTS = ['reveal', 'steal', 'destroy', 'modifier', 'grant', 'dispel', 'meter', 'unrest'];
    /** What a destroy op destroys. */
    public const DESTROYS = ['units', 'buildings', 'resources', 'workers', 'population'];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> unit keys, for attack.<unit> and defence.<unit> */
    private array $unitKeys = [];

    /** @var list<string> attack type keys, for against.<type> */
    private array $attackTypeKeys = [];

    /** @var list<string> resources marked `safe`, which no op may steal */
    private array $safeKeys = [];

    /** @var list<string> op group keys, for covert.<group> and magic.<group> */
    private array $opGroupKeys = [];

    /** @var ?int the most turns an empire can hold (DailyTurns), above which a cost could never be paid */
    private ?int $turnCap = null;

    /** @return list<string> problems with the identity part, which every ruleset file must have */
    public function identity(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        return $this->errors;
    }

    /** @return list<string> every problem in a full ruleset; empty when the ruleset is playable */
    public function validate(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        $model = TurnModel::tryFrom((string)($c['turn_model'] ?? ''));
        $this->turnCap = null;
        if ($model !== null) {
            $this->checkPace($c['pace'] ?? null, $model, $c);
            $cap = is_array($c['pace'] ?? null) ? ($c['pace']['max_turns'] ?? null) : null;
            $this->turnCap = $model === TurnModel::DailyTurns && is_int($cap) ? $cap : null;
        }

        $resources = $this->section($c, 'resources', true);
        $units = $this->section($c, 'units', false);
        $buildings = $this->section($c, 'buildings', false);
        $races = $this->section($c, 'races', false);
        $jobs = $this->section($c, 'jobs', false);
        $actions = $this->section($c, 'actions', false);
        // land, units and buildings may be left out: a ruleset such as cornerkings or seventh has none
        $land = $c['land'] ?? [];
        if (!is_array($land)) {
            $this->error('land', 'must be a list of settings');
            $land = [];
        }
        $landTypes = $this->section($land, 'types', false, 'land.');

        $resKeys = array_keys($resources);
        $unitKeys = array_keys($units);
        $buildingKeys = array_keys($buildings);
        $raceKeys = array_keys($races);
        $landKeys = array_keys($landTypes);
        $producible = array_merge($resKeys, $unitKeys);
        $this->unitKeys = array_map('strval', $unitKeys);
        $this->attackTypeKeys = array_map('strval', array_keys(is_array($c['attack_types'] ?? null) ? $c['attack_types'] : []));
        $opGroups = $c['op_groups'] ?? null;
        $this->opGroupKeys = is_array($opGroups) && is_array($opGroups['groups'] ?? null) ? array_map('strval', array_keys($opGroups['groups'])) : [];

        $this->checkResources($resources);
        // population and unrest may be left out: a ruleset such as cornerkings has no people and no unrest
        if (array_key_exists('population', $c)) {
            $this->checkPopulation($c['population']);
        }
        $meters = $this->section($c, 'meters', false);
        $this->checkMeters($meters);
        $meterKeys = array_keys($meters);
        $settings = $this->checkEmpireSettings($c['empire_settings'] ?? null, $producible, $resKeys);

        foreach ($landTypes as $k => $t) {
            $p = "land.types.$k";
            $this->int($t, 'start', $p, 0);
            $this->amounts($t['produces'] ?? [], "$p.produces", $producible);
            $this->number($t, 'housing', $p, 0, null, false);
            $this->amounts($t['upkeep'] ?? [], "$p.upkeep", $resKeys);
            $this->bool($t, 'release', $p);
            $this->bool($t, 'settle', $p);
            $this->mix($t, $p, $settings);
        }
        if (array_key_exists('market', $land)) {
            $this->checkLandMarket($land['market']);
        }

        foreach ($buildings as $k => $b) {
            $p = "buildings.$k";
            $this->amounts($b['cost'] ?? null, "$p.cost", $resKeys);
            $this->keyList($b['requires'] ?? [], "$p.requires", $buildingKeys, $k);
            $this->keyList($b['excludes'] ?? [], "$p.excludes", $buildingKeys, $k);
            $this->keyList($b['races'] ?? [], "$p.races", $raceKeys);
            $this->modifiers($b['modifiers'] ?? [], "$p.modifiers", $producible, $resKeys);
            $this->number($b, 'housing', $p, 0, null, false);
            $this->int($b, 'start', $p, 0, false);
            $this->int($b, 'max', $p, 1, false);
            $this->amounts($b['produces'] ?? [], "$p.produces", $producible);
            $this->amounts($b['upkeep'] ?? [], "$p.upkeep", $resKeys);
            $this->bool($b, 'per_building', $p);
            $this->mix($b, $p, $settings);
            $this->int($b, 'build_turns', $p, 0, false);
            $this->int($b, 'acres', $p, 0, false);
            $this->number($b, 'refund', $p, 0, 1, false);
            if (array_key_exists('land', $b) && !in_array($b['land'], $landKeys, true)) {
                $this->error("$p.land", 'must be one of the land types');
            }
        }
        $this->checkConstruction($c['construction'] ?? null);

        foreach ($units as $k => $u) {
            $p = "units.$k";
            $this->amounts($u['cost'] ?? null, "$p.cost", $resKeys);
            $this->amounts($u['upkeep'] ?? [], "$p.upkeep", $resKeys);
            $this->number($u, 'food', $p, 0, null, false);
            $this->number($u, 'attack', $p, 0);
            $this->number($u, 'defence', $p, 0);
            $this->number($u, 'sell', $p, 0, 1, false);
            $this->int($u, 'start', $p, 0, false);
            $this->bool($u, 'buyable', $p);
            $this->bool($u, 'lends', $p);
            $this->bool($u, 'trade', $p);
            $this->int($u, 'max', $p, 1, false);
            if (isset($u['role']) && !in_array($u['role'], self::UNIT_ROLES, true)) {
                $this->error("$p.role", 'must be one of ' . implode(', ', self::UNIT_ROLES));
            }
            $this->keyList($u['races'] ?? [], "$p.races", $raceKeys);
            $this->multipliers($u['vs'] ?? [], "$p.vs", $unitKeys);
            $this->number($u, 'loss_weight', $p, 0, null, false);
            $this->keyList($u['hits'] ?? [], "$p.hits", $unitKeys);
            $this->int($u, 'first_strike', $p, 0, false, 10);
            if (array_key_exists('escort', $u)) {
                $e = $u['escort'];
                if (!is_array($e) || !in_array($e['unit'] ?? null, $unitKeys, true) || $e['unit'] === $k
                    || !is_int($e['per'] ?? null) || $e['per'] < 1) {
                    $this->error("$p.escort", 'must name another unit and how many each one carries (per, at least 1)');
                }
            }
        }

        foreach ($jobs as $k => $j) {
            $this->amounts($j['produces'] ?? null, "jobs.$k.produces", $producible);
            $this->amounts($j['wage'] ?? [], "jobs.$k.wage", $resKeys);
            $this->mix($j, "jobs.$k", $settings);
            $this->int($j, 'start', "jobs.$k", 0, false);
            if (array_key_exists('skill', $j)) {
                $this->checkSkill($j['skill'], "jobs.$k.skill");
            }
        }

        foreach ($races as $k => $r) {
            $this->modifiers($r['modifiers'] ?? [], "races.$k.modifiers", $producible, $resKeys);
            $this->keyList($r['units'] ?? [], "races.$k.units", $unitKeys);
            $this->keyList($r['buildings'] ?? [], "races.$k.buildings", $buildingKeys);
        }

        foreach ($actions as $k => $a) {
            $p = "actions.$k";
            $this->int($a, 'turns', $p, 1);
            $this->turnCap($a['turns'] ?? null, "$p.turns");
            $this->modifiers($a['boost'] ?? [], "$p.boost", $producible, $resKeys);
            $this->amounts($a['cost'] ?? [], "$p.cost", $resKeys);
            $this->changes($a['meters'] ?? [], "$p.meters", $meterKeys);
            $this->timedEffects($a['effects'] ?? [], "$p.effects", $producible, $resKeys);
            if (isset($a['explore'])) {
                $this->int($a, 'explore', $p, 1);
                if (!in_array($a['land_type'] ?? null, $landKeys, true)) {
                    $this->error("$p.land_type", 'must name the land type that exploring adds');
                }
            }
        }

        foreach ($this->section($c, 'orders', false) as $k => $o) {
            $p = "orders.$k";
            $this->int($o, 'travel_minutes', $p, 1);
            $this->int($o, 'turns', $p, 0, false);
            $this->turnCap($o['turns'] ?? null, "$p.turns");
            $this->unitChoice($o['units'] ?? null, "$p.units", $unitKeys);
            $this->number($o, 'loss', $p, 0, 1, false);
            if (!in_array($o['effect'] ?? null, self::ORDER_EFFECTS, true)) {
                $this->error("$p.effect", 'must be one of ' . implode(', ', self::ORDER_EFFECTS));
            } elseif ($o['effect'] === 'explore') {
                $this->number($o, 'acres_per_unit', $p, 0.0001);
                if (!in_array($o['land_type'] ?? null, $landKeys, true)) {
                    $this->error("$p.land_type", 'must name the land type the order claims');
                }
            }
        }
        $this->checkAutoplay($c['autoplay'] ?? null, array_keys($actions), $resKeys);
        // A WorldCalendar plan names an action, order, attack type or op by its key alone.
        $seen = [];
        foreach (['actions', 'orders', 'attack_types', 'ops'] as $name) {
            foreach (array_keys(is_array($c[$name] ?? null) ? $c[$name] : []) as $k) {
                if (isset($seen[$k])) {
                    $this->error("$name.$k", 'must not share its key with ' . $seen[$k]);
                }
                $seen[$k] ??= "$name.$k";
            }
        }
        $this->checkCombat($c['combat'] ?? null, count(is_array($c['unrest']['levels'] ?? null) ? $c['unrest']['levels'] : []));
        $this->checkGroup(is_array($c['combat'] ?? null) ? ($c['combat']['group'] ?? null) : null,
            is_array($c['attack_types'] ?? null) ? $c['attack_types'] : [], is_array($c['diplomacy'] ?? null) ? $c['diplomacy'] : []);

        foreach ($this->section($c, 'attack_types', false) as $k => $a) {
            $p = "attack_types.$k";
            $this->bool($a, 'battle', $p);
            if (($a['battle'] ?? true) !== false || isset($a['attackers']) || isset($a['defenders'])) {
                $this->unitChoice($a['attackers'] ?? null, "$p.attackers", $unitKeys);
                $this->unitChoice($a['defenders'] ?? null, "$p.defenders", $unitKeys);
            }
            $this->amounts($a['cost'] ?? [], "$p.cost", $resKeys);
            $this->amounts($a['consumes'] ?? [], "$p.consumes", $producible);
            $this->int($a, 'daily', $p, 1, false);
            if (array_key_exists('captured', $a) && ($a['captured'] !== 'unsettled' || ($a['takes'] ?? null) !== 'land')) {
                $this->error("$p.captured", 'must be unsettled, on an attack type that takes land');
            }
            foreach (['allies', 'counts', 'in_protection'] as $flag) {
                $this->bool($a, $flag, $p);
            }
            $this->number($a, 'retreat', $p, 0.01, 1, false);
            $this->number($a, 'bonus', $p, 0, null, false);
            if (($a['target'] ?? 'empires') === 'raiders') {
                $this->checkRaidType($a, $p, $c, $model);
            } elseif (!in_array($a['takes'] ?? null, self::ATTACK_TAKES, true)) {
                $this->error("$p.takes", 'must be one of ' . implode(', ', self::ATTACK_TAKES));
            }
            if (!in_array($a['target'] ?? 'empires', ['empires', 'raiders'], true)) {
                $this->error("$p.target", 'must be empires or raiders');
            }
            $this->number($a, 'share', $p, 0, 1);
            $this->turnCost($a, 'turns', $p, 0);
            $this->int($a, 'travel_minutes', $p, 0, false, 43200);
        }

        foreach ($this->section($c, 'ops', false) as $k => $o) {
            $p = "ops.$k";
            if (!in_array($o['family'] ?? null, self::OP_FAMILIES, true)) {
                $this->error("$p.family", 'must be covert or magic');
            }
            if (!in_array($o['agent'] ?? null, array_merge($unitKeys, array_keys($jobs)), true)) {
                $this->error("$p.agent", 'must name the unit or job that carries out the op');
            }
            $this->amounts($o['cost'] ?? [], "$p.cost", array_merge($resKeys, ['population']));
            $this->int($o, 'delay_minutes', $p, 1, false, 43200);
            $this->int($o, 'daily_per_target', $p, 1, false);
            $this->bool($o, 'in_protection', $p);
            $this->int($o, 'tier', $p, 1, false);
            if (array_key_exists('group', $o) && !in_array($o['group'], $this->opGroupKeys, true)) {
                $this->error("$p.group", 'must name a group in op_groups.groups');
            }
            $this->number($o, 'difficulty', $p, 0.01);
            if (!in_array($o['target'] ?? null, ['self', 'enemy', 'raiders'], true)) {
                $this->error("$p.target", 'must be self, enemy or raiders');
            } elseif ($o['target'] === 'raiders') {
                if (!isset($c['raiders'])) {
                    $this->error("$p.target", 'can be raiders only in a game with a raiders section');
                }
                if (($o['effect'] ?? null) !== 'reveal' || ($o['reveals'] ?? 'empire') !== 'empire') {
                    $this->error("$p.effect", 'must be reveal (of the camp) on an op that targets raiders');
                }
                if (isset($o['delay_minutes'])) {
                    $this->error("$p.delay_minutes", 'is not allowed on an op that targets raiders');
                }
                if ($model === TurnModel::WorldCalendar) {
                    $this->error("$p.target", 'can not be raiders in a WorldCalendar game yet');
                }
            }
            $this->turnCost($o, 'turns', $p, 0);
            $this->number($o, 'loss', $p, 0, 1, false);
            $this->number($o, 'exposure', $p, 0, 1, false);
            $this->int($o, 'daily', $p, 1, false);
            $this->number($o, 'repeat_cost', $p, 1, null, false);
            $this->checkOpEffect($o, $p, $resKeys, $unitKeys, $buildingKeys, $producible, array_keys($jobs), $meterKeys,
                isset($c['unrest']['levels']));
        }

        $treatyMilitary = array_map('strval', array_keys(array_filter($units,
            static fn(array $u): bool => ($u['role'] ?? 'military') === 'military')));
        $kinds = [];
        foreach (is_array($c['ruleset_actions'] ?? null) ? $c['ruleset_actions'] : [] as $a) {
            if (is_array($a) && is_string($a['kind'] ?? null)) {
                $kinds[] = $a['kind'];
            }
        }
        $treatyTypes = array_map('strval', array_keys(is_array($c['treaties'] ?? null) ? $c['treaties'] : []));
        foreach ($this->section($c, 'treaties', false) as $k => $t) {
            $p = "treaties.$k";
            $this->bool($t, 'blocks_defend', $p);
            $this->checkCustom($t['custom'] ?? null, "$p.custom");
            if (isset($t['requires']) && (!in_array($t['requires'], $treatyTypes, true) || $t['requires'] === (string)$k)) {
                $this->error("$p.requires", 'must be another treaty type');
            }
            $this->checkShares($t['shares'] ?? null, "$p.shares", $kinds);
            if (($t['limit'] ?? null) !== null) {
                $this->int($t, 'limit', $p, 0);
            }
            $this->int($t, 'binding_hours', $p, 0, false);
            foreach (['peace', 'aid'] as $flag) {
                if (array_key_exists($flag, $t) && !is_bool($t[$flag])) {
                    $this->error("$p.$flag", 'must be true or false');
                }
            }
            $this->modifiers($t['modifiers'] ?? [], "$p.modifiers", $producible, $resKeys);
            $this->checkDefend($t, $p, $treatyMilitary);
            $this->number($t, 'covert', $p, 0, 1, false);
            if (isset($t['tribute'])) {
                $this->error("$p.tribute", 'belongs under proposer or acceptor');
            }
            if (isset($t['group']) && !isset($c['treaty_groups'][$t['group']])) {
                $this->error("$p.group", 'must be a group in treaty_groups');
            }
            foreach (['proposer', 'acceptor'] as $role) {
                if (isset($t[$role])) {
                    $this->checkTreatySide($t[$role], "$p.$role", $producible, $resKeys, $treatyMilitary, $kinds);
                }
            }
        }
        foreach (is_array($c['treaty_groups'] ?? null) ? $c['treaty_groups'] : [] as $g => $limit) {
            if (!is_int($limit) || $limit < 0) {
                $this->error("treaty_groups.$g", 'must be a whole number from 0');
            }
        }
        if (isset($c['treaty_groups']) && !is_array($c['treaty_groups'])) {
            $this->error('treaty_groups', 'must be a list of group => limit');
        }
        $this->checkDiplomacy($c['diplomacy'] ?? null);
        $this->checkMessages($c['messages'] ?? null);
        $this->checkNavigation($c['navigation'] ?? null);
        $this->checkPaths($c['paths'] ?? null);
        $this->checkRankings($c['rankings'] ?? null);
        $this->checkLayout($c['layout'] ?? null);
        $this->checkThemes($c['theme'] ?? null, $c['themes'] ?? null, $c['default_theme'] ?? null);
        $this->checkMap($c['map'] ?? null, is_array($c['ops'] ?? null) ? array_map('strval', array_keys($c['ops'])) : []);
        $this->checkImages($c['images'] ?? null, [
            'races' => $raceKeys,
            'units' => $unitKeys,
            'buildings' => $buildingKeys,
            'land_types' => $landKeys,
            'ops' => is_array($c['ops'] ?? null) ? array_keys($c['ops']) : [],
            'attack_types' => $this->attackTypeKeys,
            'resources' => $resKeys,
        ] + (is_array($c['map'] ?? null) && MapSpec::normalize($c['map']) !== null
            ? ['terrain' => array_keys(MapSpec::normalize($c['map'])['terrain'])] : []));
        $this->checkProtection($c['protection'] ?? null);
        $this->checkManagement($c['management'] ?? null);
        $this->checkDefeat($c['defeat'] ?? null, $resKeys, $unitKeys, $buildingKeys);
        $this->checkRound($c['round'] ?? null, $resKeys, $unitKeys, $buildingKeys);
        foreach (['actions', 'attack_types', 'ops'] as $section) {
            foreach (is_array($c[$section] ?? null) ? $c[$section] : [] as $k => $def) {
                if (is_array($def) && array_key_exists('days', $def)) {
                    $this->int($def, 'days', "$section.$k", 1, true, 30);
                }
            }
        }
        $this->checkTradeRules($c['trade'] ?? null, $treatyTypes, array_map('strval', $unitKeys));
        $this->checkMarket($c['market'] ?? null, $resKeys, $c['resources'] ?? []);
        $this->checkTrade($c['trade'] ?? null);
        $this->checkHonours($c['honours'] ?? null, $resKeys, $unitKeys, $buildingKeys);
        // shared features (docs/REALMFORGE_PLAN.md#shared-features): each checks its own section
        foreach (Features::check(EmpireFamily::KEY, $c, array_map('strval', $resKeys)) as $problem) {
            [$path, $message] = explode(' ', $problem, 2) + [1 => ''];
            $this->error($path, $message);
        }
        $this->checkTitles($c['daily_titles'] ?? null, is_array($c['ranking_columns'] ?? null) ? array_keys($c['ranking_columns']) : [],
            $producible, $resKeys);
        $this->checkOffers($c['offers'] ?? null, $c, $producible, $resKeys);
        $this->checkEvents($c['events'] ?? null, is_array($c['ranking_columns'] ?? null) ? array_keys($c['ranking_columns']) : [], $producible, $resKeys);
        $this->checkModules($c['modules'] ?? null, array_map('strval', $resKeys), array_map('strval', $meterKeys),
            array_map('strval', array_keys(is_array($c['pools'] ?? null) ? $c['pools'] : [])), $producible);
        $this->checkDailyPrize($c['daily_prize'] ?? null, $resKeys, is_array($c['pools'] ?? null) ? $c['pools'] : []);
        $this->checkUpkeep($c['upkeep'] ?? null);
        $military = array_keys(array_filter($units, static fn(array $u): bool => ($u['role'] ?? 'military') === 'military'));
        $this->checkRaiders($c['raiders'] ?? null, $military, $resKeys, $landKeys,
            is_array($c['attack_types'] ?? null) ? $c['attack_types'] : []);
        $this->checkSharedTax($c['shared_tax'] ?? null, is_array($c['pools'] ?? null) ? $c['pools'] : [], $c);

        if (array_key_exists('unrest', $c)) {
            $this->checkUnrest($c['unrest'], $meterKeys);
        }
        $this->checkMilitary($c['military'] ?? null);
        $this->checkNightly($c['nightly'] ?? null);
        foreach ($this->section($c, 'ruleset_actions', false) as $k => $a) {
            $this->checkRulesetAction($a, "ruleset_actions.$k", $resKeys, $meterKeys, $producible, isset($c['nightly']['hour']));
            $this->checkConvert($a, "ruleset_actions.$k", array_map('strval', $landKeys));
        }
        $this->checkOpLimits($c['op_limits'] ?? null, array_keys($this->section($c, 'ops', false)));
        $ownActions = is_array($c['ruleset_actions'] ?? null) ? $c['ruleset_actions'] : [];
        $this->checkComputer($c['computer'] ?? null, array_map('strval', $buildingKeys), array_map('strval', $unitKeys),
            array_map('strval', array_keys($actions)), array_map('strval', array_keys($ownActions)),
            array_map('strval', array_keys(array_filter($ownActions, static fn(mixed $a): bool => is_array($a)
                && in_array('target', is_array($a['params'] ?? null) ? $a['params'] : [], true)))),
            is_array($c['empire_settings'] ?? null) ? $c['empire_settings'] : [],
            is_array($c['population']['tax_rate'] ?? null) ? $c['population']['tax_rate'] : null);
        $this->checkOpGroups($opGroups, $raceKeys);
        $this->checkScore($c['score'] ?? null, $resKeys, $unitKeys, $buildingKeys);
        $jobKeys = array_keys($jobs);
        $this->checkNetworth($c['networth'] ?? null, $landKeys, $resKeys, $unitKeys, $buildingKeys, $jobKeys);
        $this->checkRankingColumns($c['ranking_columns'] ?? null, ['resources' => $resKeys, 'land' => $landKeys,
            'units' => $unitKeys, 'buildings' => $buildingKeys, 'workers' => $jobKeys, 'meters' => $meterKeys]);
        $this->checkRoundModifiers($c['round_modifiers'] ?? null, $c, $producible, $resKeys);
        if (!isset($c['round_active'])) {
            // a config a round's modifiers were applied to was checked as the package gave it
            $this->checkRoundGoals($c['round_goals'] ?? null, $c, $resKeys, $unitKeys, $buildingKeys);
            $this->checkSeasons($c['seasons'] ?? null, $c);
        }
        return $this->errors;
    }

    // ---------------------------------------------------------------- sections

    private function checkIdentity(array $c): void
    {
        if (!is_string($c['key'] ?? null) || preg_match(Rulesets::KEY_PATTERN, $c['key']) !== 1) {
            $this->error('key', 'must be a short lowercase word');
        }
        foreach (['name', 'tagline'] as $field) {
            if (!is_string($c[$field] ?? null) || trim($c[$field]) === '') {
                $this->error($field, 'must be text');
            }
        }
        if (($c['family'] ?? Rulesets::DEFAULT_FAMILY) !== EmpireFamily::KEY) {
            $this->error('family', 'must be empire (this schema checks empire rulesets)');
        }
        if (TurnModel::tryFrom((string)($c['turn_model'] ?? '')) === null) {
            $this->error('turn_model', 'must be one of ' . implode(', ', array_column(TurnModel::cases(), 'value')));
        }
    }

    /** @param array<string,mixed> $c the whole config, for the sections a clock refers to */
    private function checkPace(mixed $pace, TurnModel $model, array $c = []): void
    {
        if (!is_array($pace)) {
            $this->error('pace', 'is missing');
            return;
        }
        foreach ($model->paceKeys() as $key => [$min, $max]) {
            $this->int($pace, $key, 'pace', $min, true, $max);
        }
        if ($model === TurnModel::DailyTurns && is_int($pace['max_turns'] ?? null) && is_int($pace['turns_per_day'] ?? null)
            && $pace['max_turns'] < $pace['turns_per_day']) {
            $this->error('pace.max_turns', 'must be at least turns_per_day');
        }
        if ($model === TurnModel::ContinuousWithActions && is_int($pace['tick_minutes'] ?? null) && is_int($pace['turn_minutes'] ?? null)
            && $pace['tick_minutes'] > $pace['turn_minutes']) {
            $this->error('pace.tick_minutes', 'must be at most turn_minutes');
        }
        if (array_key_exists('clock', $pace)) {
            if ($model !== TurnModel::DailyTurns) {
                $this->error('pace.clock', 'is for the DailyTurns turn model only');
            } else {
                $this->checkClock($pace['clock'], $pace, $c);
            }
        }
    }

    /**
     * The daily clock (DailyTurns only): `refill_hour` (0-23, UTC), `bank` (false: turns left at the refill are lost,
     * so max_turns must equal turns_per_day), `tick` (false: spending runs no economy tick, which needs nightly.hour,
     * and leaves no focus actions), `unit` (turns or minutes) and `shows_from` (minutes after midnight, with minutes).
     * @param array<string,mixed> $pace @param array<string,mixed> $c
     */
    private function checkClock(mixed $clock, array $pace, array $c): void
    {
        if (!is_array($clock) || ($clock !== [] && array_is_list($clock))) {
            $this->error('pace.clock', 'must be a list of settings');
            return;
        }
        foreach (array_diff(array_keys($clock), DayClock::KEYS) as $k) {
            $this->error("pace.clock.$k", 'is not one of ' . implode(', ', DayClock::KEYS));
        }
        $this->int($clock, 'refill_hour', 'pace.clock', 0, false, 23);
        $this->bool($clock, 'bank', 'pace.clock');
        $this->bool($clock, 'tick', 'pace.clock');
        if (array_key_exists('unit', $clock) && !in_array($clock['unit'], DayClock::UNITS, true)) {
            $this->error('pace.clock.unit', 'must be one of ' . implode(', ', DayClock::UNITS));
        }
        $this->int($clock, 'shows_from', 'pace.clock', 0, false, 1439);
        if (array_key_exists('shows_from', $clock) && ($clock['unit'] ?? 'turns') !== 'minutes') {
            $this->error('pace.clock.shows_from', 'needs unit minutes: the story time moves by the minutes used');
        }
        if (($clock['bank'] ?? true) === false && is_int($pace['max_turns'] ?? null) && $pace['max_turns'] !== ($pace['turns_per_day'] ?? null)) {
            $this->error('pace.max_turns', 'must equal turns_per_day when pace.clock.bank is false: nothing is stored');
        }
        if (($clock['tick'] ?? true) === false) {
            if (!is_array($c['nightly'] ?? null) || !isset($c['nightly']['hour'])) {
                $this->error('pace.clock.tick', 'is false: the economy runs in the nightly run, so nightly.hour is needed');
            }
            if (!empty($c['actions'])) {
                $this->error('actions', 'must be left out when pace.clock.tick is false: no turn is spent on a focus action');
            }
        }
    }

    /**
     * A cost in turns that nothing could pay: more than an empire can ever hold (pace.max_turns, which is
     * turns_per_day when a clock keeps nothing). For a range, its lowest.
     */
    private function turnCap(mixed $cost, string $path): void
    {
        $low = is_array($cost) ? ($cost[0] ?? null) : $cost;
        if ($this->turnCap !== null && is_int($low) && $low > $this->turnCap) {
            $this->error($path, "must be at most {$this->turnCap}: more turns than an empire can hold could never be paid");
        }
    }

    /**
     * An optional cost in turns that is a whole number or a range [lowest, highest] (rolled each time it is paid).
     * @param array<string,mixed> $a
     */
    private function turnCost(array $a, string $key, string $path, int $min): void
    {
        if (!array_key_exists($key, $a)) {
            return;
        }
        $v = $a[$key];
        if (is_array($v)) {
            if (!array_is_list($v) || count($v) !== 2 || !is_int($v[0]) || !is_int($v[1]) || $v[0] < $min || $v[0] > $v[1]) {
                $this->error("$path.$key", 'must be a number of turns, or [lowest, highest]');
                return;
            }
        } else {
            $this->int($a, $key, $path, $min, false);
        }
        $this->turnCap($v, "$path.$key");
    }

    private function checkResources(array $resources): void
    {
        $roles = [];
        $this->safeKeys = [];
        foreach ($resources as $k => $r) {
            $this->int($r, 'start', "resources.$k", 0);
            $this->number($r, 'decay', "resources.$k", 0, 1, false);
            if (array_key_exists('safe', $r) && !is_bool($r['safe'])) {
                $this->error("resources.$k.safe", 'must be true or false');
            } elseif (($r['safe'] ?? false) === true) {
                $this->safeKeys[] = (string)$k;
            }
            $this->bool($r, 'trade', "resources.$k");
            if (isset($r['role'])) {
                if (!in_array($r['role'], ['money', 'food'], true)) {
                    $this->error("resources.$k.role", 'must be money or food');
                } elseif (isset($roles[$r['role']])) {
                    $this->error("resources.$k.role", "only one resource may be {$r['role']}");
                }
                $roles[$r['role']] = true;
                if ($r['role'] === 'money' && ($r['trade'] ?? true) === false) {
                    $this->error("resources.$k.trade", 'cannot be false for the money goods are paid in');
                }
            }
        }
        if ($resources !== [] && !isset($roles['money'])) {
            $this->error('resources', 'one resource must have role money');
        }
    }

    private function checkPopulation(mixed $p): void
    {
        if (!is_array($p)) {
            $this->error('population', 'is missing');
            return;
        }
        $this->int($p, 'start', 'population', 1);
        $this->number($p, 'growth', 'population', 0, 1);
        $this->number($p, 'food_per_person', 'population', 0);
        $this->number($p, 'tax_per_person', 'population', 0);
        $this->number($p, 'starvation_loss', 'population', 0, 1, false);
        $this->number($p, 'overcrowd_loss', 'population', 0, 1, false);
        $this->int($p, 'base_housing', 'population', 0, false);
        $tax = $p['tax_rate'] ?? null;
        if (!is_array($tax)) {
            $this->error('population.tax_rate', 'must give default, min and max');
            return;
        }
        foreach (['min', 'default', 'max'] as $k) {
            $this->int($tax, $k, 'population.tax_rate', 0, true, 100);
        }
        if (is_int($tax['min'] ?? null) && is_int($tax['default'] ?? null) && is_int($tax['max'] ?? null)
            && !($tax['min'] <= $tax['default'] && $tax['default'] <= $tax['max'])) {
            $this->error('population.tax_rate', 'needs min <= default <= max');
        }
    }

    /**
     * The shared land market (optional): `stock` acres at round start, refilled by `refill_per_day` up to `max_stock`;
     * an acre costs `price` money plus `price_per_acre` for each acre the buyer already owns; at most `max_per_turn`
     * acres per turn, or per window of `window_minutes`; a protected newcomer may always buy `starter_acres` in all, even when the stock is empty.
     */
    private function checkLandMarket(mixed $m): void
    {
        if (!is_array($m)) {
            $this->error('land.market', 'must be a list of settings');
            return;
        }
        foreach (['stock' => 0, 'max_stock' => 1, 'refill_per_day' => 0, 'max_per_turn' => 1, 'starter_acres' => 0] as $key => $min) {
            $this->int($m, $key, 'land.market', $min);
        }
        $this->number($m, 'price', 'land.market', 0.01);
        $this->number($m, 'price_per_acre', 'land.market', 0);
        if (($m['window_minutes'] ?? null) !== null) {
            $this->int($m, 'window_minutes', 'land.market', 1, true, 10080);
        }
        if (is_int($m['stock'] ?? null) && is_int($m['max_stock'] ?? null) && $m['stock'] > $m['max_stock']) {
            $this->error('land.market.stock', 'must not be above max_stock');
        }
    }

    private function checkOpEffect(array $o, string $p, array $resKeys, array $unitKeys, array $buildingKeys, array $producible,
        array $jobKeys, array $meterKeys, bool $unrest): void
    {
        $effect = $o['effect'] ?? null;
        if (!in_array($effect, self::OP_EFFECTS, true)) {
            $this->error("$p.effect", 'must be one of ' . implode(', ', self::OP_EFFECTS));
            return;
        }
        if ($effect === 'reveal') {
            if (!in_array($o['reveals'] ?? 'empire', ['empire', 'treaties', 'networth'], true)) {
                $this->error("$p.reveals", 'must be empire, treaties or networth');
            }
        } elseif ($effect === 'steal') {
            $what = $o['resource'] ?? null;
            if (!in_array($what, array_merge($resKeys, ['population', 'workers']), true)) {
                $this->error("$p.resource", 'must name the resource taken, or population or workers');
            } elseif (in_array($what, $this->safeKeys, true)) {
                $this->error("$p.resource", 'is safe from theft');
            } elseif ($what === 'workers' && array_key_exists('keys', $o)) {
                $this->keyList($o['keys'], "$p.keys", $jobKeys);
            }
            $this->number($o, 'share', $p, 0, 1);
        } elseif ($effect === 'destroy') {
            $what = $o['destroys'] ?? null;
            if (!in_array($what, self::DESTROYS, true)) {
                $this->error("$p.destroys", 'must be one of ' . implode(', ', self::DESTROYS));
            } elseif (array_key_exists('keys', $o)) {
                $this->keyList($o['keys'], "$p.keys", match ($what) {
                    'units' => $unitKeys, 'buildings' => $buildingKeys, 'workers' => $jobKeys, 'population' => [], default => $resKeys,
                });
            }
            $this->number($o, 'share', $p, 0, 1);
        } elseif ($effect === 'grant') {
            if (!is_array($o['gives'] ?? null) || $o['gives'] === []) {
                $this->error("$p.gives", 'must list what the caster gains');
            } else {
                $this->amounts($o['gives'], "$p.gives", $producible);
            }
        } elseif ($effect === 'meter') {
            if (!is_array($o['meters'] ?? null) || $o['meters'] === []) {
                $this->error("$p.meters", 'must list the meters the op moves');
            } else {
                $this->changes($o['meters'], "$p.meters", $meterKeys);
            }
        } elseif ($effect === 'unrest') {
            if (!$unrest) {
                $this->error("$p.effect", 'unrest needs unrest levels');
            }
            if (!is_int($o['steps'] ?? null) || $o['steps'] === 0) {
                $this->error("$p.steps", 'must be a whole number of levels, worse above 0 and better below');
            }
        } elseif ($effect === 'modifier') {
            if (!is_array($o['modifiers'] ?? null) || $o['modifiers'] === []) {
                $this->error("$p.modifiers", 'must list the modifiers the op sets');
            } else {
                $this->modifiers($o['modifiers'], "$p.modifiers", $producible, $resKeys);
            }
            $this->int($o, 'minutes', $p, 1);
        }
    }

    /**
     * Op groups, spell books (optional): max (how many an empire may learn, 0 or more) and groups (group key =>
     * optionally races, the races that may learn it).
     * @param list<string|int> $raceKeys
     */
    private function checkOpGroups(mixed $g, array $raceKeys): void
    {
        if ($g === null) {
            return;
        }
        if (!is_array($g)) {
            $this->error('op_groups', 'must be a list of settings');
            return;
        }
        $this->int($g, 'max', 'op_groups', 0);
        if (!is_array($g['groups'] ?? null) || $g['groups'] === []) {
            $this->error('op_groups.groups', 'must list the groups');
            return;
        }
        foreach ($g['groups'] as $k => $def) {
            if (!is_string($k) || preg_match(self::ITEM_KEY, $k) !== 1) {
                $this->error("op_groups.groups.$k", 'must be a key');
            }
            if (!is_array($def)) {
                $this->error("op_groups.groups.$k", 'must be a list of settings');
                continue;
            }
            $this->keyList($def['races'] ?? [], "op_groups.groups.$k.races", $raceKeys);
        }
    }

    /**
     * The world market (optional): resource key => price, stock, max_stock, and optionally refill_per_day, scarcity,
     * holdings and sell_share. The money resource is what goods are paid in, so it is not a good.
     * @param list<string> $resKeys
     */
    private function checkMarket(mixed $m, array $resKeys, mixed $resources): void
    {
        if ($m === null) {
            return;
        }
        if (!is_array($m)) {
            $this->error('market', 'must be a list of goods');
            return;
        }
        foreach ($m as $key => $g) {
            $p = "market.$key";
            if (!in_array($key, $resKeys, true)) {
                $this->error($p, 'is not a resource');
                continue;
            }
            if (is_array($resources) && ($resources[$key]['role'] ?? null) === 'money') {
                $this->error($p, 'is the money goods are paid in');
                continue;
            }
            if (!is_array($g)) {
                $this->error($p, 'must be a list of settings');
                continue;
            }
            $this->number($g, 'price', $p, 0.01);
            $this->int($g, 'stock', $p, 0);
            $this->int($g, 'max_stock', $p, 1);
            $this->int($g, 'refill_per_day', $p, 0, false);
            $this->number($g, 'scarcity', $p, 0, 100, false);
            $this->number($g, 'holdings', $p, 0, 100, false);
            $this->number($g, 'sell_share', $p, 0, 1, false);
            if (is_int($g['stock'] ?? null) && is_int($g['max_stock'] ?? null) && $g['stock'] > $g['max_stock']) {
                $this->error("$p.stock", 'must not be above max_stock');
            }
        }
    }

    /**
     * Hall of Fame honours (optional): key => land, population, military, resource.<key>, unit.<key> or building.<key>.
     * @param list<string> $resKeys
     * @param list<string> $unitKeys
     * @param list<string> $buildingKeys
     */
    private function checkHonours(mixed $h, array $resKeys, array $unitKeys, array $buildingKeys): void
    {
        if ($h === null) {
            return;
        }
        if (!is_array($h)) {
            $this->error('honours', 'must be a list of honours');
            return;
        }
        foreach ($h as $key => $measure) {
            [$kind, $item] = array_pad(explode('.', is_string($measure) ? $measure : '', 2), 2, null);
            $ok = match ($kind) {
                'land', 'population', 'military' => $item === null,
                'resource' => in_array($item, $resKeys, true),
                'unit' => in_array($item, $unitKeys, true),
                'building' => in_array($item, $buildingKeys, true),
                default => false,
            };
            if (!$ok || preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string)$key) !== 1) {
                $this->error("honours.$key", 'must be land, population, military, resource.<key>, unit.<key> or building.<key>');
            }
        }
    }

    /**
     * The daily prize (optional): the top empires by score each get the resources.
     * @param list<string> $resKeys
     */
    /** @param array<string,mixed> $pools the ruleset's round pools */
    private function checkDailyPrize(mixed $p, array $resKeys, array $pools = []): void
    {
        if ($p === null) {
            return;
        }
        if (!is_array($p)) {
            $this->error('daily_prize', 'must be a list of settings');
            return;
        }
        $this->int($p, 'top', 'daily_prize', 1, false, 100);
        $this->amounts($p['resources'] ?? null, 'daily_prize.resources', $resKeys);
        if (array_key_exists('pool', $p) && !isset($pools[$p['pool']])) {
            $this->error('daily_prize.pool', 'must be one of the round pools');
        }
    }

    /** Player listings and trade deals (optional): fee, listing_hours, max_listings, deal_hours, max_deals. */
    private function checkTrade(mixed $t): void
    {
        if ($t === null) {
            return;
        }
        if (!is_array($t)) {
            $this->error('trade', 'must be a list of settings');
            return;
        }
        $this->number($t, 'fee', 'trade', 0, 0.5, false);
        $this->int($t, 'listing_hours', 'trade', 1, false, 720);
        $this->int($t, 'max_listings', 'trade', 1, false, 100);
        $this->int($t, 'deal_hours', 'trade', 1, false, 720);
        $this->int($t, 'max_deals', 'trade', 1, false, 100);
        $this->bool($t, 'withdraw', 'trade');
    }

    /** `management`: turns a build, training, trade or treaty step costs (each 0 to 10; default 0). */
    private function checkManagement(mixed $m): void
    {
        if ($m === null) {
            return;
        }
        if (!is_array($m)) {
            $this->error('management', 'must be a list of build, train, trade and treaty => turns');
            return;
        }
        foreach ($m as $kind => $turns) {
            if (!in_array($kind, ['build', 'train', 'trade', 'treaty'], true)) {
                $this->error("management.$kind", 'is not build, train, trade or treaty');
                continue;
            }
            $this->int($m, (string)$kind, 'management', 0, true, 10);
            $this->turnCap($turns, "management.$kind");
        }
    }

    /**
     * `defeat` (optional, docs/RULESETS.md#defeat-and-starting-over): `when` (a list of conditions: measure, at_most,
     * state dead or out, reason), `rankings`, `restart` (allowed, max, cooldown_hours, keeps, protection), `abdicate`
     * (false, dead or out), and `idle_days` with `idle_action` (dead or delete).
     * @param list<int|string> $resKeys @param list<int|string> $unitKeys @param list<int|string> $buildingKeys
     */
    private function checkDefeat(mixed $d, array $resKeys, array $unitKeys, array $buildingKeys): void
    {
        if ($d === null) {
            return;
        }
        if (!is_array($d)) {
            $this->error('defeat', 'must be a list of settings');
            return;
        }
        foreach (array_keys($d) as $k) {
            if (!in_array($k, ['when', 'rankings', 'restart', 'abdicate', 'idle_days', 'idle_action'], true)) {
                $this->error("defeat.$k", 'is not a known setting');
            }
        }
        $when = $d['when'] ?? [];
        if (!is_array($when) || !array_is_list($when)) {
            $this->error('defeat.when', 'must be a list of conditions');
            $when = [];
        }
        foreach ($when as $i => $c) {
            $p = "defeat.when.$i";
            if (!is_array($c)) {
                $this->error($p, 'must be a list of settings: measure, at_most, state and reason');
                continue;
            }
            foreach (array_keys($c) as $k) {
                if (!in_array($k, ['measure', 'at_most', 'state', 'reason'], true)) {
                    $this->error("$p.$k", 'is not a known setting');
                }
            }
            [$kind, $item] = array_pad(explode('.', is_string($c['measure'] ?? null) ? $c['measure'] : '', 2), 2, null);
            $ok = match ($kind) {
                'land', 'population', 'score' => $item === null,
                'resource' => in_array($item, $resKeys, true),
                'unit' => in_array($item, $unitKeys, true),
                'building' => in_array($item, $buildingKeys, true),
                default => false,
            };
            if (!$ok) {
                $this->error("$p.measure", 'must be land, population, score, resource.<key>, unit.<key> or building.<key>');
            }
            $this->number($c, 'at_most', $p, -1000000000000, null, true);
            if (array_key_exists('state', $c) && !in_array($c['state'], ['dead', 'out'], true)) {
                $this->error("$p.state", 'must be dead or out');
            }
            if (array_key_exists('reason', $c) && (!is_string($c['reason']) || preg_match(self::ITEM_KEY, $c['reason']) !== 1)) {
                $this->error("$p.reason", 'must be a short lowercase key, worded in the language file as reason.<key>');
            }
        }
        $this->bool($d, 'rankings', 'defeat');
        $r = $d['restart'] ?? [];
        if (!is_array($r)) {
            $this->error('defeat.restart', 'must be a list of settings');
            $r = [];
        }
        foreach (array_keys($r) as $k) {
            if (!in_array($k, ['allowed', 'max', 'cooldown_hours', 'keeps', 'protection'], true)) {
                $this->error("defeat.restart.$k", 'is not a known setting');
            }
        }
        $this->bool($r, 'allowed', 'defeat.restart');
        $this->bool($r, 'protection', 'defeat.restart');
        $this->int($r, 'max', 'defeat.restart', 1, false, 1000);
        $this->int($r, 'cooldown_hours', 'defeat.restart', 0, false, 720);
        $keeps = $r['keeps'] ?? [];
        if (!is_array($keeps)) {
            $this->error('defeat.restart.keeps', 'must be a list of resource => share');
            $keeps = [];
        }
        foreach ($keeps as $k => $share) {
            if (!in_array($k, $resKeys, true)) {
                $this->error("defeat.restart.keeps.$k", 'is not a resource');
            } elseif ((!is_int($share) && !is_float($share)) || $share < 0 || $share > 1) {
                $this->error("defeat.restart.keeps.$k", 'must be a share from 0 to 1');
            }
        }
        if (array_key_exists('abdicate', $d) && !in_array($d['abdicate'], [false, 'dead', 'out'], true)) {
            $this->error('defeat.abdicate', 'must be false, dead or out');
        }
        $this->int($d, 'idle_days', 'defeat', 1, false, 365);
        if (array_key_exists('idle_action', $d)) {
            if (!in_array($d['idle_action'], ['dead', 'delete'], true)) {
                $this->error('defeat.idle_action', 'must be dead or delete');
            }
            if (!isset($d['idle_days'])) {
                $this->error('defeat.idle_action', 'needs defeat.idle_days');
            }
        }
    }

    /**
     * `round` (optional, docs/RULESETS.md#rounds-that-end-from-play): `end` (`remaining`, `min_started`, `days_left`),
     * `join` (`close_below`, `close_days_left`, `late`: `after_day`, `scale`, `floor`), `ends_on_day` (1 to 28) and `min_days`.
     * @param list<int|string> $resKeys @param list<int|string> $unitKeys @param list<int|string> $buildingKeys
     */
    private function checkRound(mixed $r, array $resKeys, array $unitKeys, array $buildingKeys): void
    {
        if ($r === null) {
            return;
        }
        if (!is_array($r)) {
            $this->error('round', 'must be a list of settings');
            return;
        }
        foreach (array_keys($r) as $k) {
            if (!in_array($k, ['end', 'join', 'ends_on_day', 'min_days', 'names'], true)) {
                $this->error("round.$k", 'is not a known setting');
            }
        }
        $this->int($r, 'ends_on_day', 'round', 1, false, 28);
        $this->int($r, 'min_days', 'round', 1, false, 365);
        $this->checkRoundNames($r['names'] ?? null);
        if (array_key_exists('min_days', $r) && !array_key_exists('ends_on_day', $r)) {
            $this->error('round.min_days', 'needs round.ends_on_day');
        }
        foreach (['end' => ['remaining', 'min_started', 'days_left'], 'join' => ['close_below', 'close_days_left', 'late']] as $group => $keys) {
            $g = $r[$group] ?? [];
            if (!is_array($g)) {
                $this->error("round.$group", 'must be a list of settings');
                continue;
            }
            foreach (array_keys($g) as $k) {
                if (!in_array($k, $keys, true)) {
                    $this->error("round.$group.$k", 'is not a known setting');
                }
            }
            foreach (array_diff($keys, ['late']) as $k) {
                $this->int($g, $k, "round.$group", 1, false, in_array($k, ['close_days_left', 'days_left'], true) ? 365 : 100000);
            }
        }
        $late = $r['join']['late'] ?? [];
        if (!is_array($late)) {
            $this->error('round.join.late', 'must be a list of settings');
            return;
        }
        foreach (array_keys($late) as $k) {
            if (!in_array($k, ['after_day', 'scale', 'floor'], true)) {
                $this->error("round.join.late.$k", 'is not a known setting');
            }
        }
        $this->int($late, 'after_day', 'round.join.late', 0, false, 365);
        $this->number($late, 'floor', 'round.join.late', 0, 1, false);
        $scale = $late['scale'] ?? [];
        if (!is_array($scale)) {
            $this->error('round.join.late.scale', 'must be a list of resource, unit or building => factor');
            return;
        }
        foreach ($scale as $k => $factor) {
            if (!in_array($k, $resKeys, true) && !in_array($k, $unitKeys, true) && !in_array($k, $buildingKeys, true)) {
                $this->error("round.join.late.scale.$k", 'is not a resource, unit or building');
            } elseif ((!is_int($factor) && !is_float($factor)) || $factor <= 0 || $factor > 10) {
                $this->error("round.join.late.scale.$k", 'must be a factor above 0, up to 10');
            }
        }
        if ($scale !== [] && (int)($late['after_day'] ?? 0) < 1) {
            $this->error('round.join.late.scale', 'needs round.join.late.after_day, from 1');
        }
    }

    /** `round.names`: a list of names for rounds that start on their own, each 1 to 64 characters, none twice (in any case), at most 200. */
    private function checkRoundNames(mixed $names): void
    {
        if ($names === null) {
            return;
        }
        if (!is_array($names) || !array_is_list($names)) {
            $this->error('round.names', 'must be a list of names');
            return;
        }
        if (count($names) > RoundNames::MAX_LIST) {
            $this->error('round.names', 'may have at most ' . RoundNames::MAX_LIST . ' names');
        }
        $seen = [];
        foreach ($names as $i => $name) {
            if (!is_string($name) || RoundNames::problem($name) !== null || RoundNames::clean($name) !== $name) {
                $this->error("round.names.$i", 'must be a name of 1 to ' . RoundNames::MAX . ' characters, without control characters, extra spaces or space at its ends');
            } elseif (isset($seen[mb_strtolower($name)])) {
                $this->error("round.names.$i", 'repeats an earlier name');
            }
            $seen[mb_strtolower((string)$name)] = true;
        }
    }

    /** `protection`: `blocks`, a list of attack, ops, trade, aid and market (default attack and ops). */
    private function checkProtection(mixed $p): void
    {
        if ($p === null) {
            return;
        }
        $blocks = is_array($p) ? ($p['blocks'] ?? []) : null;
        if (!is_array($blocks) || !array_is_list($blocks)
            || array_diff($blocks, ['attack', 'ops', 'trade', 'aid', 'market']) !== []) {
            $this->error('protection.blocks', 'must be a list of attack, ops, trade, aid and market');
        }
    }

    /**
     * Trade between partners: `requires_treaty` (true: any treaty in force; or a list of treaty types), and `transport`
     * (unit => how much one carries: the goods each side sends must fit in its own units).
     * @param list<string> $treatyTypes @param list<string> $unitKeys
     */
    private function checkTradeRules(mixed $t, array $treatyTypes, array $unitKeys): void
    {
        if (!is_array($t)) {
            return;
        }
        $r = $t['requires_treaty'] ?? null;
        if ($r !== null && !is_bool($r) && (!is_array($r) || $r === [] || !array_is_list($r) || array_diff($r, $treatyTypes) !== [])) {
            $this->error('trade.requires_treaty', 'must be true or false, or a list of treaty types');
        }
        $transport = $t['transport'] ?? null;
        if ($transport === null) {
            return;
        }
        if (!is_array($transport) || $transport === []) {
            $this->error('trade.transport', 'must be a list of unit => how much one carries');
            return;
        }
        foreach ($transport as $unit => $carries) {
            if (!in_array((string)$unit, $unitKeys, true)) {
                $this->error("trade.transport.$unit", 'is not a unit');
            }
            $this->number($transport, (string)$unit, 'trade.transport', 0);
        }
    }

    /**
     * Diplomacy settings (optional; defaults in ConfigRuleset::diplomacy()): require_war, aid_turns, aid_daily,
     * aid_share, alliance_size, max_wars (most wars an empire may have declared at once; null for no limit), and the
     * switches `alliances` and `aid` (true or false; on by default).
     */
    private function checkDiplomacy(mixed $d): void
    {
        if ($d === null) {
            return;
        }
        if (!is_array($d)) {
            $this->error('diplomacy', 'must be a list of settings');
            return;
        }
        if (array_key_exists('require_war', $d) && !is_bool($d['require_war'])) {
            $this->error('diplomacy.require_war', 'must be true or false');
        }
        $this->int($d, 'aid_turns', 'diplomacy', 0, false);
        $this->int($d, 'aid_daily', 'diplomacy', 1, false);
        $this->number($d, 'aid_share', 'diplomacy', 0, 1, false);
        if (($d['max_wars'] ?? null) !== null) {
            $this->int($d, 'max_wars', 'diplomacy', 1);
        }
        if (($d['alliance_size'] ?? null) !== null) {
            $this->int($d, 'alliance_size', 'diplomacy', 2);
        }
        $this->bool($d, 'alliances', 'diplomacy');
        $this->bool($d, 'aid', 'diplomacy');
        $this->checkNations($d['nations'] ?? null);
    }

    /**
     * Nations (optional, `diplomacy.nations`; defaults in ConfigRuleset::nations()): `enabled`, `leader_title` (text),
     * `election` (founder or vote), `term_hours` (null: no term), `vote_hours`, `win` (plurality or majority), `tie`
     * (incumbent, networth or oldest), `no_confidence` (null, or the share of members who must file a motion, above 0
     * up to 1) and `relations` (true or false).
     */
    private function checkNations(mixed $n): void
    {
        if ($n === null) {
            return;
        }
        if (!is_array($n) || ($n !== [] && array_is_list($n))) {
            $this->error('diplomacy.nations', 'must be a list of settings');
            return;
        }
        $known = ['enabled', 'leader_title', 'election', 'term_hours', 'vote_hours', 'win', 'tie', 'no_confidence', 'relations'];
        foreach (array_keys($n) as $k) {
            if (!in_array($k, $known, true)) {
                $this->error("diplomacy.nations.$k", 'is not a nations setting (' . implode(', ', $known) . ')');
            }
        }
        $this->bool($n, 'enabled', 'diplomacy.nations');
        $this->bool($n, 'relations', 'diplomacy.nations');
        if (array_key_exists('leader_title', $n) && $n['leader_title'] !== null
            && (!is_string($n['leader_title']) || trim($n['leader_title']) === '' || mb_strlen($n['leader_title']) > 32)) {
            $this->error('diplomacy.nations.leader_title', 'must be a word of up to 32 characters, or null');
        }
        foreach (['election' => ['founder', 'vote'], 'win' => ['plurality', 'majority'], 'tie' => ['incumbent', 'networth', 'oldest']] as $key => $choices) {
            if (array_key_exists($key, $n) && !in_array($n[$key], $choices, true)) {
                $this->error("diplomacy.nations.$key", 'must be one of ' . implode(', ', $choices));
            }
        }
        if (($n['term_hours'] ?? null) !== null) {
            $this->int($n, 'term_hours', 'diplomacy.nations', 1);
        }
        $this->int($n, 'vote_hours', 'diplomacy.nations', 1, false);
        if (($n['no_confidence'] ?? null) !== null) {
            $v = $n['no_confidence'];
            if ((!is_int($v) && !is_float($v)) || $v <= 0 || $v > 1) {
                $this->error('diplomacy.nations.no_confidence', 'must be null, or a share of the members above 0 and up to 1');
            }
        }
    }

    /** The rankings table (optional): `hide`, a list of the engine columns (RANKING_HIDE) to leave out of it. */
    private function checkRankings(mixed $r): void
    {
        if ($r === null) {
            return;
        }
        if (!is_array($r) || ($r !== [] && array_is_list($r))) {
            $this->error('rankings', 'must be a list of settings');
            return;
        }
        foreach (array_keys($r) as $k) {
            if ($k !== 'hide') {
                $this->error("rankings.$k", 'is not a rankings setting (hide)');
            }
        }
        if (!array_key_exists('hide', $r)) {
            return;
        }
        if (!is_array($r['hide']) || !array_is_list($r['hide'])) {
            $this->error('rankings.hide', 'must be a list of column keys (' . implode(', ', self::RANKING_HIDE) . ')');
            return;
        }
        foreach ($r['hide'] as $i => $key) {
            if (!is_string($key) || !in_array($key, self::RANKING_HIDE, true)) {
                $this->error('rankings.hide', "names an unknown column '" . (is_scalar($key) ? $key : '?') . "' (one of " . implode(', ', self::RANKING_HIDE) . ')');
            } elseif (array_search($key, $r['hide'], true) !== $i) {
                $this->error('rankings.hide', "names '$key' twice");
            }
        }
    }

    /**
     * The top navigation (optional): `hide` and `order` (lists of link keys: an engine key, `module:<name>`, or a key of
     * `links`; `privacy`, the footer's link, may be hidden but not ordered) and `links`, the ruleset's own links (at most
     * Navigation::MAX_LINKS), each with a `key` (a new short key), a `label` (a language key, which the ruleset's lang file
     * words), a `path` (a path on this site or an https:// address) and `audience` (all, players, empire or admin; all by
     * default).
     */
    private function checkNavigation(mixed $n): void
    {
        if ($n === null) {
            return;
        }
        if (!is_array($n) || ($n !== [] && array_is_list($n))) {
            $this->error('navigation', 'must be a list of settings');
            return;
        }
        foreach (array_keys($n) as $k) {
            if (!in_array($k, ['hide', 'order', 'links'], true)) {
                $this->error("navigation.$k", 'is not a navigation setting (hide, order, links)');
            }
        }
        $own = [];
        $links = $n['links'] ?? [];
        if (!is_array($links) || !array_is_list($links)) {
            $this->error('navigation.links', 'must be a list of links');
            $links = [];
        } elseif (count($links) > Navigation::MAX_LINKS) {
            $this->error('navigation.links', 'may hold at most ' . Navigation::MAX_LINKS . ' links');
        }
        foreach ($links as $i => $l) {
            $p = "navigation.links.$i";
            if (!is_array($l)) {
                $this->error($p, 'must give key, label, path and maybe audience');
                continue;
            }
            foreach (array_keys($l) as $k) {
                if (!in_array($k, ['key', 'label', 'path', 'audience'], true)) {
                    $this->error("$p.$k", 'is not a link setting (key, label, path, audience)');
                }
            }
            $key = $l['key'] ?? null;
            if (!is_string($key) || preg_match(self::ITEM_KEY, $key) !== 1) {
                $this->error("$p.key", 'must be a short lowercase key');
            } elseif (isset(Navigation::ENGINE[$key]) || $key === Navigation::PRIVACY || in_array($key, $own, true)) {
                $this->error("$p.key", 'is already the key of another link');
            } else {
                $own[] = $key;
            }
            if (!is_string($l['label'] ?? null) || preg_match('/^[a-z][a-z0-9_.]{0,63}$/', $l['label']) !== 1) {
                $this->error("$p.label", 'must be a language key (such as nav.guide), worded in the ruleset\'s lang file');
            }
            if (!is_string($l['path'] ?? null) || !Navigation::validPath($l['path'])) {
                $this->error("$p.path", 'must be a path on this site (starting with /) or an https:// address');
            }
            if (array_key_exists('audience', $l) && !in_array($l['audience'], Navigation::AUDIENCES, true)) {
                $this->error("$p.audience", 'must be one of ' . implode(', ', Navigation::AUDIENCES));
            }
        }
        $known = array_merge(array_keys(Navigation::ENGINE), $own);
        foreach (['hide' => [Navigation::PRIVACY], 'order' => []] as $list => $extra) {
            if (!array_key_exists($list, $n)) {
                continue;
            }
            if (!is_array($n[$list]) || !array_is_list($n[$list])) {
                $this->error("navigation.$list", 'must be a list of link keys');
                continue;
            }
            foreach ($n[$list] as $key) {
                $ok = is_string($key) && (in_array($key, array_merge($known, $extra), true)
                    || preg_match('/^module:[a-z][a-z0-9_]{1,31}$/', $key) === 1);
                if (!$ok) {
                    $this->error("navigation.$list", "names an unknown link '" . (is_scalar($key) ? $key : '?') . "'"
                        . ($list === 'order' && $key === Navigation::PRIVACY ? ' (the Privacy link is in the footer and cannot be ordered)' : ''));
                }
            }
        }
    }

    /**
     * The web paths of the game's pages (optional): a list of engine path => the ruleset's own path, both without a leading
     * slash (docs/RULESETS.md#paths). A key is the start, in whole segments, of one of the family's game paths
     * (EmpirePaths::ROUTES: `empire`, `empire/actions`, `messages`) and has no placeholder. A value is one or more segments of
     * lowercase letters, digits and dashes joined by `/`, whose first segment is none of GamePaths::RESERVED. No two of the
     * resulting game routes may be able to answer the same request.
     */
    private function checkPaths(mixed $paths): void
    {
        if ($paths === null) {
            return;
        }
        if (!is_array($paths) || ($paths !== [] && array_is_list($paths))) {
            $this->error('paths', 'must be a list of engine path => path, such as \'empire\' => \'cart\'');
            return;
        }
        $engine = EmpirePaths::paths();
        $map = [];
        foreach ($paths as $from => $to) {
            $p = "paths.$from";
            $from = (string)$from;
            if ($from === '' || str_starts_with($from, '/') || str_ends_with($from, '/')) {
                $this->error($p, 'must be an engine path without a slash at either end, such as empire or empire/actions');
                continue;
            }
            if (str_contains($from, '{')) {
                $this->error($p, 'must not hold a placeholder: name the start of the path (empire/offers), not {id}');
                continue;
            }
            $known = false;
            foreach ($engine as $path) {
                $known = $known || array_slice(GamePaths::segments($path), 0, count(GamePaths::segments($from))) === GamePaths::segments($from);
            }
            if (!$known) {
                $this->error($p, 'is not the start of a game page (' . implode(', ', array_unique(array_map(
                    static fn(string $x): string => GamePaths::segments($x)[0], $engine))) . ' and what is under them)');
                continue;
            }
            if (!is_string($to) || $to === '') {
                $this->error($p, 'must be a path as text, such as \'cart\'');
            } elseif (str_starts_with($to, '/') || str_ends_with($to, '/')) {
                $this->error($p, "must have no slash at either end ('$to')");
            } elseif (!GamePaths::valid($to)) {
                $this->error($p, "must be one or more words of lowercase letters, digits and dashes, joined by / ('$to')");
            } elseif (in_array(GamePaths::segments($to)[0], GamePaths::RESERVED, true)) {
                $this->error($p, "starts with '" . GamePaths::segments($to)[0] . "', which the engine uses for its own pages");
            } else {
                $map[$from] = $to;
            }
        }
        // the routes as the map puts them: two that could answer the same request are refused
        $mapped = new GamePaths($map);
        $urls = [];
        foreach ($engine as $path) {
            $urls[$path] = $mapped->url($path);
        }
        $reported = [];
        foreach ($urls as $a => $urlA) {
            foreach ($urls as $b => $urlB) {
                if ($a < $b && GamePaths::collides($urlA, $urlB) && !isset($reported[$a . $b])) {
                    $reported[$a . $b] = true;
                    $this->error('paths', "would serve $a and $b at the same address (" . ($urlA === $urlB ? $urlA : "$urlA meets $urlB") . ')');
                }
            }
        }
    }


    /**
     * The page layout (optional): `width` (one of Sections::WIDTHS) and `pages`, a list of page => settings. A page is one
     * with sections (a key of Sections::KEYS) and takes `columns` (1 to 3), `proportion` (one the number of columns allows,
     * Sections::PROPORTIONS) and `place`, a list of column name => the section keys of that page it holds, in order. A
     * column is named main, side or extra, as many as `columns` says; a section is named once on the page; the sections the
     * layout does not name stay in `main` in the engine's order, after the named ones or where a `*` in its list stands.
     */
    private function checkLayout(mixed $l): void
    {
        if ($l === null) {
            return;
        }
        if (!is_array($l) || ($l !== [] && array_is_list($l))) {
            $this->error('layout', 'must be a list of settings (width, pages)');
            return;
        }
        foreach (array_keys($l) as $k) {
            if (!in_array($k, ['width', 'pages'], true)) {
                $this->error("layout.$k", 'is not a layout setting (width, pages)');
            }
        }
        if (array_key_exists('width', $l) && !in_array($l['width'], Sections::WIDTHS, true)) {
            $this->error('layout.width', 'must be one of ' . implode(', ', Sections::WIDTHS));
        }
        $pages = $l['pages'] ?? [];
        if (!is_array($pages) || ($pages !== [] && array_is_list($pages))) {
            $this->error('layout.pages', 'must be a list of page => settings');
            return;
        }
        foreach ($pages as $page => $set) {
            $this->checkLayoutPage((string)$page, $set);
        }
    }

    private function checkLayoutPage(string $page, mixed $set): void
    {
        $p = "layout.pages.$page";
        if (!isset(Sections::KEYS[$page])) {
            $this->error($p, 'is not a page with sections (' . implode(', ', array_keys(Sections::KEYS)) . ')');
            return;
        }
        if (!is_array($set) || ($set !== [] && array_is_list($set))) {
            $this->error($p, 'must be a list of settings (columns, proportion, place)');
            return;
        }
        foreach (array_keys($set) as $k) {
            if (!in_array($k, ['columns', 'proportion', 'place'], true)) {
                $this->error("$p.$k", 'is not a page setting (columns, proportion, place)');
            }
        }
        $columns = $set['columns'] ?? 1;
        if (!is_int($columns) || $columns < 1 || $columns > count(Sections::COLUMNS)) {
            $this->error("$p.columns", 'must be a whole number from 1 to ' . count(Sections::COLUMNS));
            $columns = 1;
        }
        if (array_key_exists('proportion', $set) && (!is_string($set['proportion'])
            || !in_array($set['proportion'], Sections::PROPORTIONS[$columns], true))) {
            $this->error("$p.proportion", "must be one of " . implode(', ', Sections::PROPORTIONS[$columns])
                . " for $columns column" . ($columns === 1 ? '' : 's'));
        }
        $place = $set['place'] ?? [];
        if (!is_array($place) || ($place !== [] && array_is_list($place))) {
            $this->error("$p.place", 'must be a list of column => section keys');
            return;
        }
        $named = [];
        $rest = false;
        foreach ($place as $column => $keys) {
            if (!in_array($column, array_slice(Sections::COLUMNS, 0, $columns), true)) {
                $this->error("$p.place.$column", 'is not one of the page\'s columns (' . implode(', ',
                    array_slice(Sections::COLUMNS, 0, $columns)) . ')');
                continue;
            }
            if (!is_array($keys) || !array_is_list($keys)) {
                $this->error("$p.place.$column", 'must be a list of section keys');
                continue;
            }
            foreach ($keys as $key) {
                if ($key === Sections::REST) {
                    if ($column !== Sections::COLUMNS[0] || $rest) {
                        $this->error("$p.place.$column", 'may hold ' . Sections::REST . ' (the sections not named) only once, in ' . Sections::COLUMNS[0]);
                    }
                    $rest = true;
                } elseif (!is_string($key) || !in_array($key, Sections::KEYS[$page], true)) {
                    $this->error("$p.place.$column", "names an unknown section '" . (is_scalar($key) ? $key : '?')
                        . "' (the sections of $page are " . implode(', ', Sections::KEYS[$page]) . ')');
                } elseif (in_array($key, $named, true)) {
                    $this->error("$p.place.$column", "names the section $key twice");
                } else {
                    $named[] = $key;
                }
            }
        }
    }

    /**
     * The colours and themes (optional): `theme`, a theme with no key (its `colors`, a hex colour each for some of
     * Themes::COLORS, a `font` from Themes::FONTS, a `stylesheet` (a .css file) and a `background` image of the package's
     * assets/ folder), which is the ruleset's one theme or, with `themes`, what each of them starts from; `themes`,
     * key => the same settings, at most Themes::MAX_THEMES; and `default_theme`, one of their keys. Whether the files
     * exist is checked where the package is read (Rulesets::read()), since a config alone has no folder.
     */
    private function checkThemes(mixed $theme, mixed $themes, mixed $default): void
    {
        if ($theme !== null) {
            $this->checkTheme($theme, 'theme');
        }
        $keys = [];
        if ($themes !== null) {
            if (!is_array($themes) || ($themes !== [] && array_is_list($themes))) {
                $this->error('themes', 'must be a list of key => theme');
            } else {
                if (count($themes) > Themes::MAX_THEMES) {
                    $this->error('themes', 'may hold at most ' . Themes::MAX_THEMES . ' themes');
                }
                foreach ($themes as $key => $def) {
                    if (preg_match(Themes::KEY_PATTERN, (string)$key) !== 1) {
                        $this->error("themes.$key", 'is not a short lowercase key');
                        continue;
                    }
                    $keys[] = (string)$key;
                    $this->checkTheme($def, "themes.$key");
                }
            }
        }
        if ($default !== null && (!is_string($default) || !in_array($default, $keys, true))) {
            $this->error('default_theme', $keys === [] ? 'needs a `themes` section to name a theme of'
                : 'must be one of the themes (' . implode(', ', $keys) . ')');
        }
    }

    private function checkTheme(mixed $t, string $p): void
    {
        if (!is_array($t) || ($t !== [] && array_is_list($t))) {
            $this->error($p, 'must be a list of settings (' . implode(', ', Themes::KEYS) . ')');
            return;
        }
        foreach (array_keys($t) as $k) {
            if (!in_array($k, Themes::KEYS, true)) {
                $this->error("$p.$k", 'is not a theme setting (' . implode(', ', Themes::KEYS) . ')');
            }
        }
        $colors = $t['colors'] ?? [];
        if (!is_array($colors) || ($colors !== [] && array_is_list($colors))) {
            $this->error("$p.colors", 'must be a list of colour => hex colour');
        } else {
            foreach ($colors as $name => $value) {
                if (!in_array($name, Themes::COLORS, true)) {
                    $this->error("$p.colors.$name", 'is not a colour of the page (' . implode(', ', Themes::COLORS) . ')');
                } elseif (!is_string($value) || preg_match(Themes::COLOR_PATTERN, $value) !== 1) {
                    $this->error("$p.colors.$name", 'must be a hex colour such as #1a2b3c or #abc');
                }
            }
        }
        if (array_key_exists('font', $t) && (!is_string($t['font']) || !isset(Themes::FONTS[$t['font']]))) {
            $this->error("$p.font", 'must be one of ' . implode(', ', array_keys(Themes::FONTS)));
        }
        if (array_key_exists('stylesheet', $t)
            && (!is_string($t['stylesheet']) || !RulesetAssets::isStylesheet($t['stylesheet']) || $t['stylesheet'] === RulesetAssets::STYLESHEET)) {
            $this->error("$p.stylesheet", 'must be the name of a .css file in the package\'s assets folder other than '
                . RulesetAssets::STYLESHEET . ' (which every theme already gets)');
        }
        if (array_key_exists('background', $t) && (!is_string($t['background']) || !RulesetAssets::isImage($t['background']))) {
            $this->error("$p.background", 'must be the name of an image in the package\'s assets folder ('
                . implode(', ', RulesetAssets::IMAGES) . ')');
        }
    }

    /**
     * The pictures (optional): `logo`, `banner` and `favicon` (a PNG), each the name of an image in the package's assets/ folder,
     * `logo_has_name` (true or false: the logo carries the game's name, so the header does not print it), and per
     * kind (Images::KEYED) a list of key => file name, where the key is one of the section the kind belongs to (races,
     * units, buildings, land types, ops, attack types, resources; `terrain` takes the map's terrain keys, or any short
     * lowercase key without a map). A file name is plain (letters, digits, dots, dashes, underscores) and ends in png, jpg,
     * jpeg, webp or gif: never SVG, which can carry script. Whether the files exist and how big they are is not
     * refused here but warned about where the package is read (Images::warnings()); a picture that is missing leaves the
     * text.
     *
     * @param array<string,list<int|string>> $keys the keys of each section a kind belongs to
     */
    private function checkImages(mixed $images, array $keys): void
    {
        if ($images === null) {
            return;
        }
        if (!is_array($images) || ($images !== [] && array_is_list($images))) {
            $this->error('images', 'must be a list of kind => pictures (' . implode(', ', [...Images::SINGLE, 'logo_has_name', ...array_keys(Images::KEYED)]) . ')');
            return;
        }
        foreach ($images as $kind => $value) {
            $p = "images.$kind";
            if ($kind === 'logo_has_name') {
                if (!is_bool($value)) {
                    $this->error($p, 'must be true or false (true when the logo already shows the game\'s name, so the header leaves the name out)');
                }
                continue;
            }
            if (in_array($kind, Images::SINGLE, true)) {
                $this->imageFile($value, $p);
                if ($kind === 'favicon' && is_string($value) && RulesetAssets::isImage($value) && !str_ends_with(strtolower($value), '.png')) {
                    $this->error($p, 'must be a PNG file (the favicon is linked as image/png)');
                }
                continue;
            }
            if (!isset(Images::KEYED[$kind])) {
                $this->error($p, 'is not a kind of picture (' . implode(', ', [...Images::SINGLE, 'logo_has_name', ...array_keys(Images::KEYED)]) . ')');
                continue;
            }
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                $this->error($p, 'must be a list of key => file name');
                continue;
            }
            foreach ($value as $key => $file) {
                if (!isset($keys[$kind])) {
                    // terrain: the map defines the keys
                    if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                        $this->error("$p.$key", 'is not a short lowercase key');
                    }
                } elseif (!in_array((string)$key, array_map('strval', $keys[$kind]), true)) {
                    $this->error("$p.$key", 'is not one of the ' . str_replace('_', ' ', $kind) . ' this ruleset defines');
                }
                $this->imageFile($file, "$p.$key");
            }
        }
    }

    /**
     * The map (optional): its kind, size or places, terrain, smoothing, name template, placement and rules; MapSpec holds what each
     * may be and says what is wrong (`$ops` are the op keys a `range` may name). A game with no `map` has none.
     * @param list<string> $ops
     */
    private function checkMap(mixed $map, array $ops): void
    {
        foreach (MapSpec::problems($map, $this->attackTypeKeys, $ops) as [$path, $message]) {
            $this->error($path, $message);
        }
    }

    /** A picture's file name: a plain name with one of the image extensions (not SVG). */
    private function imageFile(mixed $file, string $p): void
    {
        if (!is_string($file) || !RulesetAssets::isImage($file)) {
            $this->error($p, 'must be the name of an image file in the package\'s assets folder (' . implode(', ', RulesetAssets::IMAGES)
                . '; SVG is not accepted)');
        }
    }

    /** Message settings (optional): `players`, true or false, whether players may write to each other (on by default). */
    private function checkMessages(mixed $m): void
    {
        if ($m === null) {
            return;
        }
        if (!is_array($m)) {
            $this->error('messages', 'must be a list of settings');
            return;
        }
        $this->bool($m, 'players', 'messages');
    }

    /**
     * Combat settings (optional; each has a default, see ConfigRuleset::combat()): rounds of a battle, the dice range
     * `luck` [min, max], `loss_rate`, the default attack `turns`, the daily caps `max_attacks` (sent) and `max_hits`
     * (received), `repeat_gain`, `min_score_ratio`, and `morale`: a strength multiplier per unrest level.
     */
    private function checkCombat(mixed $c, int $unrestLevels): void
    {
        if ($c === null) {
            return;
        }
        if (!is_array($c)) {
            $this->error('combat', 'must be a list of settings');
            return;
        }
        $this->int($c, 'rounds', 'combat', 1, false, 10);
        if (array_key_exists('luck', $c)) {
            $l = $c['luck'];
            if (!is_array($l) || !array_is_list($l) || count($l) !== 2 || !is_numeric($l[0]) || !is_numeric($l[1])
                || $l[0] <= 0 || $l[0] > $l[1]) {
                $this->error('combat.luck', 'must be [lowest, highest], above 0');
            }
        }
        $this->number($c, 'loss_rate', 'combat', 0, 0.5, false);
        $this->int($c, 'turns', 'combat', 0, false);
        $this->turnCap($c['turns'] ?? null, 'combat.turns');
        foreach (['max_attacks', 'max_hits'] as $cap) {
            if (($c[$cap] ?? null) !== null) {
                $this->int($c, $cap, 'combat', 1);
            }
        }
        $this->number($c, 'repeat_gain', 'combat', 0, 1, false);
        $this->number($c, 'min_score_ratio', 'combat', 0, 1, false);
        $this->number($c, 'retreat', 'combat', 0.01, 1, false);
        $this->bool($c, 'leave_protection', 'combat');
        if (array_key_exists('win', $c) && !in_array($c['win'], self::FRONT_WINS, true)) {
            $this->error('combat.win', 'must be most or all');
        }
        if (array_key_exists('fronts', $c)) {
            $fronts = $c['fronts'];
            if (!is_array($fronts) || !array_is_list($fronts) || $fronts === []) {
                $this->error('combat.fronts', 'must be a list of fronts, each with attackers and defenders');
            } else {
                foreach ($fronts as $i => $front) {
                    if (!is_array($front)) {
                        $this->error("combat.fronts.$i", 'must list attackers and defenders');
                        continue;
                    }
                    $this->unitChoice($front['attackers'] ?? null, "combat.fronts.$i.attackers", $this->unitKeys);
                    $this->unitChoice($front['defenders'] ?? null, "combat.fronts.$i.defenders", $this->unitKeys);
                }
            }
        }
        if (array_key_exists('morale', $c)) {
            $m = $c['morale'];
            if (!is_array($m) || !array_is_list($m) || count($m) !== $unrestLevels
                || array_filter($m, static fn(mixed $v): bool => !is_int($v) && !is_float($v) || $v <= 0) !== []) {
                $this->error('combat.morale', 'must give a multiplier above 0 for each unrest level');
            }
        }
    }

    /**
     * Group attacks (optional, `combat.group`; defaults in ConfigRuleset::groupAttacks()): `enabled`, `types` (attack types that
     * send units, are fought at once and target empires), `window_minutes`, `min_members` (2 or more), `max_members` (null, or at
     * least `min_members`), `partners`, `nations` (needs `diplomacy.nations`), `nation_target` (strongest or each), `share` (above 0,
     * up to 1), `turns` (null, or a number of turns), `launch_early` and `cancel`. Turned on, it needs alliances.
     * @param array<string,mixed> $attackTypes @param array<string,mixed> $diplomacy
     */
    private function checkGroup(mixed $g, array $attackTypes, array $diplomacy): void
    {
        if ($g === null) {
            return;
        }
        if (!is_array($g) || ($g !== [] && array_is_list($g))) {
            $this->error('combat.group', 'must be a list of settings');
            return;
        }
        $known = ['enabled', 'types', 'window_minutes', 'min_members', 'max_members', 'partners', 'nations', 'nation_target', 'share',
            'turns', 'launch_early', 'cancel'];
        foreach (array_keys($g) as $k) {
            if (!in_array($k, $known, true)) {
                $this->error("combat.group.$k", 'is not a group attack setting (' . implode(', ', $known) . ')');
            }
        }
        foreach (['enabled', 'partners', 'nations', 'launch_early', 'cancel'] as $flag) {
            $this->bool($g, $flag, 'combat.group');
        }
        $this->int($g, 'window_minutes', 'combat.group', 1, false);
        $this->int($g, 'min_members', 'combat.group', 2, false);
        if (($g['max_members'] ?? null) !== null) {
            $this->int($g, 'max_members', 'combat.group', max(2, is_int($g['min_members'] ?? null) ? $g['min_members'] : 2));
        }
        if (($g['turns'] ?? null) !== null) {
            $this->int($g, 'turns', 'combat.group', 0);
        }
        $this->number($g, 'share', 'combat.group', 0.01, 1, false);
        if (array_key_exists('nation_target', $g) && !in_array($g['nation_target'], ['strongest', 'each'], true)) {
            $this->error('combat.group.nation_target', 'must be strongest or each');
        }
        if (array_key_exists('types', $g)) {
            if (!is_array($g['types']) || !array_is_list($g['types']) || $g['types'] === []) {
                $this->error('combat.group.types', 'must list attack types');
            } else {
                foreach ($g['types'] as $i => $t) {
                    $def = is_string($t) ? ($attackTypes[$t] ?? null) : null;
                    if (!is_array($def)) {
                        $this->error("combat.group.types.$i", 'must be a key of attack_types');
                    } elseif (($def['target'] ?? 'empires') !== 'empires' || ($def['battle'] ?? true) === false
                        || (int)($def['travel_minutes'] ?? 0) > 0) {
                        $this->error("combat.group.types.$i", 'must be an attack type that sends units, goes at once and targets empires');
                    }
                }
            }
        }
        if (($g['enabled'] ?? false) === true) {
            if (($diplomacy['alliances'] ?? true) === false) {
                $this->error('combat.group.enabled', 'needs diplomacy.alliances: the allies who pool their armies');
            }
            if (($g['nations'] ?? false) === true && (!is_array($diplomacy['nations'] ?? null) || ($diplomacy['nations']['enabled'] ?? false) !== true)) {
                $this->error('combat.group.nations', 'needs diplomacy.nations to be enabled');
            }
        }
    }

    /**
     * Auto-play (optional, for WorldCalendar): rules tried in order for a day slot with nothing planned. A rule names an
     * action and may set `below`: resource => amount, true when the empire holds less of any of them. A rule without
     * `below` always applies, so it belongs last. No rule applying means a plain tick.
     */
    private function checkAutoplay(mixed $rules, array $actionKeys, array $resKeys): void
    {
        if ($rules === null) {
            return;
        }
        if (!is_array($rules) || !array_is_list($rules)) {
            $this->error('autoplay', 'must be a list of rules');
            return;
        }
        foreach ($rules as $i => $rule) {
            $p = "autoplay.$i";
            if (!is_array($rule)) {
                $this->error($p, 'must be a list of settings');
                continue;
            }
            if (!in_array($rule['action'] ?? null, $actionKeys, true)) {
                $this->error("$p.action", 'must name an action');
            }
            if (array_key_exists('below', $rule)) {
                $this->amounts($rule['below'], "$p.below", $resKeys);
            }
        }
    }

    /**
     * Meters (optional): key => start, and optionally min (0), max (100), toward and drift (moved toward `toward` by
     * up to drift per tick), hungry and unpaid (the change in a tick when the empire goes hungry or leaves upkeep
     * unpaid; usually below 0).
     * @param array<string,array<string,mixed>> $meters
     */
    private function checkMeters(array $meters): void
    {
        foreach ($meters as $k => $m) {
            $p = "meters.$k";
            foreach (['start' => true, 'min' => false, 'max' => false, 'toward' => false, 'hungry' => false, 'unpaid' => false] as $key => $required) {
                $this->number($m, $key, $p, -1e12, null, $required);
            }
            $this->number($m, 'drift', $p, 0, null, false);
            $min = $m['min'] ?? 0;
            $max = $m['max'] ?? 100;
            if (!is_int($min) && !is_float($min) || !is_int($max) && !is_float($max)) {
                continue;
            }
            if ($min >= $max) {
                $this->error($p, 'needs min below max');
                continue;
            }
            foreach (['start', 'toward'] as $key) {
                $v = $m[$key] ?? null;
                if ((is_int($v) || is_float($v)) && ($v < $min || $v > $max)) {
                    $this->error("$p.$key", 'must be from min to max');
                }
            }
        }
    }

    /**
     * One ruleset action (optional section ruleset_actions): params (target, item, amount), items (when it takes an
     * item), max_amount, turns (a number, or [lowest, highest]), cost, in_protection, on_out, queue ('nightly', which needs
     * nightly.hour, or minutes), page, and for ConfigRuleset::perform(): gives, meters, effects, news.
     */
    private function checkRulesetAction(array $a, string $p, array $resKeys, array $meterKeys, array $producible, bool $nightly): void
    {
        if (array_key_exists('kind', $a) && (!is_string($a['kind']) || preg_match(self::ITEM_KEY, $a['kind']) !== 1)) {
            $this->error("$p.kind", 'must be a key, such as research');
        }
        if (array_key_exists('requires', $a) && $a['requires'] !== 'war') {
            $this->error("$p.requires", 'must be war');
        }
        $params = $a['params'] ?? [];
        if (!is_array($params) || !array_is_list($params) || array_diff($params, self::ACTION_PARAMS) !== []
            || count(array_unique($params)) !== count($params)) {
            $this->error("$p.params", 'must list some of ' . implode(', ', self::ACTION_PARAMS));
            $params = [];
        }
        if (in_array('item', $params, true) || array_key_exists('items', $a)) {
            $items = $a['items'] ?? null;
            if (!in_array('item', $params, true) || !is_array($items) || $items === [] || !array_is_list($items)
                || array_filter($items, static fn(mixed $i): bool => !is_string($i) || preg_match(self::ITEM_KEY, $i) !== 1) !== []) {
                $this->error("$p.items", 'must list the keys an item may be, with item among the params');
            }
        }
        $this->int($a, 'max_amount', $p, 1, false);
        $turns = $a['turns'] ?? 1;
        if (is_array($turns)) {
            if (!array_is_list($turns) || count($turns) !== 2 || !is_int($turns[0]) || !is_int($turns[1])
                || $turns[0] < 0 || $turns[0] > $turns[1]) {
                $this->error("$p.turns", 'must be a number of turns, or [lowest, highest]');
            }
        } else {
            $this->int($a, 'turns', $p, 0, false);
        }
        $this->turnCap($turns, "$p.turns");
        $this->amounts($a['cost'] ?? [], "$p.cost", $resKeys);
        $this->amounts($a['gives'] ?? [], "$p.gives", $resKeys);
        $this->changes($a['meters'] ?? [], "$p.meters", $meterKeys);
        $this->timedEffects($a['effects'] ?? [], "$p.effects", $producible, $resKeys);
        $this->bool($a, 'in_protection', $p);
        $this->bool($a, 'on_out', $p);
        if (($a['on_out'] ?? false) === true && !in_array('target', $params, true)) {
            $this->error("$p.on_out", 'needs target among the params');
        }
        $this->bool($a, 'news', $p);
        if (array_key_exists('page', $a) && (!is_string($a['page']) || preg_match(self::ITEM_KEY, $a['page']) !== 1)) {
            $this->error("$p.page", 'must be a short lowercase word');
        }
        $queue = $a['queue'] ?? null;
        if ($queue === 'nightly') {
            if (!$nightly) {
                $this->error("$p.queue", 'needs nightly.hour to wait for the nightly run');
            }
        } elseif ($queue !== null) {
            $this->int($a, 'queue', $p, 1, true, 43200);
        }
    }

    /**
     * Empire settings (optional): key => kind shares (targets, rest, start), rate (min, max, start) or choice
     * (options => modifiers).
     * @return array<string,array<string,mixed>> the settings that look sound, for checking `mix`
     */
    private function checkEmpireSettings(mixed $s, array $producible, array $resKeys): array
    {
        if ($s === null) {
            return [];
        }
        if (!is_array($s)) {
            $this->error('empire_settings', 'must be a list of settings');
            return [];
        }
        $ok = [];
        foreach ($s as $k => $d) {
            $p = "empire_settings.$k";
            if (!is_string($k) || preg_match(self::ITEM_KEY, $k) !== 1 || !is_array($d)) {
                $this->error($p, 'must be a key with a list of settings');
                continue;
            }
            switch ($d['kind'] ?? null) {
                case 'shares':
                    $targets = $d['targets'] ?? null;
                    if (!is_array($targets) || $targets === [] || !array_is_list($targets)) {
                        $this->error("$p.targets", 'must list what the shares go to');
                        break;
                    }
                    $this->keyList($targets, "$p.targets", $producible);
                    if (!in_array($d['rest'] ?? null, $producible, true) || in_array($d['rest'], $targets, true)) {
                        $this->error("$p.rest", 'must name what gets the rest, not one of the targets');
                    }
                    $start = $d['start'] ?? [];
                    $this->amounts($start, "$p.start", $targets);
                    if (is_array($start) && (array_sum(array_map('floatval', $start)) > 100
                        || array_filter($start, static fn(mixed $v): bool => !is_int($v) || $v > 100) !== [])) {
                        $this->error("$p.start", 'must give whole percents adding up to at most 100');
                    }
                    $ok[$k] = $d;
                    break;
                case 'rate':
                    $this->int($d, 'min', $p, PHP_INT_MIN);
                    $this->int($d, 'max', $p, PHP_INT_MIN);
                    if (is_int($d['min'] ?? null) && is_int($d['max'] ?? null)) {
                        if ($d['min'] > $d['max']) {
                            $this->error($p, 'needs min <= max');
                        } elseif (array_key_exists('start', $d)
                            && (!is_int($d['start']) || $d['start'] < $d['min'] || $d['start'] > $d['max'])) {
                            $this->error("$p.start", 'must be a whole number from min to max');
                        }
                    }
                    break;
                case 'choice':
                    $options = $d['options'] ?? null;
                    if (!is_array($options) || $options === [] || array_is_list($options)) {
                        $this->error("$p.options", 'must list the options, each with its modifiers');
                        break;
                    }
                    foreach ($options as $o => $def) {
                        if (!is_string($o) || preg_match(self::ITEM_KEY, $o) !== 1 || !is_array($def)) {
                            $this->error("$p.options.$o", 'must be a key with a list of settings');
                            continue;
                        }
                        $this->modifiers($def['modifiers'] ?? [], "$p.options.$o.modifiers", $producible, $resKeys);
                    }
                    break;
                default:
                    $this->error("$p.kind", 'must be shares, rate or choice');
            }
        }
        return $ok;
    }

    /**
     * A `mix` on a land type, building or job: a shares setting that splits its output, so what it produces must be
     * the setting's targets and rest.
     * @param array<string,mixed> $def @param array<string,array<string,mixed>> $settings
     */
    private function mix(array $def, string $p, array $settings): void
    {
        if (!array_key_exists('mix', $def)) {
            return;
        }
        $s = is_string($def['mix']) ? $settings[$def['mix']] ?? null : null;
        if ($s === null) {
            $this->error("$p.mix", 'must name a shares setting in empire_settings');
            return;
        }
        $allowed = [...$s['targets'], $s['rest']];
        foreach (array_keys(is_array($def['produces'] ?? null) ? $def['produces'] : []) as $k) {
            if (!in_array($k, $allowed, true)) {
                $this->error("$p.produces.$k", "is not one of {$def['mix']}'s targets or its rest");
            }
        }
    }

    /**
     * A ruleset action's `convert` (optional): from (a land type), to (a land type, or item: the one the player picks
     * from the action's items, all land types) and acres or share a use.
     * @param list<string> $landKeys
     */
    private function checkConvert(array $a, string $p, array $landKeys): void
    {
        if (!array_key_exists('convert', $a)) {
            return;
        }
        $c = $a['convert'];
        if (!is_array($c)) {
            $this->error("$p.convert", 'must be a list of settings');
            return;
        }
        if (!in_array($c['from'] ?? null, $landKeys, true)) {
            $this->error("$p.convert.from", 'must name a land type');
        }
        $to = $c['to'] ?? null;
        if ($to === 'item') {
            $items = is_array($a['items'] ?? null) ? $a['items'] : [];
            if ($items === [] || array_diff($items, $landKeys) !== []) {
                $this->error("$p.convert.to", 'item needs the action\'s items to be land types');
            }
        } elseif (!in_array($to, $landKeys, true) || $to === ($c['from'] ?? null)) {
            $this->error("$p.convert.to", 'must name another land type, or item');
        }
        if (array_key_exists('acres', $c) === array_key_exists('share', $c)) {
            $this->error("$p.convert", 'needs acres or share, not both');
        } elseif (array_key_exists('acres', $c)) {
            $this->int($c, 'acres', "$p.convert", 1);
        } else {
            $this->number($c, 'share', "$p.convert", 0.01, 1);
        }
    }

    /** The nightly run (optional): hour (0-23, UTC) and tick (true: the run is one plain tick). */
    private function checkNightly(mixed $n): void
    {
        if ($n === null) {
            return;
        }
        if (!is_array($n)) {
            $this->error('nightly', 'must be a list of settings');
            return;
        }
        $this->int($n, 'hour', 'nightly', 0, true, 23);
        $this->bool($n, 'tick', 'nightly');
    }

    /**
     * Military settings (optional): buy (false: units come only from production, never from training), and market:
     * unit => how many the whole round may train a day.
     */
    private function checkMilitary(mixed $m): void
    {
        if ($m === null) {
            return;
        }
        if (!is_array($m)) {
            $this->error('military', 'must be a list of settings');
            return;
        }
        $this->bool($m, 'buy', 'military');
        $market = $m['market'] ?? null;
        if ($market === null) {
            return;
        }
        if (!is_array($market) || $market === []) {
            $this->error('military.market', 'must be a list of unit => how many the round may train a day');
            return;
        }
        foreach ($market as $unit => $supply) {
            if (!in_array((string)$unit, $this->unitKeys, true)) {
                $this->error("military.market.$unit", 'is not a unit');
            }
            $this->int($market, (string)$unit, 'military.market', 0);
        }
    }

    /**
     * The daily cap on ops (optional): per_day across all ops, and exempt: the ops that do not count.
     * @param list<string> $opKeys
     */
    private function checkOpLimits(mixed $l, array $opKeys): void
    {
        if ($l === null) {
            return;
        }
        if (!is_array($l)) {
            $this->error('op_limits', 'must be a list of settings');
            return;
        }
        $this->int($l, 'per_day', 'op_limits', 1);
        $this->keyList($l['exempt'] ?? [], 'op_limits.exempt', $opKeys);
    }

    /**
     * How computer players play (optional): `strategy` (the name of a class in the ruleset's src/), `aggression`, `personalities`
     * (each with its own `aggression` and `priorities`), `build_order`, `unit_order`, `actions` (a hint for an action) and `names`
     * (docs/RULESETS.md#computer-players).
     * @param list<string> $buildingKeys @param list<string> $unitKeys
     * @param list<string> $focusKeys the keys of `actions` @param list<string> $ownKeys the keys of `ruleset_actions`
     * @param list<string> $targetKeys the keys of the ruleset's own actions that take a target
     * @param array<array-key,mixed> $settingDefs the ruleset's `empire_settings` @param ?array<array-key,mixed> $taxRange `population.tax_rate`
     */
    private function checkComputer(mixed $c, array $buildingKeys, array $unitKeys, array $focusKeys, array $ownKeys, array $targetKeys,
        array $settingDefs = [], ?array $taxRange = null): void
    {
        if ($c === null) {
            return;
        }
        if (!is_array($c) || ($c !== [] && array_is_list($c))) {
            $this->error('computer', 'must be a list of settings');
            return;
        }
        foreach (array_keys($c) as $key) {
            if (!in_array($key, ['strategy', 'aggression', 'tax', 'settings', 'personalities', 'build_order', 'unit_order', 'names', 'actions'], true)) {
                $this->error("computer.$key", 'is not a known setting');
            }
        }
        if (array_key_exists('strategy', $c) && (!is_string($c['strategy']) || preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/', $c['strategy']) !== 1)) {
            $this->error('computer.strategy', 'must be the name of a class in the ruleset\'s src/ folder (letters and digits, starting with a capital)');
        }
        $this->number($c, 'aggression', 'computer', 0.0, 3.0, false);
        if (array_key_exists('tax', $c)) {
            $min = is_int($taxRange['min'] ?? null) ? $taxRange['min'] : null;
            $max = is_int($taxRange['max'] ?? null) ? $taxRange['max'] : null;
            if ($min === null || $max === null) {
                $this->error('computer.tax', 'needs population.tax_rate: the ruleset has no tax rate to aim for');
            } elseif (!is_int($c['tax']) || $c['tax'] < $min || $c['tax'] > $max) {
                $this->error('computer.tax', "must be a whole number from $min to $max (the tax rate's range)");
            }
        }
        if (array_key_exists('settings', $c)) {
            $this->checkComputerSettings($c['settings'], $settingDefs);
        }
        if (array_key_exists('personalities', $c)) {
            if (!is_array($c['personalities']) || ($c['personalities'] !== [] && array_is_list($c['personalities']))) {
                $this->error('computer.personalities', 'must map personalities to settings');
            } else {
                foreach ($c['personalities'] as $name => $p) {
                    if (!in_array($name, ComputerSettings::PERSONALITIES, true)) {
                        $this->error("computer.personalities.$name", 'is not a personality (' . implode(', ', ComputerSettings::PERSONALITIES) . ')');
                        continue;
                    }
                    if (!is_array($p)) {
                        $this->error("computer.personalities.$name", 'must be a list of settings');
                        continue;
                    }
                    $this->number($p, 'aggression', "computer.personalities.$name", 0.0, 3.0, false);
                    foreach ($p['priorities'] ?? [] as $activity => $weight) {
                        if (!in_array($activity, EmpireStrategy::ACTIVITIES, true)) {
                            $this->error("computer.personalities.$name.priorities.$activity", 'is not an activity (' . implode(', ', EmpireStrategy::ACTIVITIES) . ')');
                        } elseif (!is_int($weight) && !is_float($weight) || $weight < 0 || $weight > 10) {
                            $this->error("computer.personalities.$name.priorities.$activity", 'must be a number from 0 to 10');
                        }
                    }
                    foreach (array_keys($p) as $key) {
                        if (!in_array($key, ['aggression', 'priorities'], true)) {
                            $this->error("computer.personalities.$name.$key", 'is not a known setting');
                        }
                    }
                }
            }
        }
        foreach (['build_order' => $buildingKeys, 'unit_order' => $unitKeys] as $list => $allowed) {
            if (array_key_exists($list, $c)) {
                $this->keyList($c[$list], "computer.$list", $allowed);
            }
        }
        if (array_key_exists('actions', $c)) {
            $this->checkComputerActions($c['actions'], array_merge($focusKeys, $ownKeys, EmpireStrategy::MOVES), $targetKeys);
        }
        if (array_key_exists('names', $c)) {
            $names = $c['names'];
            if (!is_array($names)) {
                $this->error('computer.names', 'must list `players` and `empires` words');
                return;
            }
            foreach ($names as $kind => $words) {
                $rule = $kind === 'players' ? '/^[A-Za-z0-9]{2,12}$/' : ($kind === 'empires' ? EmpireService::NAME_PATTERN : null);
                if ($rule === null) {
                    $this->error("computer.names.$kind", 'is not a known list (players, empires)');
                    continue;
                }
                if (!is_array($words) || !array_is_list($words)) {
                    $this->error("computer.names.$kind", 'must be a list of words');
                    continue;
                }
                foreach ($words as $i => $w) {
                    if (!is_string($w) || preg_match($rule, $w) !== 1 || str_contains($w, '  ')) {
                        $this->error("computer.names.$kind.$i", $kind === 'players' ? 'must be 2 to 12 letters or digits'
                            : 'must be a name an empire may have (3 to 32 letters, digits, spaces, dots, dashes or apostrophes)');
                    }
                }
            }
        }
    }

    /**
     * `computer.settings`: what computer players set an empire setting to, by the setting's key (a key of `empire_settings`): a whole number
     * within a rate's bounds, the key of one of a choice's options, or for shares a map of target => whole percent adding up to at most 100.
     * @param array<array-key,mixed> $defs the ruleset's `empire_settings`
     */
    private function checkComputerSettings(mixed $settings, array $defs): void
    {
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            $this->error('computer.settings', 'must map settings to values');
            return;
        }
        foreach ($settings as $key => $value) {
            $p = "computer.settings.$key";
            $def = $defs[$key] ?? null;
            if (!is_array($def)) {
                $this->error($p, 'is not a setting of the ruleset (a key of empire_settings)');
                continue;
            }
            switch ($def['kind'] ?? null) {
                case 'rate':
                    if (!is_int($value) || (is_int($def['min'] ?? null) && $value < $def['min']) || (is_int($def['max'] ?? null) && $value > $def['max'])) {
                        $this->error($p, 'must be a whole number within the setting\'s min and max');
                    }
                    break;
                case 'choice':
                    if (!is_string($value) || !isset($def['options'][$value])) {
                        $this->error($p, 'must be the key of one of the setting\'s options');
                    }
                    break;
                case 'shares':
                    $ok = is_array($value) && ($value === [] || !array_is_list($value)) && array_sum(array_map('intval', $value)) <= 100;
                    foreach ($ok ? $value : [] as $target => $n) {
                        $ok = $ok && is_int($n) && $n >= 0 && $n <= 100 && in_array($target, (array)($def['targets'] ?? []), true);
                    }
                    if (!$ok) {
                        $this->error($p, 'must map the setting\'s targets to whole percents adding up to at most 100');
                    }
                    break;
            }
        }
    }

    /**
     * `computer.actions`: a hint for an action by key (a focus action, one of `ruleset_actions` or one of the engine's own, EmpireStrategy::MOVES): `weight` (a number from 0
     * to 10; 0 means never), `target` (rival, ally or any: only for an own action that takes a target) and `never` (true or false).
     * @param list<string> $actionKeys @param list<string> $targetKeys
     */
    private function checkComputerActions(mixed $hints, array $actionKeys, array $targetKeys): void
    {
        if (!is_array($hints) || ($hints !== [] && array_is_list($hints))) {
            $this->error('computer.actions', 'must map actions to hints');
            return;
        }
        foreach ($hints as $key => $hint) {
            $p = "computer.actions.$key";
            if (!in_array((string)$key, $actionKeys, true)) {
                $this->error($p, 'is not an action of the ruleset (a key of actions or ruleset_actions, or one of ' . implode(', ', EmpireStrategy::MOVES) . ')');
                continue;
            }
            if (!is_array($hint)) {
                $this->error($p, 'must be a list of settings');
                continue;
            }
            foreach (array_keys($hint) as $name) {
                if (!in_array($name, ['weight', 'target', 'never'], true)) {
                    $this->error("$p.$name", 'is not a known setting');
                }
            }
            $this->number($hint, 'weight', $p, 0.0, 10.0, false);
            $this->bool($hint, 'never', $p);
            if (array_key_exists('target', $hint)) {
                if (!in_array($hint['target'], EmpireStrategy::TARGETS, true)) {
                    $this->error("$p.target", 'must be one of ' . implode(', ', EmpireStrategy::TARGETS));
                } elseif (!in_array((string)$key, $targetKeys, true)) {
                    $this->error("$p.target", 'is only for an action of ruleset_actions that takes a target');
                }
            }
        }
    }

    /** @param list<string> $meterKeys */
    private function checkUnrest(mixed $u, array $meterKeys): void
    {
        $levels = is_array($u) ? ($u['levels'] ?? null) : null;
        if (!is_array($levels) || $levels === [] || !array_is_list($levels)) {
            $this->error('unrest.levels', 'must list the levels from best to worst');
            return;
        }
        foreach ($levels as $i => $level) {
            if (!is_string($level) || preg_match(self::ITEM_KEY, $level) !== 1) {
                $this->error("unrest.levels.$i", 'must be a short lowercase key');
            }
        }
        if (count(array_unique($levels, SORT_REGULAR)) !== count($levels)) {
            $this->error('unrest.levels', 'has a level twice');
        }
        if (!array_key_exists('meter', $u)) {
            return;
        }
        if (!in_array($u['meter'], $meterKeys, true)) {
            $this->error('unrest.meter', 'must name a meter');
        }
        $t = $u['thresholds'] ?? null;
        $ok = is_array($t) && array_is_list($t) && count($t) === count($levels) - 1;
        foreach ($ok ? $t : [] as $i => $v) {
            $ok = $ok && (is_int($v) || is_float($v)) && ($i === 0 || $v < $t[$i - 1]);
        }
        if (!$ok) {
            $this->error('unrest.thresholds', 'must give, from the best level down, the lowest meter value for each level but the last');
        }
    }

    private function checkScore(mixed $s, array $resKeys, array $unitKeys, array $buildingKeys): void
    {
        if (!is_array($s)) {
            $this->error('score', 'is missing');
            return;
        }
        $this->number($s, 'land', 'score', 0, null, false);
        $this->number($s, 'population', 'score', 0, null, false);
        $this->amounts($s['resources'] ?? [], 'score.resources', $resKeys);
        $this->amounts($s['units'] ?? [], 'score.units', $unitKeys);
        $this->amounts($s['buildings'] ?? [], 'score.buildings', $buildingKeys);
    }

    /** A job's skill: start, max (above 0), first_start and rise, with start and first_start no more than max. */
    private function checkSkill(mixed $s, string $p): void
    {
        if (!is_array($s)) {
            $this->error($p, 'must be a list of settings');
            return;
        }
        $this->number($s, 'start', $p, 0);
        $this->number($s, 'max', $p, 0.0001);
        $this->number($s, 'first_start', $p, 0, null, false);
        $this->number($s, 'rise', $p, 0, null, false);
        $max = $s['max'] ?? null;
        foreach (['start', 'first_start'] as $k) {
            if ((is_int($max) || is_float($max)) && (is_int($s[$k] ?? null) || is_float($s[$k] ?? null)) && $s[$k] > $max) {
                $this->error("$p.$k", 'must be no more than max');
            }
        }
        foreach (array_keys($s) as $k) {
            if (!in_array($k, ['start', 'max', 'first_start', 'rise'], true)) {
                $this->error("$p.$k", 'is not a known setting');
            }
        }
    }

    private function checkConstruction(mixed $c): void
    {
        if ($c === null) {
            return;
        }
        if (!is_array($c)) {
            $this->error('construction', 'must be a list of settings');
            return;
        }
        $this->int($c, 'slots', 'construction', 1, false);
        $this->number($c, 'refund', 'construction', 0, 1, false);
        foreach (array_keys($c) as $k) {
            if (!in_array($k, ['slots', 'refund'], true)) {
                $this->error("construction.$k", 'is not a known setting');
            }
        }
    }

    /** Upkeep debt (optional): `due_share` (above 0, up to 1; default 1) and `interest` (0 to 1 a day; default 0). */
    /** An attack type with `target: raiders`: it takes loot, is fought at once, and needs camps to raid. */
    private function checkRaidType(array $a, string $p, array $c, ?TurnModel $model): void
    {
        if (($a['takes'] ?? null) !== 'loot') {
            $this->error("$p.takes", 'must be loot on an attack type that targets raiders');
        }
        if (!isset($c['raiders'])) {
            $this->error("$p.target", 'can be raiders only in a game with a raiders section');
        }
        foreach (['travel_minutes', 'captured'] as $k) {
            if (isset($a[$k])) {
                $this->error("$p.$k", 'is not allowed on an attack type that targets raiders');
            }
        }
        if ($model === TurnModel::WorldCalendar) {
            $this->error("$p.target", 'can not be raiders in a WorldCalendar game yet');
        }
    }

    /**
     * The `raiders` section: camps with military units, loot (resources) and land, an optional refill every so many
     * hours and an optional cap on each.
     * @param list<int|string> $military the military unit keys @param list<int|string> $resKeys @param list<int|string> $landKeys
     * @param array<string,mixed> $attackTypes the attack types, for a strike's battle
     */
    private function checkRaiders(mixed $r, array $military, array $resKeys, array $landKeys, array $attackTypes = []): void
    {
        if ($r === null) {
            return;
        }
        if (!is_array($r) || !is_array($r['camps'] ?? null) || $r['camps'] === []) {
            $this->error('raiders', 'must list its camps');
            return;
        }
        foreach (array_diff(array_keys($r), ['camps']) as $k) {
            $this->error("raiders.$k", 'is not a known setting');
        }
        foreach ($r['camps'] as $k => $camp) {
            $p = "raiders.camps.$k";
            if (!is_array($camp)) {
                $this->error($p, 'must be a list of settings');
                continue;
            }
            foreach (array_diff(array_keys($camp), ['units', 'loot', 'land', 'refill', 'cap', 'strike']) as $x) {
                $this->error("$p.$x", 'is not a known setting');
            }
            if (!is_array($camp['units'] ?? null) || $camp['units'] === []) {
                $this->error("$p.units", 'must list the military units the camp starts with');
            }
            $this->campAmounts($camp, $p, $military, $resKeys, $landKeys);
            if (isset($camp['refill'])) {
                if (!is_array($camp['refill'])) {
                    $this->error("$p.refill", 'must be a list of settings');
                } else {
                    $this->int($camp['refill'], 'every', "$p.refill", 1, true, 720);
                    $this->campAmounts($camp['refill'], "$p.refill", $military, $resKeys, $landKeys, ['every']);
                }
            }
            if (isset($camp['strike'])) {
                $this->checkStrike($camp['strike'], "$p.strike", $attackTypes);
            }
            if (isset($camp['cap'])) {
                if (!is_array($camp['cap'])) {
                    $this->error("$p.cap", 'must be a list of settings');
                } else {
                    $this->campAmounts($camp['cap'], "$p.cap", $military, $resKeys, $landKeys, []);
                }
            }
        }
    }

    /**
     * One side's own treaty terms: `modifiers` (added to the shared ones), `defend`, `covert` and `shares` (in place of
     * the shared ones), and `tribute`, a share of its income paid to the other side each tick (a number, or resource =>
     * share).
     * @param list<int|string> $producible @param list<int|string> $resKeys @param list<string> $military
     * @param list<string> $kinds the ruleset actions' kinds
     */
    private function checkTreatySide(mixed $s, string $p, array $producible, array $resKeys, array $military, array $kinds): void
    {
        if (!is_array($s)) {
            $this->error($p, 'must be a list of settings');
            return;
        }
        foreach (array_diff(array_keys($s), ['modifiers', 'defend', 'covert', 'tribute', 'shares']) as $x) {
            $this->error("$p.$x", 'is not a known setting');
        }
        $this->modifiers($s['modifiers'] ?? [], "$p.modifiers", $producible, $resKeys);
        $this->checkDefend($s, $p, $military);
        $this->checkShares($s['shares'] ?? null, "$p.shares", $kinds);
        $this->number($s, 'covert', $p, 0, 1, false);
        $tribute = $s['tribute'] ?? null;
        if (is_array($tribute)) {
            foreach ($tribute as $res => $share) {
                if (!in_array($res, $resKeys, true)) {
                    $this->error("$p.tribute.$res", 'is not a resource');
                }
                $this->number($tribute, (string)$res, "$p.tribute", 0, 1);
            }
        } elseif ($tribute !== null) {
            $this->number($s, 'tribute', $p, 0, 1);
        }
    }

    /**
     * A treaty type's `custom` bounds: term (defend, covert, tribute, binding_hours) => [lowest, highest], within which
     * the proposer sets each.
     */
    private function checkCustom(mixed $c, string $p): void
    {
        if ($c === null) {
            return;
        }
        if (!is_array($c) || $c === []) {
            $this->error($p, 'must be a list of term => [lowest, highest]');
            return;
        }
        foreach ($c as $term => $range) {
            $max = $term === 'binding_hours' ? 720 : 1;
            if (!in_array($term, ['defend', 'covert', 'tribute', 'binding_hours'], true)) {
                $this->error("$p.$term", 'is not a term a proposer may set (defend, covert, tribute, binding_hours)');
            } elseif (!is_array($range) || !array_is_list($range) || count($range) !== 2
                || array_filter($range, static fn(mixed $v): bool => !is_int($v) && !is_float($v)) !== []
                || $range[0] < 0 || $range[0] > $range[1] || $range[1] > $max) {
                $this->error("$p.$term", "must be [lowest, highest] from 0 to $max");
            }
        }
    }

    /**
     * A treaty's (or one side's) `defend`: one share of every military unit, or military unit => share.
     * @param array<string,mixed> $t @param list<string> $military
     */
    private function checkDefend(array $t, string $p, array $military): void
    {
        if (!is_array($t['defend'] ?? null)) {
            $this->number($t, 'defend', $p, 0, 1, false);
            return;
        }
        foreach ($t['defend'] as $unit => $share) {
            if (!in_array((string)$unit, $military, true)) {
                $this->error("$p.defend.$unit", 'is not a military unit');
            }
            $this->number($t['defend'], (string)$unit, "$p.defend", 0, 1);
        }
    }

    /**
     * A treaty's (or one side's) `shares`: ruleset action kind => the share of what a partner gains from such an action
     * that is added to this side.
     * @param list<string> $kinds
     */
    private function checkShares(mixed $s, string $p, array $kinds): void
    {
        if ($s === null) {
            return;
        }
        if (!is_array($s) || $s === []) {
            $this->error($p, 'must be a list of action kind => share');
            return;
        }
        foreach ($s as $kind => $share) {
            if (!in_array((string)$kind, $kinds, true)) {
                $this->error("$p.$kind", 'is not the kind of any ruleset action');
            }
            $this->number($s, (string)$kind, $p, 0, 1);
        }
    }

    /**
     * A camp's `strike`: the attack type whose battle it fights (one on empires, with a battle), a daily `chance`, the
     * `share` it takes of what `takes` names (resources and/or land), and the optional `grudge`, `keep` and `grow`.
     * @param array<string,mixed> $attackTypes
     */
    private function checkStrike(mixed $s, string $p, array $attackTypes): void
    {
        if (!is_array($s)) {
            $this->error($p, 'must be a list of settings');
            return;
        }
        foreach (array_diff(array_keys($s), ['attack', 'chance', 'share', 'takes', 'grudge', 'keep', 'grow']) as $x) {
            $this->error("$p.$x", 'is not a known setting');
        }
        $type = $attackTypes[$s['attack'] ?? ''] ?? null;
        if (!is_array($type) || ($type['target'] ?? 'empires') !== 'empires' || ($type['battle'] ?? true) === false) {
            $this->error("$p.attack", 'must name an attack type on empires, with a battle');
        }
        $this->number($s, 'chance', $p, 0, 1);
        $this->number($s, 'share', $p, 0, 1);
        $this->number($s, 'grudge', $p, 0, 1, false);
        $this->number($s, 'keep', $p, 0, 1, false);
        $this->number($s, 'grow', $p, 0, 10, false);
        $takes = $s['takes'] ?? ['resources'];
        if (!is_array($takes) || $takes === [] || array_diff($takes, ['resources', 'land']) !== []) {
            $this->error("$p.takes", 'must list resources, land or both');
        }
    }

    /**
     * A camp's (or its refill's or cap's) units, loot and land, each a map of whole numbers of 0 or more.
     * @param list<int|string> $units @param list<int|string> $resKeys @param list<int|string> $landKeys
     * @param ?list<string> $others the other keys allowed beside units, loot and land (null: not checked here)
     */
    private function campAmounts(array $a, string $p, array $units, array $resKeys, array $landKeys, ?array $others = null): void
    {
        if ($others !== null) {
            foreach (array_diff(array_keys($a), ['units', 'loot', 'land', ...$others]) as $x) {
                $this->error("$p.$x", 'is not a known setting');
            }
        }
        foreach (['units' => $units, 'loot' => $resKeys, 'land' => $landKeys] as $k => $allowed) {
            if (!array_key_exists($k, $a)) {
                continue;
            }
            $this->amounts($a[$k], "$p.$k", $allowed);
            foreach (is_array($a[$k]) ? $a[$k] : [] as $item => $n) {
                if (!is_int($n)) {
                    $this->error("$p.$k.$item", 'must be a whole number');
                }
            }
        }
    }

    private function checkUpkeep(mixed $u): void
    {
        if ($u === null) {
            return;
        }
        if (!is_array($u)) {
            $this->error('upkeep', 'must be a list of settings');
            return;
        }
        $this->number($u, 'due_share', 'upkeep', 0.0001, 1, false);
        $this->number($u, 'interest', 'upkeep', 0, 1, false);
        foreach (array_keys($u) as $k) {
            if (!in_array($k, ['due_share', 'interest'], true)) {
                $this->error("upkeep.$k", 'is not a known setting');
            }
        }
    }

    /**
     * The shared tax (optional), paid into a round pool: `pool`, `of` (`income`, the default, or `upkeep`), `rate`,
     * `min` and `max` (0 to 1, around the rate), `drift`, `payout` (0 to 1; default 1) and `weight`.
     * @param array<string,mixed> $pools @param array<string,mixed> $c the whole config
     */
    private function checkSharedTax(mixed $t, array $pools, array $c): void
    {
        if ($t === null) {
            return;
        }
        if (!is_array($t)) {
            $this->error('shared_tax', 'must be a list of settings');
            return;
        }
        $pool = $pools[$t['pool'] ?? ''] ?? null;
        if (!is_array($pool)) {
            $this->error('shared_tax.pool', 'must be one of the round pools');
        }
        $of = $t['of'] ?? 'income';
        if (!in_array($of, ['income', 'upkeep'], true)) {
            $this->error('shared_tax.of', 'must be income or upkeep');
        } elseif ($of === 'income' && is_array($pool)) {
            $money = null;
            foreach ($c['resources'] ?? [] as $k => $r) {
                if (($r['role'] ?? null) === 'money') {
                    $money = $k;
                }
            }
            if ($money === null || ($pool['resource'] ?? null) !== $money || !isset($c['population'])) {
                $this->error('shared_tax.pool', 'must hold the money resource for a tax of income (and the game needs people)');
            }
        }
        $this->number($t, 'rate', 'shared_tax', 0, 1);
        $this->number($t, 'min', 'shared_tax', 0, 1, false);
        $this->number($t, 'max', 'shared_tax', 0, 1, false);
        $this->number($t, 'drift', 'shared_tax', 0, 1, false);
        $this->number($t, 'payout', 'shared_tax', 0, 1, false);
        $rate = is_int($t['rate'] ?? null) || is_float($t['rate'] ?? null) ? $t['rate'] : 0;
        if (is_numeric($t['min'] ?? null) && $t['min'] > $rate || is_numeric($t['max'] ?? null) && $t['max'] < $rate) {
            $this->error('shared_tax.rate', 'must lie between min and max');
        }
        if (!in_array($t['weight'] ?? 'equal', ['equal', 'land', 'population'], true)) {
            $this->error('shared_tax.weight', 'must be equal, land or population');
        }
        foreach (array_keys($t) as $k) {
            if (!in_array($k, ['pool', 'of', 'rate', 'min', 'max', 'drift', 'payout', 'weight'], true)) {
                $this->error("shared_tax.$k", 'is not a known setting');
            }
        }
    }

    private function checkNetworth(mixed $n, array $landKeys, array $resKeys, array $unitKeys, array $buildingKeys, array $jobKeys): void
    {
        if ($n === null) {
            return;
        }
        if (!is_array($n)) {
            $this->error('networth', 'must be a list of weights');
            return;
        }
        $this->number($n, 'land', 'networth', 0, null, false);
        $this->number($n, 'population', 'networth', 0, null, false);
        foreach (['land_types' => $landKeys, 'resources' => $resKeys, 'units' => $unitKeys, 'buildings' => $buildingKeys,
            'workers' => $jobKeys] as $field => $keys) {
            $this->amounts($n[$field] ?? [], "networth.$field", $keys);
        }
        foreach (array_keys($n) as $k) {
            if (!in_array($k, ['land', 'population', 'land_types', 'resources', 'units', 'buildings', 'workers'], true)) {
                $this->error("networth.$k", 'is not a known setting');
            }
        }
    }

    /** @param array<string,list<int|string>> $fields field => its item keys */
    private function checkRankingColumns(mixed $cols, array $fields): void
    {
        if ($cols === null) {
            return;
        }
        if (!is_array($cols)) {
            $this->error('ranking_columns', 'must be a list of columns');
            return;
        }
        foreach ($cols as $key => $source) {
            $p = "ranking_columns.$key";
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1 || in_array($key, ['rank', 'name', 'score'], true)) {
                $this->error($p, 'needs a key of lower-case letters, digits and _, other than rank, name and score');
            }
            [$field, $item] = array_pad(explode('.', is_string($source) ? $source : '', 2), 2, null);
            $ok = is_string($source) && (in_array($source, ['land', 'population', 'networth', 'units', 'buildings', 'workers'], true)
                || ($item !== null && in_array($item, array_map('strval', $fields[$field] ?? []), true)));
            if (!$ok) {
                $this->error($p, 'must be land, population, networth, units, buildings, workers, or <field>.<key> for a known item');
            }
        }
    }

    // ---------------------------------------------------------------- building blocks

    /** @return array<string,array<string,mixed>> the section's entries (empty when missing and optional) */
    private function section(array $c, string $name, bool $required, string $prefix = ''): array
    {
        $s = $c[$name] ?? null;
        if ($s === null) {
            if ($required) {
                $this->error($prefix . $name, 'is missing');
            }
            return [];
        }
        if (!is_array($s) || ($required && $s === [])) {
            $this->error($prefix . $name, $required ? 'must list at least one entry' : 'must be a list of entries');
            return [];
        }
        $out = [];
        foreach ($s as $k => $entry) {
            if (!is_string($k) || preg_match(self::ITEM_KEY, $k) !== 1) {
                $this->error($prefix . $name . '.' . $k, 'keys must be short lowercase words');
            } elseif (!is_array($entry)) {
                $this->error("$prefix$name.$k", 'must be a list of settings');
            } else {
                $out[$k] = $entry;
            }
        }
        return $out;
    }

    /** A map of key => non-negative number; $allowed null accepts any key. */
    private function amounts(mixed $map, string $path, ?array $allowed): void
    {
        if (!is_array($map)) {
            $this->error($path, 'is missing');
            return;
        }
        foreach ($map as $k => $v) {
            if ($allowed !== null && !in_array($k, $allowed, true)) {
                $this->error("$path.$k", 'is not a known key');
            }
            if (!is_int($v) && !is_float($v) || $v < 0) {
                $this->error("$path.$k", 'must be a number of 0 or more');
            }
        }
    }

    /**
     * The empire family's side of `daily_titles` (the feature checks the rest): each category is score, land,
     * population, networth or a ranking column, and the modifiers are the family's own.
     * @param list<int|string> $columns @param list<string> $producible @param list<int|string> $resKeys
     */
    private function checkTitles(mixed $titles, array $columns, array $producible, array $resKeys): void
    {
        if (!is_array($titles)) {
            return;
        }
        $categories = ['score', 'land', 'population', 'networth', ...array_map('strval', $columns)];
        foreach ($titles as $key => $def) {
            if (!is_array($def)) {
                continue;
            }
            if (is_string($def['category'] ?? null) && !in_array($def['category'], $categories, true)) {
                $this->error("daily_titles.$key.category", 'must be one of ' . implode(', ', $categories));
            }
            if (is_array($def['modifiers'] ?? null)) {
                $this->modifiers($def['modifiers'], "daily_titles.$key.modifiers", $producible, $resKeys);
            }
        }
    }

    /**
     * The empire family's side of `events` (the feature checks the rest): a scope's `by` is score, land, population,
     * networth or a ranking column, and the timed effect's modifiers are the family's own.
     * @param list<int|string> $columns @param list<string> $producible @param list<int|string> $resKeys
     */
    private function checkEvents(mixed $events, array $columns, array $producible, array $resKeys): void
    {
        $list = is_array($events) && is_array($events['list'] ?? null) ? $events['list'] : [];
        $categories = ['score', 'land', 'population', 'networth', ...array_map('strval', $columns)];
        foreach ($list as $key => $def) {
            if (!is_array($def)) {
                continue;
            }
            $by = is_array($def['scope'] ?? null) ? ($def['scope']['by'] ?? null) : null;
            if (is_string($by) && !in_array($by, $categories, true)) {
                $this->error("events.list.$key.scope.by", 'must be one of ' . implode(', ', $categories));
            }
            $effects = $def['effects'] ?? null;
            if (is_array($effects) && is_array($effects['modifiers'] ?? null)) {
                $this->modifiers($effects['modifiers'], "events.list.$key.effects.modifiers", $producible, $resKeys);
            }
        }
    }

    /**
     * The `modules` section (docs/RULESETS.md): what each module on module API 2 may do through the host. Each entry
     * is keyed by a module's name; `max_stake` and `max_stake_share` need the `resource` they are counted in, and
     * `allow` lists resources, meters, `pool.<key>` of pools the ruleset has, `effect.<modifier>` and `notice`.
     * @param list<string> $resKeys @param list<string> $meterKeys @param list<string> $pools @param list<string> $producible
     */
    private function checkModules(mixed $section, array $resKeys, array $meterKeys, array $pools, array $producible = []): void
    {
        if ($section === null) {
            return;
        }
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            $this->error('modules', 'must map module names to their limits');
            return;
        }
        foreach ($section as $name => $def) {
            $p = "modules.$name";
            if (preg_match(Modules::NAME_PATTERN, (string)$name) !== 1) {
                $this->error($p, 'is not a module name (2 to 32 lower-case letters, digits or _, starting with a letter)');
                continue;
            }
            if (!is_array($def) || ($def !== [] && array_is_list($def))) {
                $this->error($p, 'must be a list of settings');
                continue;
            }
            foreach (array_diff(array_keys($def), ModuleLimits::KEYS) as $x) {
                $this->error("$p.$x", 'is not one of ' . implode(', ', ModuleLimits::KEYS));
            }
            if (isset($def['resource']) && (!is_string($def['resource']) || !in_array($def['resource'], $resKeys, true))) {
                $this->error("$p.resource", 'must be one of the resources');
            }
            if ((array_key_exists('max_stake', $def) || array_key_exists('max_stake_share', $def)) && !isset($def['resource'])) {
                $this->error("$p.resource", 'is needed with max_stake or max_stake_share');
            }
            $this->int($def, 'max_stake', $p, 1, false);
            $this->number($def, 'max_stake_share', $p, 0.0, 1.0, false);
            if (isset($def['max_stake_share']) && is_numeric($def['max_stake_share']) && $def['max_stake_share'] <= 0) {
                $this->error("$p.max_stake_share", 'must be above 0, and at most 1');
            }
            $this->int($def, 'daily', $p, 1, false, 100000);
            $this->turnCost($def, 'turns', $p, 0);
            if (array_key_exists('allow', $def)) {
                $this->checkModuleAllow($def['allow'], "$p.allow", $resKeys, $meterKeys, $pools, $producible);
            }
        }
    }

    /**
     * A module's `allow` list: each entry is a resource key, a meter key, `pool.<key>`, `effect.<modifier>` (a timed
     * effect the module may set; the modifier is one the ruleset knows) or `notice` (news for the empire), once.
     * @param list<string> $resKeys @param list<string> $meterKeys @param list<string> $pools @param list<string> $producible
     */
    private function checkModuleAllow(mixed $allow, string $path, array $resKeys, array $meterKeys, array $pools, array $producible = []): void
    {
        if (!is_array($allow) || !array_is_list($allow)) {
            $this->error($path, 'must be a list of resource keys, meter keys, pool.<key>, effect.<modifier> and notice');
            return;
        }
        $seen = [];
        foreach ($allow as $i => $key) {
            if (!is_string($key)) {
                $this->error("$path.$i", 'must be a resource key, a meter key, pool.<key>, effect.<modifier> or notice');
            } elseif (isset($seen[$key])) {
                $this->error("$path.$i", "names $key twice");
            } elseif (str_starts_with($key, 'effect.')) {
                $modifier = substr($key, 7);
                if (preg_match(self::BONUS, $modifier) !== 1 && !$this->knownModifier($modifier, $producible, $resKeys)) {
                    $this->error("$path.$i", "names a modifier the ruleset does not have: $key");
                }
            } elseif ($key === 'notice') {
                if (in_array($key, $resKeys, true) || in_array($key, $meterKeys, true)) {
                    $this->error("$path.$i", 'notice is also a resource or a meter, so it cannot be told apart here');
                }
            } elseif (str_starts_with($key, 'pool.')) {
                if (!in_array(substr($key, 5), $pools, true)) {
                    $this->error("$path.$i", "names a pool the ruleset does not have: $key");
                }
            } elseif (in_array($key, $resKeys, true) && in_array($key, $meterKeys, true)) {
                $this->error("$path.$i", "$key is both a resource and a meter, so it cannot be told apart here");
            } elseif (!in_array($key, $resKeys, true) && !in_array($key, $meterKeys, true)) {
                $this->error("$path.$i", "names $key, which is no resource, meter or pool.<key>");
            }
            if (is_string($key)) {
                $seen[$key] = true;
            }
        }
    }

    /**
     * The empire family's side of `offers` (the feature checks the rest): the effect's modifier names, and an `action`
     * that is one of the ruleset's own, takes no target, and is given the item and amount it asks for.
     * @param array<string,mixed> $c @param list<string> $producible @param list<int|string> $resKeys
     */
    private function checkOffers(mixed $offers, array $c, array $producible, array $resKeys): void
    {
        if (!is_array($offers)) {
            return;
        }
        $actions = is_array($c['ruleset_actions'] ?? null) ? $c['ruleset_actions'] : [];
        foreach ($offers as $key => $def) {
            if (!is_array($def)) {
                continue;
            }
            $p = "offers.$key";
            $effects = is_array($def['gives'] ?? null) ? ($def['gives']['effects'] ?? null) : null;
            if (is_array($effects) && is_array($effects['modifiers'] ?? null)) {
                $this->modifiers($effects['modifiers'], "$p.gives.effects.modifiers", $producible, $resKeys);
            }
            if (!is_string($def['action'] ?? null)) {
                continue;
            }
            $action = $actions[$def['action']] ?? null;
            if (!is_array($action)) {
                $this->error("$p.action", 'must be one of the ruleset_actions');
                continue;
            }
            $takes = is_array($action['params'] ?? null) ? $action['params'] : [];
            if (in_array('target', $takes, true)) {
                $this->error("$p.action", 'cannot be an action that needs a target');
                continue;
            }
            $given = is_array($def['params'] ?? null) ? $def['params'] : [];
            foreach ($given as $name => $v) {
                if (!in_array($name, $takes, true)) {
                    $this->error("$p.params.$name", 'is not a param of the action');
                }
            }
            if (isset($given['item']) && (!is_string($given['item']) || !in_array($given['item'], (array)($action['items'] ?? []), true))) {
                $this->error("$p.params.item", 'must be one of the action items');
            }
            if (isset($given['amount']) && (!is_int($given['amount']) || $given['amount'] < 1
                || $given['amount'] > (int)($action['max_amount'] ?? 1_000_000))) {
                $this->error("$p.params.amount", 'must be a whole number of 1 up to the action max_amount');
            }
            if ((float)($def['chance'] ?? 0) > 0) {
                foreach ($takes as $name) {
                    if (!isset($given[$name])) {
                        $this->error("$p.params.$name", 'is needed: an offer that comes by chance has no one to ask');
                    }
                }
            }
        }
    }

    /**
     * The ruleset's own round modifiers (RoundModifiers): each a `name` and `description` and any of `set`, `scale`,
     * `off` and `modifiers`; a built-in's key may be false to hide it. When the rest of the file is good, each modifier
     * is also tried alone: applied to the config, the result must be a good ruleset too. (A config that a round's
     * modifiers were applied to, `round_active`, was tried when the round started.)
     * @param array<string,mixed> $c @param list<int|string> $producible @param list<int|string> $resKeys
     */
    private function checkRoundModifiers(mixed $section, array $c, array $producible, array $resKeys): void
    {
        if ($section === null) {
            return;
        }
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            $this->error('round_modifiers', 'must be a list of key => modifier');
            return;
        }
        foreach ($section as $k => $def) {
            $p = "round_modifiers.$k";
            if (!is_string($k) || preg_match(self::ITEM_KEY, $k) !== 1) {
                $this->error($p, 'is not a short lowercase key');
            } elseif ($def === false) {
                if (!in_array($k, RoundModifiers::BUILT_IN, true)) {
                    $this->error($p, 'can be false (hidden) only for a built-in: ' . implode(', ', RoundModifiers::BUILT_IN));
                }
            } elseif (!is_array($def)) {
                $this->error($p, 'must be a list of settings, or false to hide a built-in');
            } else {
                $this->checkRoundModifier($def, $p, $producible, $resKeys);
            }
        }
        if ($this->errors !== [] || isset($c['round_active'])) {
            return;
        }
        foreach ($section as $k => $def) {
            if (!is_array($def)) {
                continue;
            }
            try {
                RoundModifiers::apply($c, [$k]);
            } catch (InvalidRoundModifiers $e) {
                $this->error("round_modifiers.$k", 'does not work on its own: ' . $e->problems[0]);
            }
        }
    }

    /** @param array<string,mixed> $def @param list<int|string> $producible @param list<int|string> $resKeys */
    private function checkRoundModifier(array $def, string $p, array $producible, array $resKeys): void
    {
        foreach (array_diff(array_keys($def), RoundModifiers::KEYS) as $x) {
            $this->error("$p.$x", 'is not one of ' . implode(', ', RoundModifiers::KEYS));
        }
        foreach (['name' => RoundModifiers::NAME_MAX, 'description' => RoundModifiers::DESCRIPTION_MAX] as $field => $max) {
            if (!is_string($def[$field] ?? null) || trim($def[$field]) === '' || mb_strlen($def[$field]) > $max) {
                $this->error("$p.$field", "must be text of 1 to $max characters");
            }
        }
        if (array_intersect(RoundModifiers::PARTS, array_keys($def)) === []) {
            $this->error($p, 'must change something: set, scale, off or modifiers');
        }
        $path = static fn(mixed $v): bool => is_string($v) && preg_match(RoundModifiers::PATH, $v) === 1
            && !in_array(explode('.', $v, 2)[0], RoundModifiers::LOCKED, true);
        foreach (['set', 'scale'] as $part) {
            if (!array_key_exists($part, $def)) {
                continue;
            }
            if (!is_array($def[$part]) || ($def[$part] !== [] && array_is_list($def[$part]))) {
                $this->error("$p.$part", 'must map config paths to ' . ($part === 'set' ? 'values' : 'factors'));
                continue;
            }
            foreach ($def[$part] as $at => $value) {
                if (!$path((string)$at)) {
                    $this->error("$p.$part.$at", 'is not a config path a modifier may change');
                } elseif ($part === 'scale' && ((!is_int($value) && !is_float($value)) || $value <= 0)) {
                    $this->error("$p.$part.$at", 'must be a factor above 0');
                }
            }
        }
        if (array_key_exists('off', $def)
            && (!is_array($def['off']) || !array_is_list($def['off']) || count(array_filter($def['off'], $path)) !== count($def['off']))) {
            $this->error("$p.off", 'must be a list of config paths a modifier may remove');
        }
        if (array_key_exists('modifiers', $def)) {
            $this->modifiers($def['modifiers'], "$p.modifiers", $producible, $resKeys);
        }
    }

    /**
     * The ruleset's own round goals (RoundGoals): each a `name`, `description`, `measure` and `kind` (`first_to` with an
     * optional default `target`, or `best`); a built-in's key may be false to hide it. A measure is score, networth (only
     * with a `networth` section), land, population, a ranking column, or military, resource.<key>, unit.<key> or
     * building.<key>; a `best` goal takes only what the rankings sort by (score, networth, land, population, a ranking
     * column).
     * @param array<string,mixed> $c
     * @param list<int|string> $resKeys @param list<int|string> $unitKeys @param list<int|string> $buildingKeys
     */
    private function checkRoundGoals(mixed $section, array $c, array $resKeys, array $unitKeys, array $buildingKeys): void
    {
        if ($section === null) {
            return;
        }
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            $this->error('round_goals', 'must be a list of key => goal');
            return;
        }
        foreach ($section as $k => $def) {
            $p = "round_goals.$k";
            if (!is_string($k) || preg_match(self::ITEM_KEY, $k) !== 1) {
                $this->error($p, 'is not a short lowercase key');
            } elseif ($def === false) {
                if (!in_array($k, RoundGoals::BUILT_IN, true)) {
                    $this->error($p, 'can be false (hidden) only for a built-in: ' . implode(', ', RoundGoals::BUILT_IN));
                }
            } elseif (!is_array($def)) {
                $this->error($p, 'must be a list of settings, or false to hide a built-in');
            } else {
                $this->checkRoundGoal($def, $p, $c, $resKeys, $unitKeys, $buildingKeys);
            }
        }
    }

    /**
     * @param array<string,mixed> $def @param array<string,mixed> $c
     * @param list<int|string> $resKeys @param list<int|string> $unitKeys @param list<int|string> $buildingKeys
     */
    private function checkRoundGoal(array $def, string $p, array $c, array $resKeys, array $unitKeys, array $buildingKeys): void
    {
        foreach (array_diff(array_keys($def), RoundGoals::KEYS) as $x) {
            $this->error("$p.$x", 'is not one of ' . implode(', ', RoundGoals::KEYS));
        }
        foreach (['name' => RoundGoals::NAME_MAX, 'description' => RoundGoals::DESCRIPTION_MAX] as $field => $max) {
            if (!is_string($def[$field] ?? null) || trim($def[$field]) === '' || mb_strlen($def[$field]) > $max) {
                $this->error("$p.$field", "must be text of 1 to $max characters");
            }
        }
        $kind = $def['kind'] ?? null;
        if (!in_array($kind, RoundGoals::KINDS, true)) {
            $this->error("$p.kind", 'must be one of ' . implode(', ', RoundGoals::KINDS));
        }
        $columns = is_array($c['ranking_columns'] ?? null) ? array_map('strval', array_keys($c['ranking_columns'])) : [];
        $measure = $def['measure'] ?? null;
        [$prefix, $item] = array_pad(explode('.', is_string($measure) ? $measure : '', 2), 2, null);
        $ok = is_string($measure) && (in_array($measure, $columns, true) || match ($prefix) {
            'score', 'land', 'population', 'military' => $item === null,
            'networth' => $item === null && !empty($c['networth']),
            'resource' => in_array($item, array_map('strval', $resKeys), true),
            'unit' => in_array($item, array_map('strval', $unitKeys), true),
            'building' => in_array($item, array_map('strval', $buildingKeys), true),
            default => false,
        });
        if (!$ok) {
            $this->error("$p.measure", 'must be score, networth (with a networth section), land, population, a ranking column, '
                . 'military, resource.<key>, unit.<key> or building.<key>');
        } elseif ($kind === 'best' && !in_array($measure, RoundGoals::SORTABLE, true) && !in_array($measure, $columns, true)) {
            $this->error("$p.measure", 'of a best goal must be score, networth, land, population or a ranking column (what the rankings sort by)');
        }
        if (array_key_exists('target', $def)) {
            if ($kind !== 'first_to') {
                $this->error("$p.target", 'belongs to a first_to goal');
            } else {
                $this->int($def, 'target', $p, 1, true, RoundGoals::MAX_TARGET);
            }
        }
    }

    /**
     * The ruleset's seasons (RoundSeasons): each a `name`, optional `description`, `days` (unless the ruleset has a set
     * end day), `modifiers` (keys of round modifiers), a `goal` (`key` and `target`) and, for a tournament, `tournament:
     * true` with `signup_hours`. When the rest of the file is good, each season's modifiers are also tried together.
     * @param array<string,mixed> $c
     */
    private function checkSeasons(mixed $section, array $c): void
    {
        if ($section === null) {
            return;
        }
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            $this->error('seasons', 'must be a list of key => season');
            return;
        }
        $modifiers = RoundModifiers::catalogue($c);
        $goals = RoundGoals::catalogue($c);
        $setEnd = isset($c['round']['ends_on_day']);
        foreach ($section as $k => $def) {
            $p = "seasons.$k";
            if (!is_string($k) || preg_match(self::ITEM_KEY, $k) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!is_array($def)) {
                $this->error($p, 'must be a list of settings');
                continue;
            }
            foreach (array_diff(array_keys($def), RoundSeasons::KEYS) as $x) {
                $this->error("$p.$x", 'is not one of ' . implode(', ', RoundSeasons::KEYS));
            }
            if (!is_string($def['name'] ?? null) || trim($def['name']) === '' || mb_strlen($def['name']) > RoundGoals::NAME_MAX) {
                $this->error("$p.name", 'must be text of 1 to ' . RoundGoals::NAME_MAX . ' characters');
            }
            if (array_key_exists('description', $def)
                && (!is_string($def['description']) || trim($def['description']) === '' || mb_strlen($def['description']) > RoundGoals::DESCRIPTION_MAX)) {
                $this->error("$p.description", 'must be text of 1 to ' . RoundGoals::DESCRIPTION_MAX . ' characters');
            }
            $this->int($def, 'days', $p, 1, !$setEnd, 365);
            if (array_key_exists('modifiers', $def)) {
                if (!is_array($def['modifiers']) || !array_is_list($def['modifiers'])) {
                    $this->error("$p.modifiers", 'must be a list of round modifier keys');
                } else {
                    foreach ($def['modifiers'] as $m) {
                        if (!is_string($m) || !isset($modifiers[$m])) {
                            $this->error("$p.modifiers", "names '" . (is_scalar($m) ? (string)$m : '?') . "', which is not a round modifier of this ruleset");
                        }
                    }
                }
            }
            if (array_key_exists('goal', $def)) {
                $this->checkSeasonGoal($def['goal'], "$p.goal", $goals);
            }
            $tournament = $def['tournament'] ?? false;
            if (!is_bool($tournament)) {
                $this->error("$p.tournament", 'must be true or false');
            } elseif ($tournament) {
                $this->int($def, 'signup_hours', $p, 1, true, RoundSeasons::MAX_SIGNUP_HOURS);
            } elseif (array_key_exists('signup_hours', $def)) {
                $this->error("$p.signup_hours", 'belongs to a tournament (tournament: true)');
            }
        }
        if ($this->errors !== []) {
            return;
        }
        foreach ($section as $k => $def) {
            $keys = array_values(array_filter((array)($def['modifiers'] ?? []), 'is_string'));
            if ($keys === []) {
                continue;
            }
            try {
                RoundModifiers::choose($c, $keys);
            } catch (InvalidRoundModifiers $e) {
                $this->error("seasons.$k.modifiers", 'do not work together: ' . $e->problems[0]);
            }
        }
    }

    /**
     * @param array<string,array{name:?string, description:?string, builtin:bool, measure:string, kind:string, target:?int}> $goals
     */
    private function checkSeasonGoal(mixed $goal, string $p, array $goals): void
    {
        if (!is_array($goal) || array_is_list($goal)) {
            $this->error($p, 'must give the goal key and, for a first_to goal, its target');
            return;
        }
        foreach (array_diff(array_keys($goal), RoundSeasons::GOAL_KEYS) as $x) {
            $this->error("$p.$x", 'is not one of ' . implode(', ', RoundSeasons::GOAL_KEYS));
        }
        $key = $goal['key'] ?? null;
        if (!is_string($key) || !isset($goals[$key])) {
            $this->error("$p.key", 'must be one of the ruleset\'s round goals (round_goals or a built-in)');
            return;
        }
        if ($goals[$key]['kind'] === 'best') {
            if (array_key_exists('target', $goal)) {
                $this->error("$p.target", 'is not used by a best goal');
            }
        } elseif (array_key_exists('target', $goal)) {
            $this->int($goal, 'target', $p, 1, true, RoundGoals::MAX_TARGET);
        } elseif ($goals[$key]['target'] === null) {
            $this->error("$p.target", 'is missing: a first_to goal needs a target');
        }
    }

    private function modifiers(mixed $map, string $path, array $producible, array $resKeys): void
    {
        if (!is_array($map)) {
            $this->error($path, 'must be a list of modifiers');
            return;
        }
        foreach ($map as $name => $v) {
            $name = (string)$name;
            if (preg_match(self::BONUS, $name) === 1) {
                if (!is_int($v) && !is_float($v)) {
                    $this->error("$path.$name", 'must be a number to add (2 or -1)');
                }
                continue;
            }
            if (!$this->knownModifier($name, $producible, $resKeys)) {
                $this->error("$path.$name", 'is not a known modifier');
            }
            $zero = in_array(explode('.', $name, 2)[0], self::MAY_BE_ZERO, true);
            if (!is_int($v) && !is_float($v) || $v < 0 || ($v == 0 && !$zero)) {
                $this->error("$path.$name", 'must be a multiplier above 0 (1.1 = +10%)');
            }
        }
    }

    private function knownModifier(string $name, array $producible, array $resKeys): bool
    {
        $parts = explode('.', $name, 2);
        if (count($parts) === 1) {
            return in_array($name, self::MODIFIERS, true);
        }
        return match ($parts[0]) {
            'production' => in_array($parts[1], $producible, true),
            'upkeep', 'decay', 'price' => in_array($parts[1], $resKeys, true),
            'attack', 'defence' => in_array($parts[1], $this->unitKeys, true),
            'against' => in_array($parts[1], $this->attackTypeKeys, true),
            'covert', 'magic' => in_array($parts[1], $this->opGroupKeys, true),
            default => false,
        };
    }

    /** A map of meter key => change (any number, below 0 to lower it). */
    private function changes(mixed $map, string $path, array $meterKeys): void
    {
        if (!is_array($map)) {
            $this->error($path, 'must map meters to changes');
            return;
        }
        foreach ($map as $k => $v) {
            if (!in_array($k, $meterKeys, true)) {
                $this->error("$path.$k", 'is not a meter');
            }
            if (!is_int($v) && !is_float($v)) {
                $this->error("$path.$k", 'must be a number');
            }
        }
    }

    /** A list of timed effects: each a modifier (or bonus), its value and minutes. */
    private function timedEffects(mixed $list, string $path, array $producible, array $resKeys): void
    {
        if (!is_array($list) || !array_is_list($list)) {
            $this->error($path, 'must be a list of effects');
            return;
        }
        foreach ($list as $i => $e) {
            if (!is_array($e)) {
                $this->error("$path.$i", 'must give modifier, value and minutes');
                continue;
            }
            $this->modifiers([(string)($e['modifier'] ?? '?') => $e['value'] ?? null], "$path.$i", $producible, $resKeys);
            $this->int($e, 'minutes', "$path.$i", 1, true, 43200);
        }
    }

    private function bool(array $a, string $key, string $path): void
    {
        if (array_key_exists($key, $a) && !is_bool($a[$key])) {
            $this->error("$path.$key", 'must be true or false');
        }
    }

    /** A map of key => multiplier above 0 (the unit matrix). */
    private function multipliers(mixed $map, string $path, array $allowed): void
    {
        if (!is_array($map)) {
            $this->error($path, 'must map keys to multipliers');
            return;
        }
        foreach ($map as $k => $v) {
            if (!in_array($k, $allowed, true)) {
                $this->error("$path.$k", 'is not a known key');
            }
            if (!is_int($v) && !is_float($v) || $v <= 0) {
                $this->error("$path.$k", 'must be a multiplier above 0');
            }
        }
    }

    private function keyList(mixed $list, string $path, array $allowed, ?string $self = null): void
    {
        if (!is_array($list) || !array_is_list($list)) {
            $this->error($path, 'must be a list of keys');
            return;
        }
        foreach ($list as $k) {
            if (!in_array($k, $allowed, true) || $k === $self) {
                $this->error($path, "names an unknown key '" . (is_scalar($k) ? $k : '?') . "'");
            }
        }
    }

    private function unitChoice(mixed $v, string $path, array $unitKeys): void
    {
        if ($v === 'all') {
            return;
        }
        if (!is_array($v) || $v === []) {
            $this->error($path, "must be 'all' or a list of units");
            return;
        }
        $this->keyList($v, $path, $unitKeys);
    }

    private function int(array $a, string $key, string $path, int $min, bool $required = true, ?int $max = null): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $this->error("$path.$key", 'is missing');
            }
            return;
        }
        $v = $a[$key];
        if (!is_int($v) || $v < $min || ($max !== null && $v > $max)) {
            $this->error("$path.$key", "must be a whole number from $min" . ($max !== null ? " to $max" : ' up'));
        }
    }

    private function number(array $a, string $key, string $path, float $min, ?float $max = null, bool $required = true): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $this->error("$path.$key", 'is missing');
            }
            return;
        }
        $v = $a[$key];
        if (!is_int($v) && !is_float($v) || $v < $min || ($max !== null && $v > $max)) {
            $this->error("$path.$key", "must be a number from $min" . ($max !== null ? " to $max" : ' up'));
        }
    }

    private function error(string $path, string $message): void
    {
        $this->errors[] = "$path $message";
    }
}

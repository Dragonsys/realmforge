<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\GameError;
use RealmForge\Core\Images;
use RealmForge\Core\MapSpec;
use RealmForge\Core\Random;
use RealmForge\Core\RoundNames;
use RealmForge\Core\Themes;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\Battle;
use RealmForge\Engine\Costs;
use RealmForge\Engine\Defeat;
use RealmForge\Engine\EditorContext;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Limits;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TickReport;
use RealmForge\Engine\World;

/**
 * A ruleset that runs entirely from its config file. Most games need nothing more; one with its own rules extends
 * this class (rulesets/<key>/src/<Class>.php, named by the manifest's "class") and overrides a tick step or a hook.
 *
 * One tick runs these steps in order, each a protected method:
 *
 *  0. construct   buildings under way move on by the tick's share of a turn; those with no turns left join the
 *                 empire's buildings
 *  1. explore     the focus action's `explore` acres of its `land_type` (scaled by the `explore` modifier)
 *  2. produce     land (through landOutput()), buildings and workers make resources or units: amount x produces x
 *                 production.<target>; a unit never goes above its `max`. A job with `skill` makes its output
 *                 times the workers' average skill / skill.max
 *  3. collectTax  population x tax_per_person x tax rate / 100 x income modifier, into the money resource; a shared
 *                 tax of income sends its rate of that to the round pool
 *  4. payUpkeep   land, buildings, units and wages cost resources x upkeep.<resource> (wages x wage too); a
 *                 shortfall empties the resource and counts as unpaid. With `upkeep` (debtRules()), only the due
 *                 share must be paid and the rest becomes debt; auto-pay pays all that is due and the debt too.
 *                 A shared tax of upkeep takes its rate of the upkeep paid on top
 *  5. feed        population x food_per_person + units' food, x food_consumption; a shortfall empties the food and
 *                 loses starvation_loss of the people in proportion to the shortfall
 *  6. grow        toward housing capacity (base_housing + land and building housing, x housing) at growth x growth
 *                 modifier; above capacity, overcrowd_loss of the excess leaves. No growth while starving.
 *  7. decay       each resource with `decay` loses that share of its stock, x decay.<resource>
 *  8. moveMeters  the focus action's `meters` changes, then each meter's hungry and unpaid changes and its drift
 *                 toward `toward`, kept between min and max
 *  9. unrest      one level worse for hunger, one for unpaid upkeep, otherwise one level better; or, with
 *                 unrest.meter, the level the meter's value reaches on unrest.thresholds
 *
 * A ruleset without `population` skips steps 3, 5 and 6, and one without `unrest` skips step 9.
 *
 * Every per-turn amount is multiplied by TickContext::$scale (a focus action's meter changes are per use, so they are
 * not). Amounts are rounded to whole numbers at each step; food needs round up, everything else rounds to the
 * nearest whole number. Meters keep fractions.
 *
 * Modifiers (RulesetSchema::MODIFIERS) multiply together from four places: the empire's race, each building type
 * it owns at least one of, the focus action of this turn (`boost`), and the timed effects on the empire (ops,
 * attacks, actions, treaties). A modifier whose name starts with `+` is a bonus: bonuses from the same places add up
 * instead (bonus()).
 */
class ConfigRuleset implements RulesetInterface
{
    /** @var array<string,mixed> */
    protected readonly array $config;

    /**
     * The round modifiers in force that carry modifiers of their own, which every empire gets (RoundModifiers).
     * @var list<array{key:string, name:?string, modifiers:array<string,float>}>
     */
    private array $roundWide = [];

    public function __construct(array $config)
    {
        $problems = (new RulesetSchema())->validate($config);
        if ($problems !== []) {
            throw new InvalidRulesetException((string)($config['key'] ?? '?'), $problems);
        }
        $this->config = $config;
        if (is_array($config['round_active'] ?? null)) {
            $catalogue = RoundModifiers::catalogue($this->unmodified());
            foreach ($config['round_active'] as $key) {
                if (($catalogue[$key]['modifiers'] ?? []) !== []) {
                    $this->roundWide[] = ['key' => (string)$key, 'name' => $catalogue[$key]['name'],
                        'modifiers' => array_map('floatval', $catalogue[$key]['modifiers'])];
                }
            }
        }
    }

    // ---------------------------------------------------------------- identity and lists

    public function key(): string
    {
        return $this->config['key'];
    }

    public function name(): string
    {
        return $this->config['name'];
    }

    public function family(): string
    {
        return EmpireFamily::KEY;
    }

    public function turnModel(): TurnModel
    {
        return TurnModel::from($this->config['turn_model']);
    }

    public function pace(): array
    {
        return $this->config['pace'];
    }

    public function resources(): array
    {
        return $this->config['resources'];
    }

    public function landTypes(): array
    {
        return $this->config['land']['types'] ?? [];
    }

    public function buildings(): array
    {
        return $this->config['buildings'] ?? [];
    }

    public function units(): array
    {
        return $this->config['units'] ?? [];
    }

    public function jobs(): array
    {
        return $this->config['jobs'] ?? [];
    }

    public function feature(string $key): mixed
    {
        return $this->config[$key] ?? null;
    }

    public function raiders(): ?array
    {
        $r = $this->config['raiders'] ?? null;
        if ($r === null) {
            return null;
        }
        $ints = static fn(mixed $m): array => array_map('intval', is_array($m) ? $m : []);
        $camps = [];
        foreach ($r['camps'] ?? [] as $k => $c) {
            $start = ['units' => $ints($c['units'] ?? []), 'loot' => $ints($c['loot'] ?? []), 'land' => $ints($c['land'] ?? [])];
            $refill = $c['refill'] ?? null;
            $camps[(string)$k] = $start + [
                'refill' => $refill === null ? null : ['every' => (int)$refill['every'], 'units' => $ints($refill['units'] ?? []),
                    'loot' => $ints($refill['loot'] ?? []), 'land' => $ints($refill['land'] ?? [])],
                'cap' => ['units' => $ints($c['cap']['units'] ?? $start['units']), 'loot' => $ints($c['cap']['loot'] ?? $start['loot']),
                    'land' => $ints($c['cap']['land'] ?? $start['land'])],
                'strike' => !isset($c['strike']) ? null : ['attack' => (string)$c['strike']['attack'],
                    'chance' => (float)$c['strike']['chance'], 'share' => (float)$c['strike']['share'],
                    'takes' => array_values(array_map('strval', $c['strike']['takes'] ?? ['resources'])),
                    'grudge' => (float)($c['strike']['grudge'] ?? 0), 'keep' => (float)($c['strike']['keep'] ?? 1),
                    'grow' => (float)($c['strike']['grow'] ?? 0)],
            ];
        }
        return ['camps' => $camps];
    }

    public function debtRules(): ?array
    {
        $u = $this->config['upkeep'] ?? null;
        return $u === null ? null : ['due_share' => (float)($u['due_share'] ?? 1), 'interest' => (float)($u['interest'] ?? 0)];
    }

    public function sharedTax(): ?array
    {
        $t = $this->config['shared_tax'] ?? null;
        if ($t === null) {
            return null;
        }
        $rate = (float)$t['rate'];
        return ['pool' => (string)$t['pool'], 'of' => (string)($t['of'] ?? 'income'), 'rate' => $rate,
            'min' => (float)($t['min'] ?? $rate), 'max' => (float)($t['max'] ?? $rate), 'drift' => (float)($t['drift'] ?? 0),
            'payout' => (float)($t['payout'] ?? 1)];
    }

    /** `shared_tax.weight`: `equal` (default), `land` or `population`. */
    public function sharedTaxShare(EmpireState $state): float
    {
        return match ($this->config['shared_tax']['weight'] ?? 'equal') {
            'land' => (float)$state->totalLand(),
            'population' => (float)$state->population,
            default => 1.0,
        };
    }

    /** This tick's shared tax rate: the round's, drifted by the daily run, or the configured one. */
    protected function sharedTaxRate(TickContext $c): float
    {
        return $c->world->sharedTaxRate ?? ($this->sharedTax()['rate'] ?? 0.0);
    }

    public function construction(): array
    {
        $c = $this->config['construction'] ?? [];
        return ['slots' => isset($c['slots']) ? (int)$c['slots'] : null, 'refund' => (float)($c['refund'] ?? 0)];
    }

    public function races(): array
    {
        return $this->config['races'] ?? [];
    }

    public function actions(): array
    {
        return $this->config['actions'] ?? [];
    }

    public function rulesetActions(): array
    {
        $out = [];
        foreach ($this->config['ruleset_actions'] ?? [] as $k => $a) {
            $turns = $a['turns'] ?? 1;
            $out[(string)$k] = [
                'params' => array_values($a['params'] ?? []),
                'items' => array_values($a['items'] ?? []),
                'max_amount' => (int)($a['max_amount'] ?? 1_000_000),
                'turns' => is_array($turns) ? [(int)$turns[0], (int)$turns[1]] : [(int)$turns, (int)$turns],
                'cost' => $a['cost'] ?? [],
                'in_protection' => (bool)($a['in_protection'] ?? !in_array('target', $a['params'] ?? [], true)),
                'queue' => $a['queue'] ?? null,
                'page' => (string)($a['page'] ?? 'actions'),
                'kind' => isset($a['kind']) ? (string)$a['kind'] : null,
                'requires' => isset($a['requires']) ? (string)$a['requires'] : null,
                'on_out' => (bool)($a['on_out'] ?? false),
                'gives' => $a['gives'] ?? [],
                'meters' => $a['meters'] ?? [],
                'effects' => array_values($a['effects'] ?? []),
                'news' => (bool)($a['news'] ?? false),
                'convert' => $a['convert'] ?? null,
            ];
        }
        return $out;
    }

    public function empireSettings(): array
    {
        $out = [];
        foreach ($this->config['empire_settings'] ?? [] as $k => $d) {
            $out[(string)$k] = match ($d['kind']) {
                'shares' => ['kind' => 'shares', 'targets' => array_values($d['targets']), 'rest' => (string)$d['rest'],
                    'start' => array_map('intval', $d['start'] ?? [])],
                'rate' => ['kind' => 'rate', 'min' => (int)$d['min'], 'max' => (int)$d['max'], 'start' => (int)($d['start'] ?? $d['min'])],
                default => ['kind' => 'choice', 'options' => array_map(
                    static fn(array $o): array => ['modifiers' => $o['modifiers'] ?? []], $d['options'])],
            };
        }
        return $out;
    }

    public function setting(EmpireState $state, string $key): mixed
    {
        $def = $this->empireSettings()[$key] ?? throw new \InvalidArgumentException("Unknown empire setting '$key'");
        return $state->settings[$key] ?? match ($def['kind']) {
            'shares', 'rate' => $def['start'],
            default => null,
        };
    }

    public function validateSetting(string $key, mixed $value, EmpireState $state): ?string
    {
        return null;
    }

    public function attackTypes(): array
    {
        return $this->config['attack_types'] ?? [];
    }

    public function orders(): array
    {
        return $this->config['orders'] ?? [];
    }

    public function combat(): array
    {
        $c = $this->config['combat'] ?? [];
        $levels = $this->unrestLevels();
        $morale = $c['morale'] ?? array_fill(0, count($levels), 1.0);
        return [
            'rounds' => (int)($c['rounds'] ?? 3),
            'luck' => [(float)($c['luck'][0] ?? 0.8), (float)($c['luck'][1] ?? 1.2)],
            'loss_rate' => (float)($c['loss_rate'] ?? 0.05),
            'turns' => (int)($c['turns'] ?? 2),
            'max_attacks' => isset($c['max_attacks']) ? (int)$c['max_attacks'] : null,
            'max_hits' => isset($c['max_hits']) ? (int)$c['max_hits'] : null,
            'repeat_gain' => (float)($c['repeat_gain'] ?? 1.0),
            'min_score_ratio' => (float)($c['min_score_ratio'] ?? 0.0),
            'morale' => array_combine($levels, array_map('floatval', $morale)),
            'retreat' => isset($c['retreat']) ? (float)$c['retreat'] : null,
            'fronts' => array_values(array_map(static fn(array $f): array => ['attackers' => $f['attackers'] ?? 'all',
                'defenders' => $f['defenders'] ?? 'all'], $c['fronts'] ?? [])),
            'win' => (string)($c['win'] ?? 'most'),
            'leave_protection' => (bool)($c['leave_protection'] ?? false),
        ];
    }

    public function diplomacy(): array
    {
        $d = $this->config['diplomacy'] ?? [];
        return [
            'require_war' => (bool)($d['require_war'] ?? false),
            'aid_turns' => (int)($d['aid_turns'] ?? 1),
            'aid_daily' => (int)($d['aid_daily'] ?? 3),
            'aid_share' => (float)($d['aid_share'] ?? 0.5),
            'alliance_size' => isset($d['alliance_size']) ? (int)$d['alliance_size'] : null,
            'max_wars' => isset($d['max_wars']) ? (int)$d['max_wars'] : null,
            'alliances' => (bool)($d['alliances'] ?? true),
            'aid' => (bool)($d['aid'] ?? true),
        ];
    }

    public function nations(): array
    {
        $n = $this->config['diplomacy']['nations'] ?? [];
        return [
            'enabled' => (bool)($n['enabled'] ?? false),
            'leader_title' => isset($n['leader_title']) ? trim((string)$n['leader_title']) : null,
            'election' => (string)($n['election'] ?? 'vote'),
            'term_hours' => isset($n['term_hours']) ? (int)$n['term_hours'] : (array_key_exists('term_hours', $n) ? null : 168),
            'vote_hours' => (int)($n['vote_hours'] ?? 24),
            'win' => (string)($n['win'] ?? 'plurality'),
            'tie' => (string)($n['tie'] ?? 'incumbent'),
            'no_confidence' => isset($n['no_confidence']) ? (float)$n['no_confidence'] : null,
            'relations' => (bool)($n['relations'] ?? true),
        ];
    }

    public function groupAttacks(): array
    {
        $g = $this->config['combat']['group'] ?? [];
        return [
            'enabled' => (bool)($g['enabled'] ?? false),
            'types' => isset($g['types']) ? array_values(array_map('strval', (array)$g['types'])) : null,
            'window_minutes' => (int)($g['window_minutes'] ?? 60),
            'min_members' => (int)($g['min_members'] ?? 2),
            'max_members' => isset($g['max_members']) ? (int)$g['max_members'] : null,
            'partners' => (bool)($g['partners'] ?? false),
            'nations' => (bool)($g['nations'] ?? false),
            'nation_target' => (string)($g['nation_target'] ?? 'strongest'),
            'share' => (float)($g['share'] ?? 0.8),
            'turns' => isset($g['turns']) ? (int)$g['turns'] : null,
            'launch_early' => (bool)($g['launch_early'] ?? true),
            'cancel' => (bool)($g['cancel'] ?? true),
        ];
    }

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
        $paths = $this->config['paths'] ?? [];
        $out = [];
        foreach (is_array($paths) ? $paths : [] as $from => $to) {
            if (is_string($to) && (string)$from !== $to) {
                $out[(string)$from] = $to;
            }
        }
        return $out;
    }

    public function rankingsHide(): array
    {
        $hide = $this->config['rankings']['hide'] ?? [];
        return is_array($hide) ? array_values(array_unique(array_filter(array_map('strval', $hide),
            static fn(string $k): bool => in_array($k, RulesetSchema::RANKING_HIDE, true)))) : [];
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

    public function map(): ?array
    {
        return MapSpec::normalize($this->config['map'] ?? null);
    }

    public function mapLayout(array $spec, Random $random): ?array
    {
        return null;
    }

    public function mapPlace(string $kind, int $ref, array $free, array $occupants): ?string
    {
        return null;
    }

    public function mayReach(string $action, ?string $type, array $from, array $to, ?int $distance): ?bool
    {
        return null;
    }

    public function travelMinutes(string $action, ?string $type, array $from, array $to, ?int $distance, int $minutes): ?int
    {
        return null;
    }

    public function sight(array $viewer, array $distances): ?array
    {
        return null;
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

    public function messages(): array
    {
        $m = $this->config['messages'] ?? [];
        return ['players' => (bool)($m['players'] ?? true)];
    }

    public function worldMarket(): array
    {
        $out = [];
        foreach ($this->config['market'] ?? [] as $resource => $g) {
            $out[(string)$resource] = [
                'price' => (float)$g['price'],
                'stock' => (int)$g['stock'],
                'max_stock' => (int)$g['max_stock'],
                'refill_per_day' => (int)($g['refill_per_day'] ?? 0),
                'scarcity' => (float)($g['scarcity'] ?? 1.0),
                'holdings' => (float)($g['holdings'] ?? 0.0),
                'sell_share' => (float)($g['sell_share'] ?? 0.8),
            ];
        }
        return $out;
    }

    public function trade(): ?array
    {
        if (!isset($this->config['trade'])) {
            return null;
        }
        $t = $this->config['trade'];
        return [
            'fee' => (float)($t['fee'] ?? 0.05),
            'listing_hours' => (int)($t['listing_hours'] ?? 48),
            'max_listings' => (int)($t['max_listings'] ?? 10),
            'deal_hours' => (int)($t['deal_hours'] ?? 24),
            'max_deals' => (int)($t['max_deals'] ?? 5),
            'requires_treaty' => is_array($t['requires_treaty'] ?? null) ? array_values(array_map('strval', $t['requires_treaty']))
                : (bool)($t['requires_treaty'] ?? false),
            'transport' => array_map('floatval', $t['transport'] ?? []),
            'withdraw' => (bool)($t['withdraw'] ?? true),
        ];
    }

    public function hasAutoplay(): bool
    {
        return ($this->config['autoplay'] ?? []) !== []
            || (new \ReflectionMethod($this, 'autoAction'))->getDeclaringClass()->getName() !== self::class;
    }

    public function autoAction(EmpireState $state): ?string
    {
        foreach ($this->config['autoplay'] ?? [] as $rule) {
            $short = false;
            foreach ($rule['below'] ?? [] as $resource => $amount) {
                $short = $short || ($state->resources[$resource] ?? 0) < $amount;
            }
            if ($short || !isset($rule['below'])) {
                return $rule['action'];
            }
        }
        return null;
    }

    public function ops(): array
    {
        return $this->config['ops'] ?? [];
    }

    public function treaties(): array
    {
        return $this->config['treaties'] ?? [];
    }

    public function treatyGroups(): array
    {
        return array_map('intval', $this->config['treaty_groups'] ?? []);
    }

    /** None: a class adds its own. */
    public function treatyModifiers(string $type, string $role, array $me, array $partner, int $hoursHeld): array
    {
        return [];
    }

    public function onTransfer(array $goods, EmpireState $from, EmpireState $to, string $kind): array
    {
        return ['goods' => $goods, 'to' => $to];
    }

    public function protection(): array
    {
        $blocks = $this->config['protection']['blocks'] ?? ['attack', 'ops'];
        return ['blocks' => array_values(array_map('strval', (array)$blocks))];
    }

    public function defeat(): array
    {
        $d = $this->config['defeat'] ?? [];
        $r = $d['restart'] ?? [];
        $when = [];
        foreach ($d['when'] ?? [] as $c) {
            $when[] = ['measure' => (string)$c['measure'], 'at_most' => $c['at_most'], 'state' => (string)($c['state'] ?? Empire::DEAD),
                'reason' => (string)($c['reason'] ?? 'defeated')];
        }
        return [
            'when' => $when,
            'rankings' => (bool)($d['rankings'] ?? true),
            'restart' => ['allowed' => (bool)($r['allowed'] ?? false), 'max' => (int)($r['max'] ?? 1),
                'cooldown_hours' => (int)($r['cooldown_hours'] ?? 0), 'keeps' => array_map('floatval', $r['keeps'] ?? []),
                'protection' => (bool)($r['protection'] ?? true)],
            'abdicate' => isset($d['abdicate']) && $d['abdicate'] !== false ? (string)$d['abdicate'] : null,
            'idle_days' => isset($d['idle_days']) ? (int)$d['idle_days'] : null,
            'idle_action' => (string)($d['idle_action'] ?? 'dead'),
        ];
    }

    public function roundRules(): array
    {
        $r = $this->config['round'] ?? [];
        $end = $r['end'] ?? [];
        $join = $r['join'] ?? [];
        $late = $join['late'] ?? [];
        return [
            'end' => ['remaining' => isset($end['remaining']) ? (int)$end['remaining'] : null,
                'min_started' => (int)($end['min_started'] ?? 2),
                'days_left' => isset($end['days_left']) ? (int)$end['days_left'] : null],
            'join' => ['close_below' => isset($join['close_below']) ? (int)$join['close_below'] : null,
                'close_days_left' => isset($join['close_days_left']) ? (int)$join['close_days_left'] : null,
                'late' => ['after_day' => (int)($late['after_day'] ?? 0), 'scale' => array_map('floatval', $late['scale'] ?? []),
                    'floor' => (float)($late['floor'] ?? 0)]],
            'ends_on_day' => isset($r['ends_on_day']) ? (int)$r['ends_on_day'] : null,
            'min_days' => (int)($r['min_days'] ?? 14),
            'names' => RoundNames::parseList(is_array($r['names'] ?? null) ? $r['names'] : []),
        ];
    }

    /**
     * An empire founded after `round.join.late.after_day` has each resource, unit and building of `scale` at its start
     * amount times the factor once for every day after that day, and never below `floor` (a share of the start amount).
     */
    public function lateStart(EmpireState $state, int $day): EmpireState
    {
        $late = $this->roundRules()['join']['late'];
        if ($late['after_day'] < 1 || $day <= $late['after_day'] || $late['scale'] === []) {
            return $state;
        }
        $changes = ['resources' => $state->resources, 'units' => $state->units, 'buildings' => $state->buildings];
        foreach ($late['scale'] as $key => $factor) {
            $share = max($late['floor'], $factor ** ($day - $late['after_day']));
            foreach ($changes as $field => $owned) {
                if (isset($owned[$key])) {
                    $changes[$field][$key] = (int)floor($owned[$key] * $share + 1e-9);
                }
            }
        }
        return $state->with($changes);
    }

    /** The empire with the best score among those in play wins (the older one on a tie); the reason is `remaining`. */
    public function fewRemain(array $live, World $world, Random $random): ?array
    {
        $winner = null;
        foreach ($live as $id => $e) {
            if ($winner === null || $e['score'] > $live[$winner]['score']) {
                $winner = $id;
            }
        }
        return ['winner' => $winner, 'reason' => 'remaining'];
    }

    /** The first of `defeat.when` the empire meets (Defeat::measure() reads each number). */
    public function defeated(EmpireState $state): ?array
    {
        foreach ($this->defeat()['when'] as $c) {
            if (Defeat::measure($this, $state, $c['measure']) <= $c['at_most']) {
                return ['state' => $c['state'], 'reason' => $c['reason']];
            }
        }
        return null;
    }

    /** A new empire (newEmpire()) plus the share of each resource `defeat.restart.keeps` names, of what the old one held. */
    public function restartState(EmpireState $old, array $choices, int $restarts): EmpireState
    {
        $new = $this->newEmpire($choices);
        $resources = $new->resources;
        foreach ($this->defeat()['restart']['keeps'] as $resource => $share) {
            $resources[$resource] = ($resources[$resource] ?? 0) + (int)floor(max(0, $old->resource($resource)) * $share + 1e-9);
        }
        return $new->with(['resources' => $resources]);
    }

    /** Always true: whether a fallen empire may start again is then left to the `defeat.restart` settings. */
    public function mayRestart(EmpireState $old): bool
    {
        return true;
    }

    /** Always null: no empire gets a note beside its place in the final results. */
    public function resultNote(EmpireState $s): ?string
    {
        return null;
    }

    /** Always empty: a rival's row in the target list gets no fields of the ruleset's own. */
    public function targetFields(EmpireState $s): array
    {
        return [];
    }

    public function unrestLevels(): array
    {
        return $this->config['unrest']['levels'] ?? [];
    }

    public function population(): array
    {
        return $this->config['population'] ?? [];
    }

    public function meters(): array
    {
        $out = [];
        foreach ($this->config['meters'] ?? [] as $k => $m) {
            $out[(string)$k] = [
                'start' => (float)$m['start'],
                'min' => (float)($m['min'] ?? 0),
                'max' => (float)($m['max'] ?? 100),
                'toward' => isset($m['toward']) ? (float)$m['toward'] : null,
                'drift' => (float)($m['drift'] ?? 0),
                'hungry' => (float)($m['hungry'] ?? 0),
                'unpaid' => (float)($m['unpaid'] ?? 0),
            ];
        }
        return $out;
    }

    public function opLimits(): ?array
    {
        $l = $this->config['op_limits'] ?? null;
        return $l === null ? null : ['per_day' => (int)$l['per_day'], 'exempt' => array_values($l['exempt'] ?? [])];
    }

    public function opGroups(): ?array
    {
        $g = $this->config['op_groups'] ?? null;
        if ($g === null) {
            return null;
        }
        $groups = [];
        foreach ($g['groups'] as $k => $def) {
            $groups[(string)$k] = ['races' => array_values($def['races'] ?? [])];
        }
        return ['max' => (int)$g['max'], 'groups' => $groups];
    }

    public function management(): array
    {
        $m = $this->config['management'] ?? [];
        return ['build' => (int)($m['build'] ?? 0), 'train' => (int)($m['train'] ?? 0), 'trade' => (int)($m['trade'] ?? 0),
            'treaty' => (int)($m['treaty'] ?? 0)];
    }

    public function military(): array
    {
        $m = $this->config['military'] ?? [];
        return ['buy' => (bool)($m['buy'] ?? true), 'market' => array_map('intval', $m['market'] ?? [])];
    }

    public function landMarket(): ?array
    {
        return $this->config['land']['market'] ?? null;
    }

    public function resourceWithRole(string $role): ?string
    {
        foreach ($this->resources() as $k => $r) {
            if (($r['role'] ?? null) === $role) {
                return $k;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- new empires

    public function newEmpireChoices(): array
    {
        return $this->races() === [] ? [] : ['race' => array_keys($this->races())];
    }

    public function newEmpire(array $choices): EmpireState
    {
        $race = null;
        if ($this->races() !== []) {
            $race = $choices['race'] ?? null;
            if (!is_string($race) || !isset($this->races()[$race])) {
                throw new \InvalidArgumentException('Choose one of the races: ' . implode(', ', array_keys($this->races())));
            }
        }
        $pop = $this->population();
        // starting workers, at the job's first_start skill (or its start)
        $workers = array_filter(array_map(static fn(array $j): int => $j['start'] ?? 0, $this->jobs()));
        $skills = [];
        foreach ($workers as $k => $n) {
            $skill = $this->jobs()[$k]['skill'] ?? null;
            if ($skill !== null) {
                $skills[$k] = (float)($skill['first_start'] ?? $skill['start']);
            }
        }
        return new EmpireState(
            resources: array_map(static fn(array $r): int => $r['start'], $this->resources()),
            population: $pop['start'] ?? 0,
            land: array_map(static fn(array $t): int => $t['start'], $this->landTypes()),
            buildings: array_filter(array_map(static fn(array $b): int => $b['start'] ?? 0, $this->buildings())),
            units: array_filter(array_map(static fn(array $u): int => $u['start'] ?? 0, $this->units())),
            workers: $workers,
            race: $race,
            unrest: $this->unrestLevels()[0] ?? '',
            taxRate: $pop['tax_rate']['default'] ?? 0,
            meters: array_map(static fn(array $m): float => $m['start'], $this->meters()),
            skills: $skills,
        );
    }

    // ---------------------------------------------------------------- what may be built or trained

    /**
     * Why this empire may not build one more of a building, or null when it may: 'race' (another race's building),
     * 'requires' (a prerequisite is missing), 'excluded' (it owns a building that rules this one out), 'max'.
     */
    public function cannotBuild(EmpireState $state, string $building): ?string
    {
        $b = $this->buildings()[$building] ?? throw new \InvalidArgumentException("Unknown building '$building'");
        if (($b['races'] ?? []) !== [] && !in_array($state->race, $b['races'], true)) {
            return 'race';
        }
        foreach ($b['requires'] ?? [] as $need) {
            if (($state->buildings[$need] ?? 0) < 1) {
                return 'requires';
            }
        }
        foreach ($b['excludes'] ?? [] as $other) {
            if (($state->buildings[$other] ?? 0) > 0) {
                return 'excluded';
            }
        }
        if (isset($b['max']) && ($state->buildings[$building] ?? 0) >= $b['max']) {
            return 'max';
        }
        return null;
    }

    /** New workers start at the job's skill.start (0 for a job without skill). */
    public function onHire(EmpireState $state, string $job, int $count): float
    {
        return (float)($this->jobs()[$job]['skill']['start'] ?? 0);
    }

    /** True when this empire's race may train the unit (units with no `races` list are open to all). */
    public function mayTrain(EmpireState $state, string $unit): bool
    {
        $u = $this->units()[$unit] ?? throw new \InvalidArgumentException("Unknown unit '$unit'");
        return ($u['races'] ?? []) === [] || in_array($state->race, $u['races'], true);
    }

    /**
     * A ruleset action from config alone: the acting empire gains `gives` (times the amount), its meters move by
     * `meters` (times the amount, kept within each meter's bounds) and it gets the timed `effects`. The acting player
     * is told (news `acted`), the target too when there is one (`acted_on`), and with `news` the round hears of it
     * (`acted_public`). A class overrides this for anything more, calling parent::perform() for the keys it leaves.
     */
    public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
    {
        $a = $this->rulesetActions()[$key] ?? throw new \InvalidArgumentException("Unknown ruleset action '$key'");
        $times = (int)($params['amount'] ?? 1);
        $gives = [];
        foreach ($a['gives'] as $resource => $n) {
            $gives[$resource] = (int)floor($n * $times + 1e-9);
        }
        $meters = $self->meters;
        foreach ($a['meters'] as $m => $change) {
            $def = $this->meters()[$m];
            $meters[$m] = round(max($def['min'], min($def['max'], ($meters[$m] ?? $def['start']) + $change * $times)), 4);
        }
        $self = $self->with(['meters' => $meters]);
        $converted = null;
        if ($a['convert'] !== null) {
            [$self, $converted] = $this->convert($self, $a['convert'], $params, $times);
        }
        $out = new ActionResult(Costs::receive($self, array_filter($gives)), $target);
        foreach ($a['effects'] as $fx) {
            $out->effect('self', (string)$fx['modifier'], (float)$fx['value'], (int)$fx['minutes']);
        }
        $words = ['action' => $key] + (isset($params['item']) ? ['item' => $params['item']] : []) + ['amount' => $times];
        $out->notify('self', 'acted', $words);
        if ($target !== null) {
            $out->notify('target', 'acted_on', $words);
        }
        if ($a['news']) {
            $out->post('acted_public', $words);
        }
        $out->result = array_filter($gives) + ($converted === null ? [] : ['converted' => $converted]);
        return $out;
    }

    /**
     * An action's `convert`: acres of the `from` land type become `to` (a type, or `item`: the type the player picked),
     * `acres` a use or a `share` of the from land a use, times the amount.
     * @param array<string,mixed> $c @param array<string,mixed> $params
     * @return array{0:EmpireState, 1:array{from:string, to:string, acres:int}}
     * @throws GameError nothing_to_convert, bad_item
     */
    protected function convert(EmpireState $s, array $c, array $params, int $times): array
    {
        $from = (string)$c['from'];
        $to = $c['to'] === 'item' ? (string)($params['item'] ?? '') : (string)$c['to'];
        if (!isset($this->landTypes()[$to]) || $to === $from) {
            throw new GameError('bad_item', ['item' => $to]);
        }
        $have = $s->land[$from] ?? 0;
        $want = isset($c['acres']) ? (int)$c['acres'] * $times : (int)floor($have * min(1.0, (float)$c['share'] * $times) + 1e-9);
        $n = min($have, $want);
        if ($n < 1) {
            throw new GameError('nothing_to_convert', ['land_type' => $from]);
        }
        $land = $s->land;
        $land[$from] = $have - $n;
        $land[$to] = ($land[$to] ?? 0) + $n;
        return [$s->with(['land' => $land]), ['from' => $from, 'to' => $to, 'acres' => $n]];
    }

    /** An ordinary attack's power is left as the battle worked it out. */
    public function attackPower(string $type, float $power, EmpireState $attacker, EmpireState $defender): float
    {
        return $power;
    }

    /** An ordinary defence's power is left as the battle worked it out. */
    public function defencePower(string $type, float $power, EmpireState $attacker, EmpireState $defender, array $units): float
    {
        return $power;
    }

    public function battleMorale(EmpireState $state): float
    {
        return $this->combat()['morale'][$state->unrest] ?? 1.0;
    }

    public function mayCast(EmpireState $state, string $op): bool
    {
        return true;
    }

    public function opChance(string $op, float $ratio, EmpireState $caster, EmpireState $target): array
    {
        $def = $this->ops()[$op] ?? throw new \InvalidArgumentException("Unknown op '$op'");
        [$low, $high] = $this->combat()['luck'];
        $difficulty = (float)$def['difficulty'];
        if (is_infinite($ratio)) {
            $chance = 1.0;
        } elseif ($ratio <= 0) {
            $chance = 0.0;
        } elseif ($high <= $low) {
            $chance = $ratio * $low >= $difficulty ? 1.0 : 0.0;
        } else {
            $chance = max(0.0, min(1.0, ($high - $difficulty / $ratio) / ($high - $low)));
        }
        $exposure = (float)($def['exposure'] ?? 0.5) * $this->modifier($caster, 'exposure');
        return ['chance' => $chance, 'exposure' => max(0.0, min(1.0, $exposure))];
    }

    public function opOutcome(string $op, bool $success, float $ratio, EmpireState $caster, EmpireState $target): array
    {
        return ['caster' => $caster, 'target' => $target, 'effects' => [], 'notices' => [], 'result' => []];
    }

    public function fight(string $type, EmpireState $attacker, array $sent, EmpireState $defender, Random $random): array
    {
        return (new Battle($this, $random))->fight($attacker, $sent, $defender, $type);
    }

    public function extraDefenders(string $type, EmpireState $defender): array
    {
        return [];
    }

    public function settleExtraDefenders(string $type, EmpireState $defender, array $extra, array $survivors): EmpireState
    {
        return $defender;
    }

    /**
     * A won attack takes the attack type's `takes`, `share` of it: people and resources move to the attacker, each
     * land type's acres too, and buildings are destroyed. A lost attack does nothing more.
     */
    public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
    {
        $out = ['attacker' => $attacker, 'defender' => $defender, 'gains' => [], 'destroyed' => [], 'effects' => []];
        if (!$battle['won']) {
            return $out;
        }
        $takes = (string)($this->attackTypes()[$type]['takes'] ?? '');
        if ($takes === 'people') {
            $n = (int)floor($defender->population * $share);
            if ($n > 0) {
                $out['defender'] = $defender->with(['population' => $defender->population - $n]);
                $out['attacker'] = $attacker->with(['population' => $attacker->population + $n]);
                $out['gains'] = ['population' => $n];
            }
            return $out;
        }
        if (!in_array($takes, ['land', 'resources', 'buildings'], true)) {
            return $out;
        }
        $from = $defender->{$takes};
        $to = $attacker->{$takes};
        $moved = [];
        // acres under buildings can't be taken: each land type gives at most its free acres, and all at most the free total
        $free = $takes === 'land' && Limits::usesAcres($this) ? Limits::free($this, $defender) : null;
        foreach ($from as $key => $amount) {
            if ($takes === 'resources' && ($this->resources()[$key]['safe'] ?? false) === true) {
                continue; // a resource marked safe can't be taken
            }
            $n = (int)floor($amount * $share);
            if ($free !== null) {
                $n = min($n, $free['types'][$key] ?? 0, $free['total']);
                $free['total'] -= max(0, $n);
            }
            if ($n < 1) {
                continue;
            }
            $from[$key] = $amount - $n;
            $moved[$key] = $n;
            if ($takes !== 'buildings') {
                $to[$key] = ($to[$key] ?? 0) + $n;
            }
        }
        $out['defender'] = $defender->with([$takes => $from]);
        if ($takes === 'land' && ($this->attackTypes()[$type]['captured'] ?? null) === 'unsettled') {
            // captured land arrives without a type, for the attacker to settle
            $out['attacker'] = $attacker->with(['unsettled' => $attacker->unsettled + array_sum($moved)]);
            $out['gains'] = ['unsettled' => array_sum($moved)];
            return $out;
        }
        $out['attacker'] = $attacker->with([$takes => $to]);
        $out[$takes === 'buildings' ? 'destroyed' : 'gains'] = $moved;
        return $out;
    }

    /** The product of every modifier with this name that applies to the empire this turn (1.0 when none). */
    public function modifier(EmpireState $state, string $name, ?string $action = null): float
    {
        $m = 1.0;
        if ($state->race !== null) {
            $m *= $this->races()[$state->race]['modifiers'][$name] ?? 1.0;
        }
        foreach ($this->buildings() as $k => $b) {
            $owned = $state->buildings[$k] ?? 0;
            if ($owned > 0 && isset($b['modifiers'][$name])) {
                // per_building: each one owned adds the modifier's share again (1.05 x 3 owned = 1.15)
                $m *= ($b['per_building'] ?? false) ? 1 + ($b['modifiers'][$name] - 1) * $owned : $b['modifiers'][$name];
            }
        }
        if ($action !== null) {
            $m *= $this->actions()[$action]['boost'][$name] ?? 1.0;
        }
        foreach ($this->chosen($state) as $mods) {
            $m *= $mods[$name] ?? 1.0;
        }
        foreach ($this->roundWide as $wide) {
            $m *= $wide['modifiers'][$name] ?? 1.0;
        }
        return $m * ($state->effects[$name] ?? 1.0);
    }

    /** The sum of every bonus with this name (a `+` modifier) that applies to the empire this turn (0.0 when none). */
    public function bonus(EmpireState $state, string $name, ?string $action = null): float
    {
        $b = 0.0;
        if ($state->race !== null) {
            $b += $this->races()[$state->race]['modifiers'][$name] ?? 0.0;
        }
        foreach ($this->buildings() as $k => $def) {
            $owned = $state->buildings[$k] ?? 0;
            if ($owned > 0) {
                $b += ($def['modifiers'][$name] ?? 0.0) * (($def['per_building'] ?? false) ? $owned : 1);
            }
        }
        if ($action !== null) {
            $b += $this->actions()[$action]['boost'][$name] ?? 0.0;
        }
        foreach ($this->chosen($state) as $mods) {
            $b += $mods[$name] ?? 0.0;
        }
        foreach ($this->roundWide as $wide) {
            $b += $wide['modifiers'][$name] ?? 0.0;
        }
        return $b + ($state->effects[$name] ?? 0.0);
    }

    public function modifierSources(EmpireState $state): array
    {
        $out = [];
        $race = $state->race === null ? [] : ($this->races()[$state->race]['modifiers'] ?? []);
        if ($race !== []) {
            $out[] = ['kind' => 'race', 'key' => (string)$state->race, 'count' => 1, 'modifiers' => array_map('floatval', $race)];
        }
        foreach ($this->buildings() as $k => $b) {
            $owned = $state->buildings[$k] ?? 0;
            if ($owned < 1 || ($b['modifiers'] ?? []) === []) {
                continue;
            }
            $mods = [];
            foreach ($b['modifiers'] as $name => $value) {
                $name = (string)$name;
                $mods[$name] = !($b['per_building'] ?? false) ? (float)$value
                    : (str_starts_with($name, '+') ? $value * $owned : 1 + ($value - 1) * $owned);
            }
            $out[] = ['kind' => 'building', 'key' => (string)$k, 'count' => $owned, 'modifiers' => $mods];
        }
        foreach ($state->settings as $key => $value) {
            $def = $this->config['empire_settings'][$key] ?? null;
            $mods = $def !== null && $def['kind'] === 'choice' && is_string($value) ? ($def['options'][$value]['modifiers'] ?? []) : [];
            if ($mods !== []) {
                $out[] = ['kind' => 'setting', 'key' => $key . ':' . $value, 'count' => 1, 'modifiers' => array_map('floatval', $mods)];
            }
        }
        foreach ($this->roundWide as $wide) {
            $out[] = ['kind' => 'round', 'key' => 'round:' . $wide['key'], 'count' => 1, 'modifiers' => $wide['modifiers'],
                'name' => $wide['name']];
        }
        return $out;
    }

    /** The config as the package gives it: what the round modifiers were applied to, when there are any. @return array<string,mixed> */
    private function unmodified(): array
    {
        return is_array($this->config['round_base'] ?? null) ? $this->config['round_base'] : $this->config;
    }

    public function roundModifiers(): array
    {
        return RoundModifiers::catalogue($this->unmodified());
    }

    /**
     * The choice in the order it applies, checked by RulesetSchema and by this ruleset's own class: a class may refuse
     * a config the schema allows (a table naming an attack type a modifier removed), and such a choice must be refused
     * here, before a round starts with it.
     */
    public function chooseRoundModifiers(array $keys): array
    {
        $keys = RoundModifiers::choose($this->unmodified(), $keys);
        if ($keys !== []) {
            $this->withRoundModifiers($keys);
        }
        return $keys;
    }

    public function activeRoundModifiers(): array
    {
        $active = $this->config['round_active'] ?? [];
        return is_array($active) ? array_values(array_map('strval', $active)) : [];
    }

    public function withRoundModifiers(array $keys): RulesetInterface
    {
        $config = RoundModifiers::apply($this->unmodified(), $keys);
        return self::build(static::class, $config, $keys);
    }

    public function roundGoals(): array
    {
        return RoundGoals::catalogue($this->unmodified());
    }

    public function chooseRoundGoal(mixed $key, mixed $target): array
    {
        return RoundGoals::choose($this->unmodified(), $key, $target);
    }

    public function seasons(): array
    {
        return RoundSeasons::catalogue($this->unmodified());
    }

    public function chooseSeason(mixed $key): array
    {
        $c = $this->unmodified();
        $def = RoundSeasons::find($c, $key);
        return ['key' => (string)$key, 'name' => $def['name'], 'description' => $def['description'], 'days' => $def['days'],
            'modifiers' => $this->chooseRoundModifiers($def['modifiers']),
            'goal' => $def['goal'] === null ? null : RoundGoals::choose($c, $def['goal']['key'], $def['goal']['target']),
            'tournament' => $def['tournament'], 'signup_hours' => $def['signup_hours']];
    }

    /**
     * A ruleset class built with a round-modified config; the class's own refusal of it becomes InvalidRoundModifiers.
     * @param class-string $class @param array<string,mixed> $config @param list<string> $keys
     * @throws InvalidRoundModifiers
     */
    public static function build(string $class, array $config, array $keys): RulesetInterface
    {
        try {
            $ruleset = new $class($config);
        } catch (InvalidRoundModifiers $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new InvalidRoundModifiers(array_values(array_map('strval', $keys)), [$e->getMessage()]);
        }
        if (!$ruleset instanceof RulesetInterface) {
            throw new \LogicException("$class must implement RulesetInterface");
        }
        return $ruleset;
    }

    /**
     * The modifiers of the options the empire has chosen in its choice settings.
     * @return list<array<string,float>>
     */
    private function chosen(EmpireState $state): array
    {
        $out = [];
        foreach ($state->settings as $key => $value) {
            $def = $this->config['empire_settings'][$key] ?? null;
            if ($def !== null && $def['kind'] === 'choice' && is_string($value)) {
                $out[] = $def['options'][$value]['modifiers'] ?? [];
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- the tick

    public function tick(EmpireState $state, TickContext $context): TickReport
    {
        if ($context->action !== null && !isset($this->actions()[$context->action])) {
            throw new \InvalidArgumentException("Unknown action '{$context->action}'");
        }
        $report = new TickReport($state);
        $flags = ['hungry' => false, 'unpaid' => false];
        $people = $this->population() !== [];
        $report->state = $this->construct($report->state, $context, $report);
        $report->state = $this->explore($report->state, $context, $report);
        $report->state = $this->produce($report->state, $context, $report);
        if ($people) {
            $report->state = $this->collectTax($report->state, $context, $report);
        }
        $report->state = $this->payUpkeep($report->state, $context, $report, $flags);
        if ($people) {
            $report->state = $this->feed($report->state, $context, $report, $flags);
            $report->state = $this->grow($report->state, $context, $report, $flags);
        }
        $report->state = $this->decay($report->state, $context, $report);
        $report->state = $this->moveMeters($report->state, $context, $report, $flags);
        if ($this->unrestLevels() !== []) {
            $report->state = $this->unrest($report->state, $context, $report, $flags);
        }
        return $report;
    }

    protected function construct(EmpireState $s, TickContext $c, TickReport $r): EmpireState
    {
        if ($s->queue === []) {
            return $s;
        }
        $queue = [];
        $buildings = $s->buildings;
        foreach ($s->queue as $q) {
            $q['left'] = round($q['left'] - $c->scale, 6);
            if ($q['left'] > 1e-6) {
                $queue[] = $q;
                continue;
            }
            $buildings[$q['building']] = ($buildings[$q['building']] ?? 0) + $q['count'];
            $r->add('constructed', ['building' => $q['building'], 'count' => $q['count']]);
        }
        return $s->with(['queue' => $queue, 'buildings' => $buildings]);
    }

    protected function explore(EmpireState $s, TickContext $c, TickReport $r): EmpireState
    {
        $a = $c->action !== null ? $this->actions()[$c->action] : [];
        if (!isset($a['explore'])) {
            return $s;
        }
        $acres = (int)round($a['explore'] * $this->modifier($s, 'explore', $c->action));
        if ($acres < 1) {
            return $s;
        }
        $land = $s->land;
        $land[$a['land_type']] = ($land[$a['land_type']] ?? 0) + $acres;
        $r->add('explored', ['acres' => $acres, 'land_type' => $a['land_type']]);
        return $s->with(['land' => $land]);
    }

    /** Ordinary land makes what its land type `produces`. */
    public function landOutput(EmpireState $state, string $landType, array $produces, TickContext $context): array
    {
        return $produces;
    }

    /**
     * A source's output split by its `mix`, a shares setting: each target makes its `produces` amount times its share,
     * and the setting's rest target makes its amount times what is left. Without a mix, the output as it is.
     * @param array<string,mixed> $def @param array<string,int|float> $produces @return array<string,int|float>
     */
    protected function mixed(EmpireState $s, array $def, array $produces): array
    {
        if (!isset($def['mix'])) {
            return $produces;
        }
        $shares = (array)$this->setting($s, (string)$def['mix']);
        $rest = (string)$this->empireSettings()[$def['mix']]['rest'];
        $shares[$rest] = max(0, 100 - array_sum($shares));
        $out = [];
        foreach ($produces as $target => $amount) {
            $out[$target] = $amount * ($shares[$target] ?? 0) / 100;
        }
        return $out;
    }

    protected function produce(EmpireState $s, TickContext $c, TickReport $r): EmpireState
    {
        $gain = [];
        foreach ($s->land as $k => $n) {
            if ($n > 0 && isset($this->landTypes()[$k])) {
                $output = $this->mixed($s, $this->landTypes()[$k],
                    $this->landOutput($s, $k, $this->landTypes()[$k]['produces'] ?? [], $c));
                foreach ($output as $target => $amount) {
                    $gain[$target] = ($gain[$target] ?? 0) + $n * $amount;
                }
            }
        }
        $sources = [
            [$this->buildings(), $s->buildings],
            [$this->jobs(), $s->workers],
        ];
        foreach ($sources as $i => [$defs, $owned]) {
            foreach ($owned as $k => $n) {
                $skill = $i === 1 ? $this->skillShare($s, (string)$k) : 1.0;
                foreach ($this->mixed($s, $defs[$k] ?? [], $defs[$k]['produces'] ?? []) as $target => $amount) {
                    $gain[$target] = ($gain[$target] ?? 0) + $n * $amount * $skill;
                }
            }
        }
        $resources = $s->resources;
        $units = $s->units;
        foreach ($gain as $target => $amount) {
            $made = (int)round($amount * $c->scale * $this->modifier($s, "production.$target", $c->action));
            if ($made <= 0) {
                continue;
            }
            if (isset($this->resources()[$target])) {
                $resources[$target] = ($resources[$target] ?? 0) + $made;
            } else {
                $max = $this->units()[$target]['max'] ?? null;
                $made = $max === null ? $made : max(0, min($made, $max - ($units[$target] ?? 0)));
                if ($made === 0) {
                    continue;
                }
                $units[$target] = ($units[$target] ?? 0) + $made;
            }
            $r->add('produced', ['target' => $target, 'amount' => $made]);
        }
        return $s->with(['resources' => $resources, 'units' => $units]);
    }

    /** A job's workers' average skill over the job's skill.max (1 for a job without skill). */
    protected function skillShare(EmpireState $s, string $job): float
    {
        $skill = $this->jobs()[$job]['skill'] ?? null;
        return $skill === null ? 1.0 : ($s->skills[$job] ?? (float)$skill['start']) / $skill['max'];
    }

    protected function collectTax(EmpireState $s, TickContext $c, TickReport $r): EmpireState
    {
        $pop = $this->config['population'];
        $tax = (int)round($s->population * $pop['tax_per_person'] * $s->taxRate / 100 * $c->scale
            * $this->modifier($s, 'income', $c->action));
        if ($tax <= 0) {
            return $s;
        }
        $money = (string)$this->resourceWithRole('money');
        $r->add('taxes', ['amount' => $tax, 'resource' => $money]);
        $shared = $this->sharedTax();
        $cut = 0;
        if ($shared !== null && $shared['of'] === 'income') {
            $cut = (int)floor($tax * $this->sharedTaxRate($c) + 1e-9);
            if ($cut > 0) {
                $r->pool($shared['pool'], $cut);
                $r->add('shared_tax', ['amount' => $cut, 'resource' => $money]);
            }
        }
        return $s->with(['resources' => [$money => $s->resource($money) + $tax - $cut] + $s->resources]);
    }

    /** @param array{hungry:bool,unpaid:bool} $flags */
    protected function payUpkeep(EmpireState $s, TickContext $c, TickReport $r, array &$flags): EmpireState
    {
        $cost = [];
        $sources = [
            [$this->landTypes(), $s->land, 'upkeep'],
            [$this->buildings(), $s->buildings, 'upkeep'],
            [$this->units(), $s->units, 'upkeep'],
            [$this->jobs(), $s->workers, 'wage'],
        ];
        foreach ($sources as [$defs, $owned, $field]) {
            foreach ($owned as $k => $n) {
                foreach ($defs[$k][$field] ?? [] as $res => $amount) {
                    $cost[$res] = ($cost[$res] ?? 0) + $n * $amount;
                }
            }
        }
        $resources = $s->resources;
        $wages = [];
        foreach ($s->workers as $k => $n) {
            foreach ($this->jobs()[$k]['wage'] ?? [] as $res => $amount) {
                $wages[$res] = ($wages[$res] ?? 0) + $n * $amount;
            }
        }
        $wage = $this->modifier($s, 'wage', $c->action);
        $rules = $this->debtRules();
        $debt = $s->debt;
        $shared = $this->sharedTax();
        $owing = $rules === null ? [] : array_fill_keys(array_keys(array_filter($debt)), 0);
        foreach ($cost + $owing as $res => $amount) {
            $amount += ($wages[$res] ?? 0) * ($wage - 1);
            $due = max(0, (int)round($amount * $c->scale * $this->modifier($s, "upkeep.$res", $c->action)));
            $owed = $debt[$res] ?? 0;
            if ($due <= 0 && ($owed <= 0 || !$s->autoPayDebt)) {
                continue;
            }
            $have = $resources[$res] ?? 0;
            // without debt everything is due; with it, the due share must be paid and the rest may wait
            $must = $rules === null ? $due : (int)ceil($due * $rules['due_share'] - 1e-9);
            $paid = min($have, $rules !== null && $s->autoPayDebt ? $due + $owed : $must);
            $towardDue = min($paid, $due);
            $resources[$res] = $have - $paid;
            if ($due > 0) {
                $r->add('upkeep', ['resource' => $res, 'amount' => $towardDue]);
            }
            if ($towardDue < $must) {
                $flags['unpaid'] = true;
                $r->add('unpaid', ['resource' => $res, 'short' => $must - $towardDue]);
            }
            if ($rules !== null) {
                $cleared = $paid - $towardDue;
                $added = $due - $towardDue;
                if ($added > 0) {
                    $r->add('debt', ['resource' => $res, 'amount' => $added]);
                }
                if ($cleared > 0) {
                    $r->add('debt_paid', ['resource' => $res, 'amount' => $cleared]);
                }
                $debt[$res] = $owed - $cleared + $added;
                if ($debt[$res] <= 0) {
                    unset($debt[$res]);
                }
            }
            $this->collect($r, 'upkeep', $res, $towardDue);
            if ($shared !== null && $shared['of'] === 'upkeep' && $this->feature('pools')[$shared['pool']]['resource'] === $res) {
                $cut = min($resources[$res], (int)floor($towardDue * $this->sharedTaxRate($c) + 1e-9));
                if ($cut > 0) {
                    $resources[$res] -= $cut;
                    $r->pool($shared['pool'], $cut);
                    $r->add('shared_tax', ['amount' => $cut, 'resource' => $res]);
                }
            }
        }
        return $s->with(['resources' => $resources, 'debt' => $debt]);
    }

    /**
     * Pay the share of $paid that round pools collect from a source (`upkeep`) into each pool holding that resource.
     */
    protected function collect(TickReport $r, string $source, string $resource, int $paid): void
    {
        foreach ($this->feature('pools') ?? [] as $pool => $p) {
            $n = (int)floor($paid * ($p['collects'][$source] ?? 0) + 1e-9);
            if ($p['resource'] === $resource && $n > 0) {
                $r->pool((string)$pool, $n);
            }
        }
    }

    /** @param array{hungry:bool,unpaid:bool} $flags */
    protected function feed(EmpireState $s, TickContext $c, TickReport $r, array &$flags): EmpireState
    {
        $food = $this->resourceWithRole('food');
        if ($food === null) {
            return $s;
        }
        $pop = $this->config['population'];
        $need = $s->population * $pop['food_per_person'];
        foreach ($s->units as $k => $n) {
            $need += $n * ($this->units()[$k]['food'] ?? 0);
        }
        $need = (int)ceil($need * $c->scale * $this->modifier($s, 'food_consumption', $c->action) - 1e-9);
        if ($need <= 0) {
            return $s;
        }
        $have = $s->resource($food);
        if ($have >= $need) {
            $r->add('fed', ['amount' => $need]);
            return $s->with(['resources' => [$food => $have - $need] + $s->resources]);
        }
        $flags['hungry'] = true;
        $short = $need - $have;
        $lost = (int)round($s->population * ($pop['starvation_loss'] ?? 0) * $short / $need);
        $r->add('famine', ['short' => $short, 'lost' => $lost]);
        return $s->with([
            'resources' => [$food => 0] + $s->resources,
            'population' => max(0, $s->population - $lost),
        ]);
    }

    /** Housing capacity: base_housing plus land and building housing, times the housing modifier. */
    public function capacity(EmpireState $s): int
    {
        $cap = (float)($this->config['population']['base_housing'] ?? 0);
        foreach ($s->land as $k => $n) {
            $cap += $n * ($this->landTypes()[$k]['housing'] ?? 0);
        }
        foreach ($s->buildings as $k => $n) {
            $cap += $n * ($this->buildings()[$k]['housing'] ?? 0);
        }
        return (int)round($cap * $this->modifier($s, 'housing'));
    }

    /** @param array{hungry:bool,unpaid:bool} $flags */
    protected function grow(EmpireState $s, TickContext $c, TickReport $r, array &$flags): EmpireState
    {
        $pop = $this->config['population'];
        $cap = $this->capacity($s);
        $change = 0;
        if ($s->population < $cap && !$flags['hungry']) {
            $rate = $pop['growth'] * $c->scale * $this->modifier($s, 'growth', $c->action);
            $change = min($cap - $s->population, (int)round($s->population * $rate));
        } elseif ($s->population > $cap) {
            $change = -(int)round(($s->population - $cap) * ($pop['overcrowd_loss'] ?? 0.1) * $c->scale);
        }
        if ($change === 0) {
            return $s;
        }
        $r->add('population', ['change' => $change, 'capacity' => $cap]);
        return $s->with(['population' => $s->population + $change]);
    }

    protected function decay(EmpireState $s, TickContext $c, TickReport $r): EmpireState
    {
        $resources = $s->resources;
        foreach ($this->resources() as $k => $def) {
            $rate = ($def['decay'] ?? 0) * $this->modifier($s, "decay.$k", $c->action);
            $lost = (int)min($resources[$k] ?? 0, round(($resources[$k] ?? 0) * $rate * $c->scale));
            if ($lost > 0) {
                $resources[$k] -= $lost;
                $r->add('decay', ['resource' => $k, 'amount' => $lost]);
            }
        }
        return $s->with(['resources' => $resources]);
    }

    /** @param array{hungry:bool,unpaid:bool} $flags */
    protected function moveMeters(EmpireState $s, TickContext $c, TickReport $r, array &$flags): EmpireState
    {
        $defs = $this->meters();
        if ($defs === []) {
            return $s;
        }
        $use = $c->action !== null ? ($this->actions()[$c->action]['meters'] ?? []) : [];
        $meters = $s->meters;
        foreach ($defs as $k => $m) {
            $before = $meters[$k] ?? $m['start'];
            $v = $before + ($use[$k] ?? 0)
                + ($flags['hungry'] ? $m['hungry'] * $c->scale : 0) + ($flags['unpaid'] ? $m['unpaid'] * $c->scale : 0);
            if ($m['toward'] !== null && $m['drift'] > 0) {
                $step = $m['drift'] * $c->scale;
                $v = $v < $m['toward'] ? min($m['toward'], $v + $step) : max($m['toward'], $v - $step);
            }
            $v = round(max($m['min'], min($m['max'], $v)), 4);
            $meters[$k] = $v;
            if (abs($v - $before) >= 0.00005) {
                $r->add('meter', ['meter' => $k, 'change' => round($v - $before, 4), 'value' => $v]);
            }
        }
        return $s->with(['meters' => $meters]);
    }

    /** @param array{hungry:bool,unpaid:bool} $flags */
    protected function unrest(EmpireState $s, TickContext $c, TickReport $r, array &$flags): EmpireState
    {
        $levels = $this->unrestLevels();
        $i = array_search($s->unrest, $levels, true);
        $i = $i === false ? 0 : $i;
        $meter = $this->config['unrest']['meter'] ?? null;
        if ($meter !== null) {
            $next = count($levels) - 1;
            foreach ($this->config['unrest']['thresholds'] as $level => $min) {
                if ($s->meter($meter) >= $min) {
                    $next = $level;
                    break;
                }
            }
        } else {
            $worse = (int)$flags['hungry'] + (int)$flags['unpaid'];
            $next = $worse > 0 ? min(count($levels) - 1, $i + $worse) : max(0, $i - 1);
        }
        if ($levels[$next] === $s->unrest) {
            return $s;
        }
        $r->add($next > $i ? 'unrest_worse' : 'unrest_better', ['level' => $levels[$next]]);
        return $s->with(['unrest' => $levels[$next]]);
    }

    // ---------------------------------------------------------------- score and the day

    public function score(EmpireState $state): int
    {
        $w = $this->config['score'];
        $score = $state->totalLand() * ($w['land'] ?? 0) + $state->population * ($w['population'] ?? 0);
        foreach (['resources' => $state->resources, 'units' => $state->units, 'buildings' => $state->buildings] as $field => $owned) {
            foreach ($w[$field] ?? [] as $k => $weight) {
                $score += ($owned[$k] ?? 0) * $weight;
            }
        }
        return (int)round($score);
    }

    /**
     * The optional `networth` weights: per acre (`land`), plus per acre of a type (`land_types`), per person
     * (`population`), and per resource, unit, building and worker (`resources`, `units`, `buildings`, `workers`).
     * Without the section, net worth is 0.
     */
    public function networth(EmpireState $state): int
    {
        $w = $this->config['networth'] ?? null;
        if (!is_array($w)) {
            return 0;
        }
        $worth = $state->totalLand() * ($w['land'] ?? 0) + $state->population * ($w['population'] ?? 0);
        foreach (['land_types' => $state->land, 'resources' => $state->resources, 'units' => $state->units,
            'buildings' => $state->buildings, 'workers' => $state->workers] as $field => $owned) {
            foreach ($w[$field] ?? [] as $k => $weight) {
                $worth += ($owned[$k] ?? 0) * $weight;
            }
        }
        return (int)round($worth);
    }

    /**
     * The optional `ranking_columns`: column key => what it shows. `land`, `population`, `networth`, a whole field
     * (`units`, `buildings`, `workers`: their total), or one item as `<field>.<key>` (`resources.gold`,
     * `land.plains`, `units.soldier`, `buildings.house`, `workers.miner`, `meters.morale`).
     */
    public function rankingColumns(EmpireState $state): array
    {
        $out = [];
        foreach ($this->config['ranking_columns'] ?? [] as $key => $source) {
            $out[(string)$key] = self::column($state, (string)$source, $this);
        }
        return $out;
    }

    /** One ranking column's number. */
    private static function column(EmpireState $s, string $source, self $r): int|float
    {
        if ($source === 'population') {
            return $s->population;
        }
        if ($source === 'networth') {
            return $r->networth($s);
        }
        [$field, $item] = array_pad(explode('.', $source, 2), 2, null);
        $owned = match ($field) {
            'resources' => $s->resources,
            'land' => $s->land,
            'units' => $s->units,
            'buildings' => $s->buildings,
            'workers' => $s->workers,
            'meters' => $s->meters,
            default => [],
        };
        return $item === null ? array_sum($owned) : $owned[$item] ?? 0;
    }

    /**
     * The optional daily_prize: the top empires by score (ties to the older empire) each get its resources.
     */
    public function daily(World $world, array $empires, Random $random): array
    {
        $prize = $this->config['daily_prize'] ?? null;
        $scores = array_map(static fn(array $e): int => $e['score'], $empires);
        if ($prize === null || $scores === []) {
            return [];
        }
        uksort($scores, static fn(int $a, int $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);
        $out = [];
        foreach (array_slice(array_keys($scores), 0, (int)($prize['top'] ?? 1)) as $i => $empire) {
            $resources = array_map('intval', $prize['resources']);
            $pools = [];
            if (isset($prize['pool'])) {
                // the pool's resource is paid out of the pool, as far as it holds
                $res = $this->feature('pools')[$prize['pool']]['resource'];
                $pools[(string)$prize['pool']] = -($resources[$res] ?? 0);
                unset($resources[$res]);
            }
            $out[] = ['event' => 'daily_prize', 'empire' => $empire, 'params' => ['rank' => $i + 1, 'empire' => $empires[$empire]['name']],
                'resources' => $resources, 'pools' => array_filter($pools)];
        }
        return $out;
    }

    /** A config ruleset leaves the choice to each kind's own `chance`; a ruleset class overrides this for more. */
    public function offersFor(World $world, array $empires, Random $random): array
    {
        return [];
    }

    /** A config ruleset has no events of its own that need code; a ruleset class overrides this for its `hook: true` events. */
    public function worldEvent(string $key, World $world, array $empires, Random $random): array
    {
        return [];
    }

    /** A config ruleset keeps no state of its own that the editor must reach; a ruleset class overrides this for its own fields. */
    public function editorFields(EmpireState $state, EditorContext $context): array
    {
        return [];
    }

    /** Every field is refused here, since editorFields() lists none; a class that lists some overrides this to set them. */
    public function editorSet(string $field, string|int|float|bool $value, EmpireState $state, EditorContext $context): EmpireState
    {
        throw new GameError('unknown_field', ['name' => $field]);
    }

    public function nightlyHour(): ?int
    {
        return isset($this->config['nightly']['hour']) ? (int)$this->config['nightly']['hour'] : null;
    }

    /** With nightly.tick, the nightly run is one plain tick; otherwise it changes nothing. */
    public function nightly(EmpireState $state, TickContext $context): TickReport
    {
        return ($this->config['nightly']['tick'] ?? false) ? $this->tick($state, $context) : new TickReport($state);
    }

    public function honours(): array
    {
        return array_map('strval', $this->config['honours'] ?? []);
    }

    public function computer(): array
    {
        $c = is_array($this->config['computer'] ?? null) ? $this->config['computer'] : [];
        $personalities = [];
        foreach (is_array($c['personalities'] ?? null) ? $c['personalities'] : [] as $key => $p) {
            $personalities[(string)$key] = ['aggression' => isset($p['aggression']) ? (float)$p['aggression'] : null,
                'priorities' => array_map('floatval', is_array($p['priorities'] ?? null) ? $p['priorities'] : [])];
        }
        $names = is_array($c['names'] ?? null) ? $c['names'] : [];
        $actions = [];
        foreach (is_array($c['actions'] ?? null) ? $c['actions'] : [] as $key => $a) {
            $a = is_array($a) ? $a : [];
            $actions[(string)$key] = ['weight' => isset($a['weight']) ? (float)$a['weight'] : null,
                'target' => isset($a['target']) ? (string)$a['target'] : null, 'never' => (bool)($a['never'] ?? false)];
        }
        return [
            'strategy' => is_string($c['strategy'] ?? null) ? $c['strategy'] : null,
            'aggression' => (float)($c['aggression'] ?? 1.0),
            'tax' => is_int($c['tax'] ?? null) ? $c['tax'] : null,
            'settings' => is_array($c['settings'] ?? null) ? $c['settings'] : [],
            'personalities' => $personalities,
            'build_order' => array_values(array_map('strval', is_array($c['build_order'] ?? null) ? $c['build_order'] : [])),
            'unit_order' => array_values(array_map('strval', is_array($c['unit_order'] ?? null) ? $c['unit_order'] : [])),
            'names' => ['players' => array_values(array_map('strval', is_array($names['players'] ?? null) ? $names['players'] : [])),
                'empires' => array_values(array_map('strval', is_array($names['empires'] ?? null) ? $names['empires'] : []))],
            'actions' => $actions,
        ];
    }
}

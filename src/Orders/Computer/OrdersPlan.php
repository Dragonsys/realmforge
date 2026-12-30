<?php

declare(strict_types=1);

namespace RealmForge\Orders\Computer;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * One planning of a computer player's orders for the open turn (the work of OrdersStrategy::decide()): the orders it keeps, the attacks it
 * mounts, where its other units go, which of them back a unit that is threatened, and the fall-back places each lists, ending in the
 * moves to play. It sees only the Picture of the side's own board, and every choice it makes is a die from the context's random source, so
 * the same board, personality, difficulty and dice give the same orders.
 *
 * The order of the work: orders already written for the turn are kept unless they undo each other. A unit that can reach a place a rival
 * holds is sent in when it and the units that can back it bring more than the defender holds with, one strong attack at a time and the
 * best first. The rest walk toward ground the ruleset values and the side does not hold yet, the places nobody of the side holds, and the
 * middle of the map (the most connected place, on a map with no middle), or toward a rival for a player who chases them, when that is
 * safe, or hold; a valued place of its own that a rival could take is defended instead. Units left holding then back a neighbour that a
 * rival could push out, lend their support to the attack of the side that needs it most, and, where a unit may back another side's, a
 * player who is not leading backs a weaker side against the leader. Last, each order gets the places its unit would fall back to if it
 * were pushed out, where the ruleset has retreats.
 *
 * @phpstan-type Intent array{kind:string, to:?string, at:?string, from:?string, type:?string, extra:array<string,int|string>, locked:bool, note:string}
 */
final class OrdersPlan
{
    /** How much a unit wants the middle of the map (of a grid or hex map, or the most connected place of a graph), next to the values of 1 to 10 a ruleset gives ground. */
    private const CENTRE_PULL = 0.4;

    /** How much it wants a place the side does not hold yet, where the ruleset shows who holds what: less than the middle, so units fill what lies around them first. */
    private const SPREAD_PULL = 0.3;

    /** The least worth put on defending a valued place that is held and that a rival could take. */
    private const GUARD_PULL = 1.0;

    /** A move must be better than staying by more than this, and the dice only break ties below it (so a far goal on a big map still pulls). */
    private const WORTH_MARGIN = 0.005;
    private const TIE_NOISE = 0.004;

    /** @var array{attack:float, expand:float, risk:int, backing:float, balance:float, chase:float, rally:float} */
    private array $temper;
    private float $skill;
    private float $aggression;
    /** @var array{strategy:?string, aggression:float, personalities:array<string,array{aggression:?float}>, values:array{terrain:array<string,int>, places:array<string,int>}, orders:array<string,array{weight:?int, never:bool, place:?string, extra:array<string,int|string>}>, names:array{players:list<string>, sides:list<string>}} */
    private array $hints;
    private bool $support;
    private bool $foreign;
    private bool $retreats;
    private int $retreatMax;

    /** @var array<int,Intent> */
    private array $intent = [];
    /** @var array<string,int> the place a unit of this side is sent to => the unit */
    private array $claimed = [];
    /** @var array<string,array{from:string, need:int, backing:int, worth:int}> the attacks mounted this turn, by the place attacked: where the striker stands, how many backers it needs and has */
    private array $attacks = [];
    /** @var array<int,int> unit => how many units back its hold */
    private array $backed = [];
    /** @var array<string,true> the places already named first among the fall-back places */
    private array $first = [];
    /** @var array<int,list<string>> */
    private array $fallback = [];
    /** @var array<int,array<string,mixed>> the orders already written for the turn, by unit */
    private array $current = [];
    /** @var array<int,array<string,mixed>> kept orders of support, checked once the movement is planned */
    private array $pending = [];
    /** @var list<array<string,mixed>> */
    private array $sideOrders = [];
    private bool $fresh;

    /** @param array{attack:float, expand:float, risk:int, backing:float, balance:float, chase:float, rally:float} $temper */
    public function __construct(
        private ComputerContext $c,
        private Picture $pic,
        private OrdersRulesetInterface $ruleset,
        array $temper,
        float $skill,
    ) {
        $this->temper = $temper;
        $this->skill = $skill;
        $this->hints = $ruleset->computer();
        $this->aggression = $this->hints['personalities'][$c->personality]['aggression'] ?? $this->hints['aggression'];
        $orders = $ruleset->orderTypes();
        $this->support = $orders['support']['enabled'];
        $this->foreign = $orders['support']['foreign'];
        $rules = $ruleset->resolution();
        $this->retreats = $rules['dislodged'] === 'retreat';
        $this->retreatMax = match ($c->difficulty) {
            'easy' => 1,
            'hard' => $rules['retreat_choices'],
            default => min(2, $rules['retreat_choices']),
        };
        $side = is_array($c->view['side'] ?? null) ? $c->view['side'] : [];
        foreach (is_array($side['orders'] ?? null) ? $side['orders'] : [] as $o) {
            if (is_array($o) && isset($o['unit'])) {
                $this->current[(int)$o['unit']] = $o;
            }
        }
        foreach (is_array($side['side_orders'] ?? null) ? $side['side_orders'] : [] as $o) {
            if (is_array($o)) {
                $this->sideOrders[] = $o;
            }
        }
        $this->fresh = $this->current === [] && $this->sideOrders === [];
    }

    /** @return list<ComputerMove> the orders still to write */
    public function moves(): array
    {
        $this->keep();
        $this->attack();
        $this->advance();
        $this->settleSupports();
        $this->back();
        $this->lend();
        $this->balance();
        $this->special();
        return [...$this->build(), ...$this->sideMoves()];
    }

    // ------------------------------------------------------------------ dice and small helpers

    private function roll(): float
    {
        return $this->c->random->between(0.0, 1.0);
    }

    /** @return array{attack:float, expand:float, risk:int, backing:float, balance:float, chase:float, rally:float} */
    private function t(): array
    {
        return $this->temper;
    }

    /**
     * @param array<string,int|string> $extra
     * @return Intent
     */
    private static function intent(string $kind, ?string $to = null, ?string $at = null, ?string $from = null, string $note = '', bool $locked = false,
        ?string $type = null, array $extra = []): array
    {
        return ['kind' => $kind, 'to' => $to, 'at' => $at, 'from' => $from, 'type' => $type, 'extra' => $extra, 'locked' => $locked, 'note' => $note];
    }

    /** The worth the ruleset puts on holding a place (0 when it names none). */
    private function worth(string $place): int
    {
        $v = $this->hints['values'];
        return max($v['places'][$place] ?? 0, $v['terrain'][$this->pic->terrain[$place] ?? ''] ?? 0);
    }

    /** @return list<array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>}> units with no plan yet */
    private function free(): array
    {
        return array_values(array_filter($this->pic->units, fn(array $u): bool => !isset($this->intent[$u['id']]) && !isset($this->pending[$u['id']])));
    }

    /** Whether the unit of this side on a place is leaving it, for somewhere other than $for. */
    private function leaves(int $unit, string $for): bool
    {
        $i = $this->intent[$unit] ?? null;
        return $i !== null && $i['kind'] === 'move' && $i['to'] !== $for;
    }

    // ------------------------------------------------------------------ the orders already written

    /**
     * Orders written earlier this turn stay, so a later wake never undoes or churns them, unless they work against each other: a move into a
     * place another unit of the side is already sent to, or into one a unit holds. A support is kept once the movement is planned and it
     * still backs something that is going on (settleSupports()).
     */
    private function keep(): void
    {
        foreach ($this->pic->units as $id => $u) {
            $o = $this->current[$id] ?? null;
            if ($o === null) {
                continue;
            }
            $type = (string)($o['type'] ?? '');
            if ($type === 'hold') {
                $this->intent[$id] = self::intent('hold', locked: true);
            } elseif ($type === 'move') {
                $to = (string)($o['to'] ?? '');
                $in = $this->pic->ownAt[$to] ?? null;
                $blocked = $in !== null && $in !== $id && (($this->current[$in]['type'] ?? '') !== 'move' || ($this->current[$in]['to'] ?? null) === $u['place']);
                if ($to === '' || isset($this->claimed[$to]) || $blocked) {
                    continue;
                }
                $this->claimed[$to] = $id;
                $this->intent[$id] = self::intent('move', to: $to, locked: true);
            } elseif ($type === 'support') {
                $this->pending[$id] = $o;
            } else {
                $this->intent[$id] = self::intent('extra', locked: true);
            }
        }
    }

    /** Keep the support orders that still back a hold or a move of this side's plan; the others are dropped, and their units hold. */
    private function settleSupports(): void
    {
        foreach ($this->pending as $id => $o) {
            $at = isset($o['at']) ? (string)$o['at'] : null;
            $from = isset($o['from']) ? (string)$o['from'] : null;
            $to = isset($o['to']) ? (string)$o['to'] : null;
            $ok = false;
            if ($this->support && $at !== null) {
                $held = $this->pic->ownAt[$at] ?? null;
                $ok = $held !== null ? $held !== $id && ($this->intent[$held]['kind'] ?? 'hold') !== 'move' : ($this->foreign && isset($this->pic->foes[$at]));
                if ($ok && $held !== null) {
                    $this->backed[$held] = ($this->backed[$held] ?? 0) + 1;
                }
            } elseif ($this->support && $from !== null && $to !== null) {
                $mover = $this->pic->ownAt[$from] ?? null;
                $ok = $mover !== null && ($this->intent[$mover]['kind'] ?? '') === 'move' && ($this->intent[$mover]['to'] ?? null) === $to;
            }
            unset($this->pending[$id]);
            $this->intent[$id] = $ok ? self::intent('support', to: $to, at: $at, from: $from, locked: true)
                : self::intent('hold', note: 'hold: the support it was given no longer backs anything');
        }
    }

    // ------------------------------------------------------------------ attacks

    /**
     * Send a unit into a place a rival holds when it and the units that can back it bring more than the defender holds with: the unit's
     * power and a support for each helper that could not be cut, against the defender's power and what could back it. The attacks are
     * weighed together, and the one the units can win goes first (the more valued ground first among those, then the one with the most to
     * spare), so the units that back it are not spent on a second, weaker one. A player takes a chance as often as its temper says (and a
     * computer set not to attack, never); one that plays badly now and then goes in short-handed, but only when nothing better was mounted.
     */
    private function attack(): void
    {
        if ($this->aggression <= 0.0) {
            return;
        }
        $chance = min(1.0, $this->t()['attack'] * $this->aggression);
        $places = array_keys(array_filter($this->pic->foes, fn(string|int $place): bool => isset($this->pic->visible[(string)$place]), ARRAY_FILTER_USE_KEY));
        $places = array_map('strval', $places);
        $passed = [];
        while (true) {
            $best = null;
            foreach ($places as $place) {
                $try = isset($passed[$place]) || isset($this->claimed[$place]) ? null : $this->prospect($place);
                if ($try !== null && ($best === null || [$try['short'] > 0, -$try['worth'], $try['short'], $place] < [$best['short'] > 0, -$best['worth'], $best['short'], $best['place']])) {
                    $best = $try;
                }
            }
            if ($best === null) {
                return;
            }
            $place = $best['place'];
            $striker = $best['striker'];
            $passed[$place] = true;
            if ($this->roll() >= $chance) {
                continue;
            }
            if ($best['short'] > 0 && ($this->attacks !== [] || $this->roll() <= $this->skill)) {
                continue;   // too weak, and this player knows it (or has a better attack going already)
            }
            if ($this->pic->threat($place) > $striker['power'] + $this->t()['risk']) {
                continue;   // it would be pushed straight out again
            }
            $spare = $this->skill >= 0.8 && count($best['helpers']) > $best['need'] ? 1 : 0;
            $backers = array_slice($best['helpers'], 0, $best['need'] + $spare);
            $this->intent[$striker['id']] = self::intent('move', to: $place, note: "attack $place");
            $this->claimed[$place] = $striker['id'];
            foreach ($backers as $h) {
                $this->intent[$h['id']] = self::intent('support', to: $place, from: $striker['place'], note: "back the attack on $place");
            }
            $this->attacks[$place] = ['from' => $striker['place'], 'need' => $best['need'], 'backing' => count($backers), 'worth' => $best['worth']];
        }
    }

    /**
     * What an attack on the place a visible rival holds would take: the strongest free unit that could go in, the free units that could
     * back it without being cut (a unit that plays carelessly does not look), how many backers it needs and how many it falls short.
     * @return ?array{place:string, striker:array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>}, helpers:list<array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>}>, need:int, short:int, worth:int}
     */
    private function prospect(string $place): ?array
    {
        $free = $this->free();
        $strikers = array_values(array_filter($free, static fn(array $u): bool => $u['moves'] && in_array($place, $u['reach'], true)));
        if ($strikers === []) {
            return null;
        }
        usort($strikers, static fn(array $a, array $b): int => [$b['power'], $a['id']] <=> [$a['power'], $b['id']]);
        $striker = $strikers[0];
        $need = max(0, $this->pic->defence($place, $this->c->difficulty) + 1 - $striker['power']);
        $helpers = [];
        if ($this->support) {
            foreach ($free as $u) {
                if ($u['id'] !== $striker['id'] && $this->canBack($u, $place)) {
                    $helpers[] = $u;
                }
            }
        }
        return ['place' => $place, 'striker' => $striker, 'helpers' => $helpers, 'need' => $need, 'short' => $need - count($helpers), 'worth' => $this->worth($place)];
    }

    /**
     * Whether a unit can back an attack on the place without losing its support: it stands next to it, and no rival could attack it from
     * anywhere else (a careless player does not look).
     * @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u
     */
    private function canBack(array $u, string $place): bool
    {
        return in_array($place, $u['reach'], true) && ($this->c->difficulty === 'easy' || $this->pic->threat($u['place'], $place) === 0);
    }

    // ------------------------------------------------------------------ the rest of the units

    /**
     * The places a unit would like to be, each with how much. Ground the ruleset values: a place nobody of the side holds is one to go to
     * (a unit stands on its own place already), while one the side holds is not, and is only defended when a rival could take it. Where the
     * ruleset shows who holds what, every place the side does not hold yet pulls a little, so units spread outward from home. The units of
     * rivals it can see when this player chases them, and the middle of the map a little (on a graph, the most connected place), so units
     * make for the contested ground.
     * @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u
     * @return list<array{0:string, 1:float}>
     */
    private function wants(array $u): array
    {
        $out = [];
        $shown = $this->pic->owners !== [];
        foreach (array_keys($this->pic->terrain) as $place) {
            $place = (string)$place;
            $mine = $this->pic->ownAt[$place] ?? null;
            if (!in_array($this->pic->terrain[$place], $u['terrain'], true) || ($mine !== null && $mine !== $u['id'])) {
                continue;
            }
            $w = $this->worth($place);
            if ($this->pic->holds($place)) {
                if ($w > 0 && $this->pic->threat($place) > 0) {
                    $out[] = [$place, max((float)$w, self::GUARD_PULL)];
                }
                continue;
            }
            if ($w > 0) {
                $out[] = [$place, (float)$w];
            }
            if ($shown && $mine === null && !isset($this->pic->foes[$place])) {
                $out[] = [$place, self::SPREAD_PULL];
            }
        }
        if ($this->aggression > 0.0 && $this->t()['chase'] > 0.0) {
            foreach (array_keys($this->pic->foes) as $place) {
                $place = (string)$place;
                if (isset($this->pic->visible[$place]) && in_array($this->pic->terrain[$place] ?? '', $u['terrain'], true)) {
                    $out[] = [$place, 1.5 * $this->t()['chase'] * min(2.0, $this->aggression)];
                }
            }
        }
        $centre = $this->pic->centre() ?? $this->pic->hub($u['terrain']);
        if ($centre !== null && in_array($this->pic->terrain[$centre] ?? '', $u['terrain'], true)) {
            $out[] = [$centre, self::CENTRE_PULL];
        }
        return $out;
    }

    /**
     * How well placed each known place is for the unit: the best of what it wants there, less a step's worth for each step away.
     * @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u
     * @return array<string,float>
     */
    private function potential(array $u): array
    {
        $pot = [];
        foreach ($this->wants($u) as [$place, $w]) {
            foreach ($this->pic->distances($place, $u['terrain']) as $at => $steps) {
                $pot[$at] = max($pot[$at] ?? 0.0, $w / (1 + $steps));
            }
        }
        return $pot;
    }

    /**
     * The places a unit may go to and how much better each is than staying: not onto a place a rival is seen on, not onto one another unit of
     * the side is sent to or holds (a move into one's own unit never succeeds), and, unless $risky, not where a rival could push it out.
     * @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u
     * @return list<array{0:string, 1:float}> best first
     */
    private function options(array $u, bool $risky): array
    {
        $pot = $this->potential($u);
        $here = $pot[$u['place']] ?? 0.0;
        $out = [];
        foreach ($u['reach'] as $q) {
            $own = $this->pic->ownAt[$q] ?? null;
            if (isset($this->claimed[$q]) || (isset($this->pic->foes[$q]) && isset($this->pic->visible[$q])) || ($own !== null && !$this->leaves($own, $u['place']))) {
                continue;
            }
            if (!$risky && $this->pic->threat($q) > $u['power'] + $this->t()['risk']) {
                continue;
            }
            $out[] = [$q, ($pot[$q] ?? 0.0) - $here + $this->roll() * self::TIE_NOISE];
        }
        usort($out, static fn(array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
        return $out;
    }

    /**
     * Where each unit that has no plan goes: toward what it wants when that is safe and this player feels like moving, else it holds. A
     * player who plays badly now and then holds, or goes anywhere it can, without looking at the danger.
     */
    private function advance(): void
    {
        foreach ($this->free() as $u) {
            $id = $u['id'];
            if (!$u['moves']) {
                $this->intent[$id] = self::intent('hold');
                continue;
            }
            $weak = $this->roll() > $this->skill;
            $options = $this->options($u, $weak);
            if ($options === []) {
                $this->intent[$id] = self::intent('hold');
            } elseif ($weak) {
                $pick = $this->roll() < 0.5 ? null : $options[min(count($options) - 1, (int)floor($this->roll() * count($options)))][0];
                $this->go($u, $pick);
            } else {
                $this->go($u, $options[0][1] > self::WORTH_MARGIN && $this->roll() < $this->t()['expand'] ? $options[0][0] : null);
            }
        }
    }

    /** @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u */
    private function go(array $u, ?string $to): void
    {
        if ($to === null) {
            $this->intent[$u['id']] = self::intent('hold');
            return;
        }
        $this->claimed[$to] = $u['id'];
        $this->intent[$u['id']] = self::intent('move', to: $to, note: "advance to $to");
    }

    // ------------------------------------------------------------------ backing

    /** How far a holding unit's place could be overrun: what the rivals next to it could bring, less what it holds with. */
    private function deficit(int $unit): int
    {
        $u = $this->pic->units[$unit];
        return $this->pic->threat($u['place']) - ($u['power'] + ($this->backed[$unit] ?? 0));
    }

    /** @return list<array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>}> units that only hold, which this planning may still change */
    private function idle(): array
    {
        return array_values(array_filter($this->pic->units, fn(array $u): bool => ($this->intent[$u['id']]['kind'] ?? '') === 'hold' && !$this->intent[$u['id']]['locked']));
    }

    /**
     * A unit that holds and that rivals could push out is backed by a neighbour that has nothing better to do (a unit that only holds, and
     * may enter its place), the neighbour with least to fear first. A player backs as often as its temper says.
     */
    private function back(): void
    {
        if (!$this->support) {
            return;
        }
        $holders = array_filter($this->pic->units, fn(array $u): bool => ($this->intent[$u['id']]['kind'] ?? '') === 'hold');
        $worst = [];
        foreach ($holders as $u) {
            $worst[$u['id']] = $this->deficit($u['id']);
        }
        arsort($worst);
        foreach ($worst as $id => $lack) {
            $place = $this->pic->units[$id]['place'];
            while ($lack > 0) {
                $helpers = array_values(array_filter($this->idle(), static fn(array $u): bool => $u['id'] !== $id && in_array($place, $u['reach'], true)));
                if ($helpers === [] || $this->roll() >= $this->t()['backing']) {
                    break;
                }
                usort($helpers, fn(array $a, array $b): int => [$this->deficit($a['id']), $a['id']] <=> [$this->deficit($b['id']), $b['id']]);
                $this->intent[$helpers[0]['id']] = self::intent('support', at: $place, note: "back the hold at $place");
                $this->backed[$id] = ($this->backed[$id] ?? 0) + 1;
                $lack--;
            }
        }
    }

    /**
     * A unit that only holds, with nothing threatened where it stands, lends its support to an attack of this side that it stands next
     * to: first one that still has fewer backers than it needs, then the more valued ground. A player lends as often as its temper says
     * (a careless one less often), so the attacks the side mounts get the units it can spare behind them.
     */
    private function lend(): void
    {
        if (!$this->support || $this->attacks === []) {
            return;
        }
        foreach ($this->idle() as $u) {
            if (($this->backed[$u['id']] ?? 0) > 0) {
                continue;
            }
            $options = [];
            foreach ($this->attacks as $place => $a) {
                $place = (string)$place;
                if ($this->canBack($u, $place)) {
                    $options[] = [$a['backing'] >= $a['need'], -$a['worth'], $place];
                }
            }
            if ($options === [] || $this->roll() >= $this->t()['rally'] * $this->skill) {
                continue;
            }
            sort($options);
            $place = $options[0][2];
            $this->intent[$u['id']] = self::intent('support', to: $place, from: $this->attacks[$place]['from'], note: "lend a hand to the attack on $place");
            $this->attacks[$place]['backing']++;
        }
    }

    /**
     * Where a unit may back another side's, a player who is not leading backs the units of a side the leader is pressing: a unit that
     * holds next to a place where one of them stands, with a leader's unit next to it, backs that hold.
     */
    private function balance(): void
    {
        $lead = $this->pic->leader;
        if (!$this->support || !$this->foreign || $lead === null || $this->t()['balance'] <= 0.0) {
            return;
        }
        foreach ($this->idle() as $u) {
            if ($this->roll() >= $this->t()['balance']) {
                continue;
            }
            foreach ($u['reach'] as $x) {
                $foe = $this->pic->foes[$x][0] ?? null;
                if ($foe === null || $foe['side'] === $lead || !isset($this->pic->visible[$x])) {
                    continue;
                }
                foreach ($this->pic->adjacent[$x] ?? [] as $near) {
                    foreach ($this->pic->foes[$near] ?? [] as $other) {
                        if ($other['side'] === $lead) {
                            $this->intent[$u['id']] = self::intent('support', at: $x, note: "back the hold at $x against the leader");
                            continue 4;
                        }
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------ the ruleset's own orders

    /**
     * The orders of the ruleset's own types that its `computer.orders` hints say how to play. They are rolled once, when the side has written
     * nothing yet this turn: a unit that would only hold carries the order of a unit-scope type, with the weight as its chance (out of 10),
     * and the side-scope ones are in sideMoves(). A type with no hint, or with `never`, is left alone.
     */
    private function special(): void
    {
        if (!$this->fresh) {
            return;
        }
        $side = array_keys($this->ruleset->sideOrders());
        $own = $this->ruleset->unitOrders();
        foreach ($this->hints['orders'] as $type => $hint) {
            if ($hint['never'] || ($hint['weight'] ?? 0) <= 0 || in_array($type, $side, true)) {
                continue;
            }
            // where the ruleset lets the order aim wins over the hint: none takes no place, adjacent only one the unit may reach
            $mode = $own[$type]['place'] ?? null;
            foreach ($this->idle() as $u) {
                if ($this->roll() * 10 >= (int)$hint['weight']) {
                    continue;
                }
                $kind = $mode === 'none' ? 'none' : ($hint['place'] ?? 'none');
                $to = $mode === 'any' ? $this->placeAmong($kind, $u['place'], $this->narrowed($type)) : $this->placeFor($kind, $u['place']);
                if (($kind !== 'none' || in_array($mode, ['adjacent', 'any'], true)) && $to === null) {
                    continue;
                }
                if ($mode === 'adjacent' && !in_array($to, $u['reach'], true)) {
                    continue;
                }
                $this->intent[$u['id']] = self::intent('extra', to: $to, note: "carry out $type", type: $type, extra: $hint['extra']);
            }
        }
    }

    /** @return list<ComputerMove> */
    private function sideMoves(): array
    {
        if (!$this->fresh || !$this->c->has('set_side_order')) {
            return [];
        }
        $out = [];
        foreach ($this->ruleset->sideOrders() as $type => $rule) {
            $hint = $this->hints['orders'][$type] ?? null;
            if ($hint === null || $hint['never'] || ($hint['weight'] ?? 0) <= 0) {
                continue;
            }
            for ($slot = 0; $slot < $rule['per_turn']; $slot++) {
                if ($this->roll() * 10 >= (int)$hint['weight']) {
                    continue;
                }
                $place = $rule['place'] === 'none' ? null : $this->placeAmong($hint['place'] ?? 'valued', null, $this->narrowed($type));
                if ($rule['place'] === 'required' && $place === null) {
                    continue;
                }
                $params = ['type' => $type, 'slot' => $slot + 1] + ($place !== null ? ['place' => $place] : []) + ($hint['extra'] !== [] ? ['extra' => $hint['extra']] : []);
                $move = new ComputerMove('set_side_order', $params, "give the $type order");
                if (!$this->c->wasRefused($move)) {
                    $out[] = $move;
                }
            }
        }
        return $out;
    }

    /**
     * The places the ruleset narrows an order type to for this side (its `orderPlaces()` hook, in the view as `order_places`), or null when the
     * order may name any place of the map.
     * @return ?list<string>
     */
    private function narrowed(string $type): ?array
    {
        $all = $this->c->view['order_places'] ?? null;
        $list = is_array($all) && is_array($all[$type] ?? null) ? $all[$type] : null;
        return $list === null ? null : array_values(array_map('strval', $list));
    }

    /**
     * The place a ruleset's own order names as placeFor() says, but only one of $among when the ruleset narrows the places (null: any). When
     * the place the hint aims at is not on the list, the order goes to the listed place the ruleset values most, then the one nearest the
     * side's units, then the first by key; an empty list leaves the order with no place, so one that needs a place is not given.
     * @param ?list<string> $among
     */
    private function placeAmong(string $kind, ?string $from, ?array $among): ?string
    {
        $to = $this->placeFor($kind, $from);
        if ($to === null || $among === null || in_array($to, $among, true)) {
            return $to;
        }
        $own = array_map(static fn(array $u): string => $u['place'], array_values($this->pic->units));
        usort($among, fn(string $a, string $b): int => [-$this->worth($a), $this->nearest($a, $from, $own), $a] <=> [-$this->worth($b), $this->nearest($b, $from, $own), $b]);
        return $among[0] ?? null;
    }

    /**
     * The place a ruleset's own order names, as its hint says: `own` (the place of one of the side's units, the one given or any), `valued` (the
     * ground the ruleset values most, else the middle of the map (a graph's most connected place), else a place of its own), `frontier` (the place of its units the rivals
     * press hardest), `rival` (a place where a rival is seen, the nearest to its units), `none` (no place).
     */
    private function placeFor(string $kind, ?string $from): ?string
    {
        $own = array_map(static fn(array $u): string => $u['place'], array_values($this->pic->units));
        if ($kind === 'none') {
            return null;
        }
        if ($kind === 'own') {
            return $from ?? ($own === [] ? null : $own[min(count($own) - 1, (int)floor($this->roll() * count($own)))]);
        }
        if ($kind === 'frontier') {
            usort($own, fn(string $a, string $b): int => [-$this->pic->threat($a), $a] <=> [-$this->pic->threat($b), $b]);
            return $own[0] ?? null;
        }
        if ($kind === 'rival') {
            $seen = array_map('strval', array_keys(array_filter($this->pic->foes, fn(string|int $p): bool => isset($this->pic->visible[(string)$p]), ARRAY_FILTER_USE_KEY)));
            usort($seen, fn(string $a, string $b): int => [$this->nearest($a, $from, $own), $a] <=> [$this->nearest($b, $from, $own), $b]);
            return $seen[0] ?? null;
        }
        $best = null;
        $most = 0;
        foreach (array_keys($this->pic->terrain) as $place) {
            $w = $this->worth((string)$place);
            if ($w > $most) {
                [$best, $most] = [(string)$place, $w];
            }
        }
        return $best ?? $this->pic->centre() ?? $this->pic->hub(array_values(array_unique($this->pic->terrain))) ?? $own[0] ?? null;
    }

    /**
     * Steps from the place to the nearest of the side's units (or from $from).
     * @param list<string> $own
     */
    private function nearest(string $place, ?string $from, array $own): int
    {
        $best = PHP_INT_MAX;
        foreach ($from !== null ? [$from] : $own as $o) {
            $best = min($best, $this->pic->distances($place, array_values(array_unique($this->pic->terrain)))[$o] ?? PHP_INT_MAX);
        }
        return $best;
    }

    // ------------------------------------------------------------------ the moves to play

    /**
     * The places a unit would fall back to if it were pushed out, best first: next to it, not where a rival stands, not where another unit of
     * the side holds or is sent, and the safest, the quietest and the nearest to friends first. The first choices are spread over the side's
     * units, since two units that pick the same place both lose it.
     * @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u
     * @param Intent $i
     * @return list<string>
     */
    private function fallbacks(array $u, array $i): array
    {
        if (!$this->retreats) {
            return [];
        }
        if (isset($this->fallback[$u['id']])) {
            return $this->fallback[$u['id']];
        }
        $options = [];
        foreach ($u['reach'] as $q) {
            $own = $this->pic->ownAt[$q] ?? null;
            if (($i['kind'] === 'move' && $q === $i['to']) || isset($this->claimed[$q]) || (isset($this->pic->foes[$q]) && isset($this->pic->visible[$q]))
                || ($own !== null && !$this->leaves($own, $u['place']))) {
                continue;
            }
            $friends = count(array_filter($this->pic->adjacent[$q] ?? [], fn(string $n): bool => isset($this->pic->ownAt[$n])));
            $options[] = [$q, -2.0 * $this->pic->threat($q) - $this->pic->neighbours($q) + 0.5 * $friends - (isset($this->first[$q]) ? 1.5 : 0.0)];
        }
        usort($options, static fn(array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
        $list = array_slice(array_map(static fn(array $o): string => $o[0], $options), 0, $this->retreatMax);
        if ($list !== []) {
            $this->first[$list[0]] = true;
        }
        return $this->fallback[$u['id']] = $list;
    }

    /**
     * @param array{id:int, type:string, place:string, power:int, moves:bool, reach:list<string>, terrain:list<string>} $u
     * @param Intent $i
     */
    private function move(array $u, array $i): ComputerMove
    {
        $p = ['unit' => $u['id']];
        switch ($i['kind']) {
            case 'move':
                $p += ['type' => 'move', 'to' => $i['to']];
                break;
            case 'support':
                $p += ['type' => 'support'] + ($i['at'] !== null ? ['at' => $i['at']] : ['to' => $i['to'], 'from' => $i['from']]);
                break;
            case 'extra':
                $p += ['type' => $i['type']] + ($i['to'] !== null ? ['to' => $i['to']] : []) + ($i['extra'] !== [] ? ['extra' => $i['extra']] : []);
                break;
            default:
                $p += ['type' => 'hold'];
        }
        // only a hold, a move and a support take fall-back places; the game drops them from an order of the ruleset's own type
        $retreat = $i['kind'] === 'extra' ? [] : $this->fallbacks($u, $i);
        if ($retreat !== []) {
            $p['retreat'] = $retreat;
        }
        // the places change as the other units take their orders, so they are no part of which order a refusal was for
        return new ComputerMove('set_order', $p, $i['note'], ['retreat']);
    }

    /**
     * The orders to write. An order the game refused earlier in the session is not asked for again: its unit holds instead, and the units
     * that were to back its move hold too (and if holding was refused as well, the unit is left as it is).
     * @return list<ComputerMove>
     */
    private function build(): array
    {
        $fell = [];
        $moves = [];
        for ($guard = 0; $guard < 6; $guard++) {
            $moves = [];
            $grew = false;
            foreach ($this->pic->units as $id => $u) {
                $i = $this->intent[$id] ?? null;
                if ($i === null || $i['locked']) {
                    continue;
                }
                $move = $this->move($u, isset($fell[$id]) ? self::intent('hold') : $i);
                if ($this->c->wasRefused($move)) {
                    if (!isset($fell[$id])) {
                        $fell[$id] = true;
                        $grew = true;
                    }
                    continue;
                }
                $moves[] = $move;
            }
            foreach ($this->intent as $id => $i) {
                $mover = $i['kind'] === 'support' && $i['from'] !== null ? ($this->pic->ownAt[$i['from']] ?? null) : null;
                if ($mover !== null && isset($fell[$mover]) && !isset($fell[$id])) {
                    $fell[$id] = true;
                    $grew = true;
                }
            }
            if (!$grew) {
                break;
            }
        }
        return $moves;
    }
}

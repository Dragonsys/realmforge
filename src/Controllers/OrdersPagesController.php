<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrderWords;

/**
 * The player's page of an Orders game (/orders): the open turn and when it is settled, the join form for a player with no side, and
 * for a side one plain form for each unit (the order, then a place from those it may reach) and one for each kind of order the side gives
 * as a whole, all of which work without scripts. The forms run the same actions as the JSON API, so every check and every refusal is the API's (docs/ORDERS_PLAN.md#api).
 *
 * The page shows the player's own orders and no one else's: it reads only the side that belongs to the signed-in player.
 */
final class OrdersPagesController
{
    public function __construct(
        private View $view,
        private Game $game,
        private PlayerAuth $auth,
        private Csrf $csrf,
        private Session $session,
        private Lang $lang,
    ) {}

    public function show(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        $round = $overview['round'];
        $side = $overview['side'];
        $data = [
            'title' => $this->lang->page('orders'),
            'flash' => $this->session->takeFlash(),
            'round' => $round,
            'open' => $round !== null && $this->game->rounds->isOpen($round),
            'turn' => $overview['turn'],
            'side' => $side,
        ];
        $sides = $this->game->ruleset->sides();
        if ($side === null) {
            $taken = $round === null ? [] : $this->game->sides->seatsTaken($round['round_id']);
            $data['join'] = ['mode' => $sides['mode'], 'seats' => array_map(fn(string $key): array => ['key' => $key,
                'name' => $this->lang->name($key, 'seat'), 'taken' => in_array($key, $taken, true)], array_keys($sides['seats']))];
            return $this->view->render('orders/home', $data);
        }
        $places = $round === null ? [] : $this->game->map->placeNames($round['round_id']);
        $terrain = $round === null ? [] : $this->game->facts->of($round['round_id'])['terrain'];
        $orders = [];
        foreach ($side['orders'] as $o) {
            $orders[$o['unit']] = $o;
        }
        $placeLabel = fn(string $key): string => ($places[$key] ?? $key) . ' (' . $this->lang->name($terrain[$key] ?? '', 'terrain') . ')';
        $every = [];
        foreach (array_keys($terrain) as $key) {
            $every[(string)$key] = $placeLabel((string)$key);
        }
        asort($every);
        // the places the ruleset narrows an order to, by order type, as labels in the order of the full list; a type that is not here may name any
        $narrow = [];
        if ($round !== null && $side['status'] !== 'out') {
            foreach ($this->game->orderPlaces($round['round_id'], $side['side_id']) as $type => $keys) {
                $narrow[$type] = array_intersect_key($every, array_flip($keys));
            }
        }
        $units = [];
        foreach ($side['units'] as $u) {
            $order = $orders[$u['unit_id']] ?? null;
            $units[] = $u + ['label' => $u['name'] ?? $this->lang->name($u['type'], 'unit'), 'where' => $places[$u['place']] ?? $u['place'],
                'order' => $order, 'summary' => $order === null ? $this->lang->t('orders.no_order') : (new OrderWords($this->lang))->summary($order, $places),
                'reach_labels' => array_combine($u['reach'], array_map($placeLabel, $u['reach'])),
                'next_to_reach' => $this->nextToReach($round['round_id'] ?? 0, $u['reach'], $u['place'], $places),
                'extras' => $this->extrasOf($u['reach'], $narrow)];
        }
        $words = new OrderWords($this->lang);
        $gave = array_map(static fn(array $o): array => $o + ['summary' => $words->side($o, $places)], $side['side_orders']);
        $kinds = [];
        foreach ($this->game->ruleset->sideOrders() as $type => $rule) {
            $used = count(array_filter($gave, static fn(array $o): bool => $o['type'] === $type));
            // an order that has to name a place is not offered when the ruleset leaves it none to name
            if ($rule['place'] === 'required' && ($narrow[$type] ?? [true]) === []) {
                continue;
            }
            $kinds[] = ['type' => $type, 'label' => $this->lang->name($type, 'order'), 'place' => $rule['place'], 'per_turn' => $rule['per_turn'],
                'used' => $used, 'places' => $narrow[$type] ?? null];
        }
        $rules = $this->game->ruleset->resolution();
        return $this->view->render('orders/home', $data + [
            'units' => $units,
            'side_kinds' => $kinds,
            'side_gave' => $gave,
            'side_places' => $every,
            'support' => $this->game->ruleset->orderTypes()['support']['enabled'],
            'retreats' => $rules['dislodged'] === 'retreat' ? $rules['retreat_choices'] : 0,
            'rename' => $sides['rename_units'],
        ]);
    }

    /** A player takes a seat, or a place in a game with spawned sides. */
    public function join(): string
    {
        return $this->act('join', static fn(array $f): array => ['name' => $f['name'] ?? null, 'seat' => $f['seat'] ?? null]);
    }

    /** One unit's order, saved or (with `do` = `clear`) taken back. */
    public function order(): string
    {
        if (($_POST['do'] ?? '') === 'clear') {
            return $this->act('clear_order', static fn(array $f): array => ['unit' => $f['unit'] ?? null]);
        }
        $extras = $this->game->ruleset->unitOrders();
        return $this->act('set_order', static function (array $f) use ($extras): array {
            $place = $f['place'] ?? null;
            $retreat = array_values(array_filter(array_map(static fn(mixed $x): string => is_string($x) ? trim($x) : '',
                is_array($f['retreat'] ?? null) ? $f['retreat'] : []), static fn(string $x): bool => $x !== ''));
            $base = ['unit' => $f['unit'] ?? null, 'retreat' => $retreat];
            $type = (string)($f['type'] ?? '');
            return match (true) {
                $type === 'hold' => $base + ['type' => 'hold'],
                $type === 'move' => $base + ['type' => 'move', 'to' => $place],
                $type === 'support_hold' => $base + ['type' => 'support', 'at' => $place],
                $type === 'support_move' => $base + ['type' => 'support', 'to' => $place, 'from' => $f['from'] ?? null],
                // an order of the ruleset's own type reads only the place select that is for it, and none when it takes no place
                isset($extras[$type]) => $base + ['type' => $type] + match ($extras[$type]['place']) {
                    'none' => [],
                    // a type the ruleset narrows the places of has a list of its own, named for it; the others share one
                    'any' => ['to' => $f['place_any_' . $type] ?? $f['place_any'] ?? null],
                    default => ['to' => $place],
                },
                default => $base + ['type' => $type],
            };
        });
    }

    /** An order the side gives as a whole, saved (naming a slot to replace the order in it) or, with `do` = `clear`, taken back. */
    public function sideOrder(): string
    {
        if (($_POST['do'] ?? '') === 'clear') {
            return $this->act('clear_side_order', static fn(array $f): array => ['slot' => $f['slot'] ?? null]);
        }
        return $this->act('set_side_order', static fn(array $f): array => ['type' => $f['type'] ?? '', 'place' => $f['place'] ?? null, 'slot' => $f['slot'] ?? null]);
    }

    /** A unit is given a name. */
    public function rename(): string
    {
        return $this->act('rename_unit', static fn(array $f): array => ['unit' => $f['unit'] ?? null, 'name' => $f['name'] ?? '']);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Run an action from a form, as the JSON API runs it, and go back to the page with what happened: the form's fields are turned
     * into the action's parameters, and a refusal is shown in the notice with the API's wording.
     * @param callable(array<string,mixed>):array<string,mixed> $params
     */
    private function act(string $action, callable $params): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash($this->lang->t('error.form_expired'), 'error');
            return $this->redirect('/orders');
        }
        $form = array_map(static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v, $_POST);
        try {
            $given = array_filter($params($form), static fn(mixed $v): bool => $v !== null);
            $result = ($this->game->apiActions()[$action]['run'])((int)$player['user_id'], $given);
            $this->session->flash($this->lang->t('orders.done.' . $action, $this->words($action, is_array($result) ? $result : [])));
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/orders');
    }

    /**
     * What a notice says of an action's result.
     * @param array<string,mixed> $result
     * @return array<string,string|int>
     */
    private function words(string $action, array $result): array
    {
        return match ($action) {
            'join', 'rename_unit' => ['name' => (string)($result['name'] ?? '')],
            'clear_order' => ['n' => (int)($result['cleared'] ?? 0)],
            default => [],
        };
    }

    /**
     * The extra order types a unit may be given on the page, each with the place it takes: `none`, `adjacent` (the places the unit may
     * reach, which is also what a type that does not say is offered) or `any` (every place of the map, or the ones the ruleset narrows it to,
     * which `places` then lists with their labels; null for the whole map). A type that needs a neighbour is left out for a unit that has
     * none, and so is an `any` type the ruleset leaves no place to name.
     * @param list<string> $reach the places the unit may reach
     * @param array<string,array<string,string>> $narrow order type => the places the ruleset narrows it to, key => label
     * @return list<array{type:string, label:string, place:string, places:?array<string,string>}>
     */
    private function extrasOf(array $reach, array $narrow): array
    {
        $out = [];
        foreach ($this->game->ruleset->unitOrders() as $type => $rule) {
            $place = $rule['place'] ?? 'adjacent';
            $places = $place === 'any' ? ($narrow[$type] ?? null) : null;
            if (($place !== 'adjacent' || $reach !== []) && $places !== []) {
                $out[] = ['type' => (string)$type, 'label' => $this->lang->name((string)$type, 'order'), 'place' => $place, 'places' => $places];
            }
        }
        return $out;
    }

    /**
     * The places a unit may name as where a supported move starts: those next to a place it may reach, other than its own, by name.
     * @param list<string> $reach
     * @param array<string,string> $places
     * @return array<string,string> place key => name
     */
    private function nextToReach(int $roundId, array $reach, string $own, array $places): array
    {
        $adjacent = $this->game->facts->of($roundId)['adjacent'];
        $out = [];
        foreach ($reach as $to) {
            foreach ($adjacent[$to] ?? [] as $from) {
                if ($from !== $own) {
                    $out[$from] = $places[$from] ?? $from;
                }
            }
        }
        asort($out);
        return $out;
    }

    private function redirect(string $to): string
    {
        if (!headers_sent()) {
            header('Location: ' . $this->game->paths()->url($to), true, 303);
        }
        return '';
    }
}

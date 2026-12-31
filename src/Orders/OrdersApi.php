<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\ApiParams;
use RealmForge\Core\GameError;

/**
 * The Orders family's side of the JSON API (docs/API.md): what GET /api/v1/me shows, the lists (`turn`, `orders`, `reports` and
 * `reports/{turn}`) and the actions a player can take, each one service call and so one transaction. Each action names its parameters; the core's
 * ApiController hands over the request's JSON object as it came, and the helpers here check the types.
 *
 * Every read here is of the caller's own side and nobody else's: the side is found from the caller's account, never from a
 * parameter, so no call can ask for another side's orders or reports.
 */
final class OrdersApi
{
    /** The most orders one `set_orders` call may carry. */
    public const MAX_ORDERS = 500;

    public function __construct(private Game $game) {}

    /** @return array<string,mixed> `round`, the caller's `side` (null before joining) and the open `turn` */
    public function state(int $userId): array
    {
        $overview = $this->game->overview($userId);
        return ['round' => $overview['round'], 'side' => $overview['side'], 'turn' => $overview['turn']];
    }

    /** @return array<string,callable(int,array<string,mixed>,string...):array<string,mixed>> */
    public function lists(): array
    {
        return [
            'turn' => fn(int $userId, array $query): array => ['turn' => $this->game->overview($userId)['turn']],
            'orders' => function (int $userId, array $query): array {
                $view = $this->game->overview($userId);
                if ($view['round'] === null) {
                    throw new GameError('no_round');
                }
                if ($view['side'] === null) {
                    throw new GameError('no_side');
                }
                return ['turn_no' => $view['turn']['turn_no'] ?? null, 'orders' => $view['side']['orders'], 'side_orders' => $view['side']['side_orders']];
            },
            'reports' => fn(int $userId, array $query): array => ['reports' => $this->game->reportList($userId)],
            'reports/{turn}' => function (int $userId, array $query, string $turn = ''): array {
                if (preg_match('/^\d{1,9}$/', $turn) !== 1) {
                    throw new GameError('no_such_turn');
                }
                return $this->game->report($userId, (int)$turn);
            },
        ];
    }

    /** @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> */
    public function actions(): array
    {
        $g = $this->game;
        return [
            'join' => ['params' => ['name', 'seat', 'choices'], 'run' => function (int $u, array $p) use ($g): array {
                $round = $g->rounds->current() ?? throw new GameError('no_round');
                $choices = array_filter(ApiParams::map($p, 'choices'), 'is_scalar');
                return $g->joiner->join($round['round_id'], $u, ApiParams::optional($p, 'seat'), ApiParams::optional($p, 'name'), $choices);
            }],
            'set_order' => ['params' => ['unit', 'type', 'to', 'at', 'from', 'retreat'], 'run' => function (int $u, array $p) use ($g): array {
                [$round, $side] = $g->sideOf($u);
                return ['order' => $g->book->set($round, $side, [self::draft($p)])[0]];
            }],
            'set_orders' => ['params' => ['orders'], 'run' => function (int $u, array $p) use ($g): array {
                $list = $p['orders'] ?? null;
                if (!is_array($list) || $list === [] || !array_is_list($list) || count($list) > self::MAX_ORDERS) {
                    throw new GameError('bad_param', ['param' => 'orders']);
                }
                $drafts = [];
                foreach ($list as $one) {
                    if (!is_array($one) || array_is_list($one)) {
                        throw new GameError('bad_param', ['param' => 'orders']);
                    }
                    $drafts[] = self::draft($one);
                }
                [$round, $side] = $g->sideOf($u);
                return ['orders' => $g->book->set($round, $side, $drafts)];
            }],
            'clear_order' => ['params' => ['unit'], 'run' => function (int $u, array $p) use ($g): array {
                [$round, $side] = $g->sideOf($u);
                return ['cleared' => $g->book->clear($round, $side, [ApiParams::int($p, 'unit')])];
            }],
            'clear_orders' => ['params' => [], 'run' => function (int $u, array $p) use ($g): array {
                [$round, $side] = $g->sideOf($u);
                return ['cleared' => $g->book->clearAll($round, $side)];
            }],
            'set_side_order' => ['params' => ['type', 'place', 'extra', 'slot'], 'run' => function (int $u, array $p) use ($g): array {
                $slot = ($p['slot'] ?? null) === null || $p['slot'] === '' ? null : ApiParams::int($p, 'slot');
                if ($slot === 0) {
                    throw new GameError('bad_param', ['param' => 'slot']);
                }
                [$round, $side] = $g->sideOf($u);
                return ['order' => $g->book->setSide($round, $side, ApiParams::text($p, 'type'), ApiParams::optional($p, 'place'), ApiParams::map($p, 'extra'), $slot)];
            }],
            'clear_side_order' => ['params' => ['slot'], 'run' => function (int $u, array $p) use ($g): array {
                [$round, $side] = $g->sideOf($u);
                return ['cleared' => $g->book->clearSide($round, $side, ApiParams::int($p, 'slot'))];
            }],
            'rename_unit' => ['params' => ['unit', 'name'], 'run' => function (int $u, array $p) use ($g): array {
                if (!$g->ruleset->sides()['rename_units']) {
                    throw new GameError('not_allowed');
                }
                [$round, $side] = $g->sideOf($u);
                $unit = ApiParams::int($p, 'unit');
                return ['unit' => $unit, 'name' => $g->units->rename($round, $side, $unit, ApiParams::text($p, 'name', false))];
            }],
        ];
    }

    // ------------------------------------------------------------------ the request's parameters

    /** One order from its parameters. @param array<string,mixed> $p */
    public static function draft(array $p): OrderDraft
    {
        $retreat = $p['retreat'] ?? [];
        if ($retreat === '') {
            $retreat = [];
        }
        if (!is_array($retreat) || !array_is_list($retreat) || array_filter($retreat, static fn(mixed $x): bool => !is_string($x) || $x === '') !== []) {
            throw new GameError('bad_param', ['param' => 'retreat']);
        }
        $extra = $p['extra'] ?? [];
        if (!is_array($extra) || ($extra !== [] && array_is_list($extra))) {
            throw new GameError('bad_param', ['param' => 'extra']);
        }
        return new OrderDraft(ApiParams::int($p, 'unit'), ApiParams::text($p, 'type'), ApiParams::optional($p, 'to'), ApiParams::optional($p, 'at'),
            ApiParams::optional($p, 'from'), $retreat, $extra);
    }
}

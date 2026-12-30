<?php

declare(strict_types=1);

namespace RealmForge\Orders;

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
                $choices = array_filter(self::map($p, 'choices'), 'is_scalar');
                return $g->joiner->join($round['round_id'], $u, self::optional($p, 'seat'), self::optional($p, 'name'), $choices);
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
                return ['cleared' => $g->book->clear($round, $side, [self::int($p, 'unit')])];
            }],
            'clear_orders' => ['params' => [], 'run' => function (int $u, array $p) use ($g): array {
                [$round, $side] = $g->sideOf($u);
                return ['cleared' => $g->book->clearAll($round, $side)];
            }],
            'set_side_order' => ['params' => ['type', 'place', 'extra', 'slot'], 'run' => function (int $u, array $p) use ($g): array {
                $slot = ($p['slot'] ?? null) === null || $p['slot'] === '' ? null : self::int($p, 'slot');
                if ($slot === 0) {
                    throw new GameError('bad_param', ['param' => 'slot']);
                }
                [$round, $side] = $g->sideOf($u);
                return ['order' => $g->book->setSide($round, $side, self::text($p, 'type'), self::optional($p, 'place'), self::map($p, 'extra'), $slot)];
            }],
            'clear_side_order' => ['params' => ['slot'], 'run' => function (int $u, array $p) use ($g): array {
                [$round, $side] = $g->sideOf($u);
                return ['cleared' => $g->book->clearSide($round, $side, self::int($p, 'slot'))];
            }],
            'rename_unit' => ['params' => ['unit', 'name'], 'run' => function (int $u, array $p) use ($g): array {
                if (!$g->ruleset->sides()['rename_units']) {
                    throw new GameError('not_allowed');
                }
                [$round, $side] = $g->sideOf($u);
                $unit = self::int($p, 'unit');
                return ['unit' => $unit, 'name' => $g->units->rename($round, $side, $unit, self::text($p, 'name', false))];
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
        return new OrderDraft(self::int($p, 'unit'), self::text($p, 'type'), self::optional($p, 'to'), self::optional($p, 'at'),
            self::optional($p, 'from'), $retreat, $extra);
    }

    /** A whole number: a JSON integer or digits in a string (a form sends text). @param array<string,mixed> $p */
    public static function int(array $p, string $name): int
    {
        $v = $p[$name] ?? null;
        if (is_string($v) && preg_match('/^\d{1,18}$/', $v) === 1) {
            return (int)$v;
        }
        if (!is_int($v) || $v < 0) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return $v;
    }

    /** Text; with $required false a missing parameter is an empty string. @param array<string,mixed> $p */
    public static function text(array $p, string $name, bool $required = true): string
    {
        $v = $p[$name] ?? null;
        if ($v === null && !$required) {
            return '';
        }
        if (!is_string($v) || ($required && trim($v) === '')) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return trim($v);
    }

    /** Text that may be left out: null for a missing or empty parameter. @param array<string,mixed> $p */
    public static function optional(array $p, string $name): ?string
    {
        $v = $p[$name] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v)) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return trim($v) === '' ? null : trim($v);
    }

    /** A JSON object; a missing parameter is an empty one. @param array<string,mixed> $p @return array<string,mixed> */
    public static function map(array $p, string $name): array
    {
        $v = $p[$name] ?? [];
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return $v;
    }
}

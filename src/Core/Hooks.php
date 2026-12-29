<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Named points where modules join in (docs/MODULES.md). A point either lets handlers listen (fire(): they get an
 * event and return nothing) or filter (apply(): each gets the value and returns it, maybe changed). Handlers run by
 * priority, lowest first, then in the order they were added.
 *
 * A handler that throws is logged and skipped, so a broken module never breaks a page or a turn; a filter that throws
 * leaves the value as it was. Listeners of game events run inside the action's transaction, so what they write is
 * kept or rolled back with it; player.signup and player.login run after the account change is saved.
 */
final class Hooks
{
    /** The core's points: name => listen or filter. Each family adds its own (FamilyGame::hooks()). */
    public const CORE = [
        'player.signup' => 'listen',   // {user_id, username}
        'player.login' => 'listen',    // {user_id}
        'news.posted' => 'listen',     // {round_id, subject_id, event, params, public}
        'round.ended' => 'listen',     // {round_id, name, winner, reason, shared?}
        'round.daily' => 'listen',     // {round_id, day, empires}: a family's daily run is done
        'offer.posted' => 'listen',    // {round_id, owner, owner_kind, owner_id, offer_id, kind, expires_at}
        'offer.accepted' => 'listen',  // {round_id, owner, owner_kind, owner_id, offer_id, kind, paid, gave, effects}
        'nav.links' => 'filter',       // list of [href, label]; context {player}
        'footer.links' => 'filter',    // list of [href, label]; context {player}
        'admin.menu' => 'filter',      // list of [href, label]
    ];

    /**
     * The module API each point came in, for the points that came after version 1 (every other point has been there
     * since API 1). A module on API 1 that names one of these is not loaded (Modules::manifest() says why).
     */
    public const SINCE = [
        'empire.defeated' => 2,
        'empire.turn_ended' => 2,
        'round.daily' => 2,
        'offer.posted' => 2,
        'offer.accepted' => 2,
        'footer.links' => 2,
        'orders.set' => 2,
        'orders.resolved' => 2,
    ];

    /** @var array<string,list<array{0:int,1:int,2:callable,3:string}>> */
    private array $handlers = [];
    private int $added = 0;

    /** @param array<string,string> $points name => listen or filter */
    public function __construct(private array $points = self::CORE) {}

    /** The module API a point came in: 1, or the version in SINCE. */
    public static function since(string $point): int
    {
        return self::SINCE[$point] ?? 1;
    }

    /** @return array<string,string> every point: name => listen or filter */
    public function points(): array
    {
        return $this->points;
    }

    /** Add more points (a family's own). @param array<string,string> $points */
    public function declare(array $points): void
    {
        $this->points = $points + $this->points;
    }

    /**
     * Add a handler.
     * @throws \InvalidArgumentException for a point that does not exist
     */
    public function add(string $point, callable $handler, int $priority = 10, string $owner = ''): void
    {
        if (!isset($this->points[$point])) {
            throw new \InvalidArgumentException("There is no hook point '$point'");
        }
        $this->handlers[$point][] = [$priority, $this->added++, $handler, $owner];
        usort($this->handlers[$point], static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    }

    /**
     * Tell every listener of $point about $event.
     * @param array<string,mixed> $event
     * @param ?callable(string):void $failed called with the owner's name when one of its handlers threw (after the
     *     failure is logged), for an event whose listeners leave something half done to take back
     */
    public function fire(string $point, array $event, ?callable $failed = null): void
    {
        foreach ($this->handlers[$point] ?? [] as [, , $handler, $owner]) {
            try {
                $handler($event);
            } catch (\Throwable $e) {
                self::log($point, $owner, $e);
                if ($failed !== null) {
                    $failed($owner);
                }
            }
        }
    }

    /**
     * Pass $value through every filter of $point.
     * @param array<string,mixed> $context what the filters may read
     */
    public function apply(string $point, mixed $value, array $context = []): mixed
    {
        foreach ($this->handlers[$point] ?? [] as [, , $handler, $owner]) {
            try {
                $value = $handler($value, $context);
            } catch (\Throwable $e) {
                self::log($point, $owner, $e);
            }
        }
        return $value;
    }

    /**
     * Pass a list through every filter of $point, as apply() does, and say which handler's owner (a module's name; empty
     * for a handler added without one) put each item of the result in: an item a handler leaves in the list keeps its
     * owner, a new or changed one belongs to the handler that returned it. For lists such as `nav.links` and `footer.links`.
     * @param list<mixed> $list @param array<string,mixed> $context
     * @return list<array{0:mixed,1:string}> item and owner
     */
    public function applyOwned(string $point, array $list, array $context = []): array
    {
        $owned = array_map(static fn(mixed $item): array => [$item, ''], $list);
        foreach ($this->handlers[$point] ?? [] as [, , $handler, $owner]) {
            try {
                $result = $handler(array_column($owned, 0), $context);
            } catch (\Throwable $e) {
                self::log($point, $owner, $e);
                continue;
            }
            if (!is_array($result)) {
                continue;
            }
            $before = $owned;
            $owned = [];
            foreach ($result as $item) {
                $kept = null;
                foreach ($before as $i => [$old, $oldOwner]) {
                    if ($old === $item) {
                        $kept = $oldOwner;
                        unset($before[$i]);
                        break;
                    }
                }
                $owned[] = [$item, $kept ?? $owner];
            }
        }
        return $owned;
    }

    /**
     * The owners of the handlers of $point, each once, in the order they run (handlers added without an owner are left out).
     * @return list<string>
     */
    public function owners(string $point): array
    {
        $out = [];
        foreach ($this->handlers[$point] ?? [] as [, , , $owner]) {
            if ($owner !== '' && !in_array($owner, $out, true)) {
                $out[] = $owner;
            }
        }
        return $out;
    }

    /** True when anything listens to or filters $point. */
    public function has(string $point): bool
    {
        return ($this->handlers[$point] ?? []) !== [];
    }

    private static function log(string $point, string $owner, \Throwable $e): void
    {
        error_log("RealmForge: module '$owner' failed in hook $point: " . $e->getMessage());
    }
}

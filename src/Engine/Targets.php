<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * The War page's list of other empires to aim at, with the player's filters: hide empires in protection, out of
 * attack range, allies and treaty partners, and empires idle for a long time (no turn spent for targets.idle_hours);
 * out of reach on the map, and sort by rank, score, land or distance. Each player's filters are kept (player setting
 * war.targets). The list shows only what the game already shows: name, rank, score and land, as in the rankings, and why an
 * empire can't be attacked; on a map, how far it is and whether it is within reach (docs/RULESETS.md#map-rules). Fog applies:
 * where the map hides an empire's place, its distance and reach are null. Each row also carries what the rankings page shows of the
 * empire (its population, net worth, race, the ruleset's ranking columns and its titles), less the columns the ruleset hides
 * (`rankings.hide`), and whether you are at `war` with it; the computer players read their rivals from it.
 * Each row also names the player who owns the empire (`uid`, the same player id the message directory lists), so a strategy
 * can match the player ids a ruleset keeps in an empire's own state, such as a named enemy.
 * A ruleset may add public fields of its own to each row (`RulesetInterface::targetFields()`); the engine's keys (RESERVED) win.
 */
final class Targets
{
    /** What may be hidden. */
    public const HIDE = ['protected', 'range', 'friends', 'idle', 'reach'];
    /** What the list may be sorted by; rank is the rankings' order, distance the nearest first (those with none last). */
    public const SORTS = ['rank', 'score', 'land', 'distance'];
    /** The player setting that keeps the filters. */
    public const SETTING = 'war.targets';
    /** The keys of a row that belong to the engine: a ruleset's targetFields() never replaces one of them, hidden or not. */
    public const RESERVED = ['empire_id', 'uid', 'name', 'rank', 'score', 'land', 'protected', 'range', 'friend',
        'distance', 'reach', 'war', 'race', 'columns', 'population', 'networth', 'titles', 'title_points'];

    /** Whether people may attack computer players; set by Game: with it off they are not listed. */
    public ?ComputerTargets $computers = null;

    public function __construct(private Game $game, private int $idleSeconds) {}

    /**
     * Filters from a request or a stored value: `hide`, a list or a comma-separated string of HIDE keys (others are
     * dropped), and `sort`, one of SORTS (rank otherwise).
     * @return array{hide:list<string>, sort:string}
     */
    public static function filters(mixed $hide, mixed $sort): array
    {
        $given = is_string($hide) ? explode(',', $hide) : (is_array($hide) ? array_map('strval', $hide) : []);
        return ['hide' => array_values(array_intersect(self::HIDE, $given)),
            'sort' => is_string($sort) && in_array($sort, self::SORTS, true) ? $sort : 'rank'];
    }

    /** The player's kept filters (none hidden, by rank, until they choose). @return array{hide:list<string>, sort:string} */
    public function saved(int $userId): array
    {
        $v = $this->game->playerSettings->get($userId, self::SETTING, []);
        return is_array($v) ? self::filters($v['hide'] ?? [], $v['sort'] ?? 'rank') : self::filters([], 'rank');
    }

    /** @param array{hide:list<string>, sort:string} $filters */
    public function save(int $userId, array $filters): void
    {
        $this->game->playerSettings->set($userId, self::SETTING, self::filters($filters['hide'], $filters['sort']));
    }

    /**
     * What a ruleset's targetFields() may add to a row: its string keys with a scalar or null value, less the engine's own
     * keys (RESERVED), which it can never replace.
     * @param array<array-key,mixed> $fields
     * @return array<string,string|int|float|bool|null>
     */
    private static function extraFields(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            if (is_string($key) && $key !== '' && !in_array($key, self::RESERVED, true) && ($value === null || is_scalar($value))) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * The other empires in the round that the filters keep, in the chosen order, each with its rank, score and land
     * and whether it is `protected`, out of attack `range` and a `friend` (an ally or a treaty partner). Idle empires
     * are only left out, never marked. On a map each has its `distance` (steps, or link weights; null when it or you have no place,
     * no route joins you, or fog hides it) and `reach`: true when you may act on it from where you are, false when not, null where
     * fog hides it. With no map, or no place, nothing limits reach (true). The `reach` filter keeps only those known to be in reach.
     * @param array{hide:list<string>, sort:string} $filters
     * @return list<array{empire_id:int, uid:int, name:string, rank:int, score:int, land:int, protected:bool, range:bool, friend:bool,
     *     distance:?int, reach:?bool, war:bool, population?:int, networth?:int, race:?string, columns:array<string,int|float>,
     *     titles?:list<string>, title_points?:int}>
     */
    public function list(Empire $e, array $filters): array
    {
        $g = $this->game;
        $hide = array_flip($filters['hide']);
        $friends = array_flip(array_column($g->store->partners($e->id), 'empire_id'));
        $alliance = $g->alliances->of($e->id);
        foreach ($alliance === null ? [] : $g->alliances->members($alliance['alliance_id']) as $m) {
            $friends[$m['empire_id']] = true;
        }
        foreach ($g->relations->partners($e->id) as $partner) {   // the members of an alliance its own has a peaceful treaty with
            $friends[$partner] = true;
        }
        $active = array_column($g->db->fetchAll(
            'SELECT empire_id, COALESCE(last_turn_at, created_at) AS active FROM empires WHERE round_id = :r AND status = \'active\'',
            ['r' => $e->roundId]), 'active', 'empire_id');
        $combat = $g->combat->enabled();
        $min = $combat ? (int)ceil($e->score * (float)$g->ruleset->combat()['min_score_ratio']) : 0;
        $now = $g->clock->now();
        $hidden = array_flip($g->ruleset->rankingsHide());
        $near = $g->map?->reachFrom($e->roundId, $combat || !$g->ops->enabled() ? 'attack' : 'op', null, 'empire', $e->id, 'empire') ?? [];
        $out = [];
        foreach ($g->rankings($e->roundId, 1000, '') as $row) {
            $id = (int)$row['empire_id'];
            $other = $id === $e->id ? null : $g->store->load($id);
            if ($other === null || $this->computers?->shields($e->userId, $other->userId)) {
                continue;
            }
            $war = $g->diplomacy->atWar($e->id, $id);
            $t = ['empire_id' => $id, 'uid' => $other->userId, 'name' => (string)$row['name'], 'rank' => (int)$row['rank'], 'score' => (int)$row['score'],
                'land' => (int)$row['land'], 'protected' => $g->protection->shields($other, 'attack'),
                'range' => $combat && $other->score < $min && !$war,
                'friend' => isset($friends[$id]), 'distance' => $near[$id]['distance'] ?? null,
                'reach' => isset($near[$id]) ? $near[$id]['reach'] : true,   // no place on the map, no rule
                'war' => $war, 'race' => $row['race'] ?? null,
                'columns' => (array)($row['columns'] ?? [])];
            // what the rankings page shows, less what the ruleset hides there
            foreach (['population', 'networth'] as $column) {
                if (!isset($hidden[$column]) && isset($row[$column])) {
                    $t[$column] = (int)$row[$column];
                }
            }
            if (isset($row['titles'])) {
                $t['titles'] = array_values(array_map('strval', (array)$row['titles']));
            }
            if (!isset($hidden['title_points']) && isset($row['title_points'])) {
                $t['title_points'] = (int)$row['title_points'];
            }
            $idle = $now - (int)($active[$id] ?? $now) >= $this->idleSeconds;
            if (($t['protected'] && isset($hide['protected'])) || ($t['range'] && isset($hide['range']))
                || ($t['friend'] && isset($hide['friends'])) || ($idle && isset($hide['idle'])) || ($t['reach'] !== true && isset($hide['reach']))) {
                continue;
            }
            $t += self::extraFields($g->ruleset->targetFields($other->state));
            $out[] = $t;
        }
        if ($filters['sort'] === 'distance') {
            usort($out, static fn(array $a, array $b): int => [$a['distance'] ?? PHP_INT_MAX, $a['rank']] <=> [$b['distance'] ?? PHP_INT_MAX, $b['rank']]);
        } elseif ($filters['sort'] !== 'rank') {
            $key = $filters['sort'];
            usort($out, static fn(array $a, array $b): int => [$b[$key], $a['rank']] <=> [$a[$key], $b['rank']]);
        }
        return $out;
    }
}

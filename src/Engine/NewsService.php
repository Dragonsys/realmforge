<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;

/**
 * The news: a public feed for the round (a new empire, later battles and treaties) and each empire's own report
 * (its turns, famines, unrest). Items are stored as a language key (news.<event>) with parameters, never as English.
 */
final class NewsService
{
    public function __construct(private Database $db, private Clock $clock) {}

    /** @param array<string,int|float|string> $params */
    public function post(int $roundId, ?int $empireId, string $event, array $params = [], bool $public = false): void
    {
        $this->db->execute(
            'INSERT INTO news (round_id, empire_id, public, event, params, created_at)
             VALUES (:round, :empire, :public, :event, :params, :now)',
            ['round' => $roundId, 'empire' => $empireId, 'public' => $public, 'event' => $event,
                'params' => (string)json_encode($params, JSON_THROW_ON_ERROR), 'now' => $this->clock->now()]
        );
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, empire:?string}> newest first */
    public function feed(int $roundId, int $limit = 50): array
    {
        return $this->rows(
            'SELECT n.event, n.params, n.created_at, e.name AS empire FROM news n
             LEFT JOIN empires e ON e.empire_id = n.empire_id
             WHERE n.round_id = :round AND n.public = 1 ORDER BY n.news_id DESC LIMIT ' . max(1, min(200, $limit)),
            ['round' => $roundId]
        );
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, empire:?string}> newest first */
    public function forEmpire(int $empireId, int $limit = 30): array
    {
        return $this->rows(
            'SELECT n.event, n.params, n.created_at, e.name AS empire FROM news n
             LEFT JOIN empires e ON e.empire_id = n.empire_id
             WHERE n.empire_id = :empire ORDER BY n.news_id DESC LIMIT ' . max(1, min(200, $limit)),
            ['empire' => $empireId]
        );
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, empire:?string}> */
    private function rows(string $sql, array $params): array
    {
        $out = [];
        foreach ($this->db->fetchAll($sql, $params) as $r) {
            $decoded = json_decode((string)$r['params'], true);
            $out[] = [
                'event' => (string)$r['event'],
                'params' => is_array($decoded) ? $decoded : [],
                'created_at' => (int)$r['created_at'],
                'empire' => $r['empire'] === null ? null : (string)$r['empire'],
            ];
        }
        return $out;
    }
}

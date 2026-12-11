<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The news, shared by every game family: a public feed for the round and each subject's own report. A subject is
 * whatever a family plays with (an empire, later a character or a ship); the news keeps its id and the name it had
 * when the item was posted, so the core needs no family's tables. Items are stored as a language key (news.<event>)
 * with parameters, never as English.
 */
final class NewsService
{
    public function __construct(private Database $db, private Clock $clock, private ?Hooks $hooks = null) {}

    /** @param array<string,int|float|string|array<int|string,int|string>> $params lists and maps are worded by Lang */
    public function post(int $roundId, ?int $subjectId, string $event, array $params = [], bool $public = false,
        ?string $subjectName = null): void
    {
        $this->db->execute(
            'INSERT INTO news (round_id, subject_id, subject_name, public, event, params, created_at)
             VALUES (:round, :subject, :name, :public, :event, :params, :now)',
            ['round' => $roundId, 'subject' => $subjectId, 'name' => $subjectName, 'public' => $public, 'event' => $event,
                'params' => (string)json_encode($params, JSON_THROW_ON_ERROR), 'now' => $this->clock->now()]
        );
        $this->hooks?->fire('news.posted', ['round_id' => $roundId, 'subject_id' => $subjectId, 'event' => $event,
            'params' => $params, 'public' => $public]);
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, subject:?string}> newest first */
    public function feed(int $roundId, int $limit = 50): array
    {
        return $this->rows(
            'SELECT event, params, created_at, subject_name FROM news
             WHERE round_id = :round AND public = 1 ORDER BY news_id DESC LIMIT ' . max(1, min(200, $limit)),
            ['round' => $roundId]
        );
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, subject:?string}> newest first */
    public function forSubject(int $roundId, int $subjectId, int $limit = 30): array
    {
        return $this->rows(
            'SELECT event, params, created_at, subject_name FROM news
             WHERE round_id = :round AND subject_id = :subject ORDER BY news_id DESC LIMIT ' . max(1, min(200, $limit)),
            ['round' => $roundId, 'subject' => $subjectId]
        );
    }

    /** @return list<array{event:string, params:array<string,mixed>, created_at:int, subject:?string}> */
    private function rows(string $sql, array $params): array
    {
        $out = [];
        foreach ($this->db->fetchAll($sql, $params) as $r) {
            $decoded = json_decode((string)$r['params'], true);
            $out[] = [
                'event' => (string)$r['event'],
                'params' => is_array($decoded) ? $decoded : [],
                'created_at' => (int)$r['created_at'],
                'subject' => $r['subject_name'] === null ? null : (string)$r['subject_name'],
            ];
        }
        return $out;
    }
}

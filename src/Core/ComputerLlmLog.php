<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The record of every call to the language model (`computer_llm_calls`): who, when, which model, what it used and cost, how it
 * ended and a short excerpt of what came back. It is where the day's spend of a player and of the whole game comes from, what the
 * admin reads to see what a player did, and it is kept 30 days. An excerpt is redacted before it is stored (LlmText::redact(): no
 * key, no bearer token) and holds nothing a player wrote except inside what the model said back.
 */
final class ComputerLlmLog
{
    public const KEEP_DAYS = 30;

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * Note one call.
     * @param string $kind `play` or `chat`
     * @param string $status `ok`, `error`, `cutoff` (the answer stopped at the token limit) or `blocked`
     */
    public function record(int $userId, string $kind, string $model, string $status, int $promptTokens, int $completionTokens,
        int $costMicro, int $moves, int $dropped, string $excerpt, ?string $key = null): void
    {
        $this->db->execute(
            'INSERT INTO computer_llm_calls (user_id, created_at, kind, model, status, prompt_tokens, completion_tokens, cost_micro, moves, dropped, excerpt)
             VALUES (:u, :t, :k, :m, :s, :pt, :ct, :c, :mv, :dr, :x)',
            ['u' => $userId, 't' => $this->clock->now(), 'k' => $kind, 'm' => mb_substr($model, 0, 96), 's' => $status,
                'pt' => max(0, $promptTokens), 'ct' => max(0, $completionTokens), 'c' => max(0, $costMicro),
                'mv' => min(65535, max(0, $moves)), 'dr' => min(65535, max(0, $dropped)),
                'x' => mb_substr(LlmText::redact($excerpt, $key), 0, 400)]
        );
    }

    /** The start of the UTC day that holds $time. */
    public static function dayStart(int $time): int
    {
        return $time - $time % 86400;
    }

    /** What a player has spent today (UTC), in millionths of a dollar. */
    public function playerToday(int $userId): int
    {
        return (int)$this->db->fetchValue('SELECT COALESCE(SUM(cost_micro), 0) FROM computer_llm_calls WHERE user_id = :u AND created_at >= :t',
            ['u' => $userId, 't' => self::dayStart($this->clock->now())]);
    }

    /** What the whole game has spent today (UTC), in millionths of a dollar. */
    public function globalToday(): int
    {
        return (int)$this->db->fetchValue('SELECT COALESCE(SUM(cost_micro), 0) FROM computer_llm_calls WHERE created_at >= :t',
            ['t' => self::dayStart($this->clock->now())]);
    }

    /**
     * Today's spend of every player that has one, by player.
     * @return array<int,int>
     */
    public function perPlayerToday(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT user_id, SUM(cost_micro) AS spent FROM computer_llm_calls WHERE created_at >= :t GROUP BY user_id',
            ['t' => self::dayStart($this->clock->now())]) as $r) {
            $out[(int)$r['user_id']] = (int)$r['spent'];
        }
        return $out;
    }

    /**
     * A player's latest calls, newest first.
     * @return list<array{call_id:int, created_at:int, kind:string, model:string, status:string, prompt_tokens:int, completion_tokens:int,
     *     cost_micro:int, moves:int, dropped:int, excerpt:string}>
     */
    public function recent(int $userId, int $limit = 50): array
    {
        return array_map(static fn(array $r): array => ['call_id' => (int)$r['call_id'], 'created_at' => (int)$r['created_at'],
            'kind' => (string)$r['kind'], 'model' => (string)$r['model'], 'status' => (string)$r['status'],
            'prompt_tokens' => (int)$r['prompt_tokens'], 'completion_tokens' => (int)$r['completion_tokens'],
            'cost_micro' => (int)$r['cost_micro'], 'moves' => (int)$r['moves'], 'dropped' => (int)$r['dropped'],
            'excerpt' => (string)$r['excerpt']], $this->db->fetchAll(
            'SELECT * FROM computer_llm_calls WHERE user_id = :u ORDER BY call_id DESC LIMIT ' . max(1, min(200, $limit)), ['u' => $userId]));
    }

    /** Forget calls older than the retention. @return int how many rows went */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM computer_llm_calls WHERE created_at < :t', ['t' => $this->clock->now() - self::KEEP_DAYS * 86400]);
    }

    /** US dollars for display: "$0.0123". */
    public static function dollars(int $micro): string
    {
        return '$' . number_format($micro / 1_000_000, $micro >= 10_000_000 ? 2 : 4, '.', '');
    }
}

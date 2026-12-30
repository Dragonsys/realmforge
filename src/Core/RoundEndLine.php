<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The line on an ended round's Hall of Fame that says how it ended: who took it, and why the round closed (its date, the
 * administrator, too few left, a goal, or the ruleset's own reason).
 *
 * The words come from the lang file of the ruleset the round was played with, which the engine's own lang file backs up for every
 * family. The first of these keys that has a wording is used, so a ruleset words one ending and leaves the others to the engine's
 * default:
 *
 * 1. `hall.ended.<reason>.<placed>`, one reason and one outcome (`time.first`, `goal.declared`)
 * 2. `hall.ended.<reason>`, one reason whatever the outcome
 * 3. `hall.ended.<placed>`, the engine's line for any reason
 *
 * `<placed>` is `declared` (the end named a winner, such as a goal reached or a crown taken), `first` (the best score took it),
 * `shared` (two or more are level at the top) or `none` (nobody is left to name). A line may use `{round}`, `{reason}` (the
 * reason's own wording), `{winner}` (the names, joined by "and" when first place is shared), `{player}`, `{score}`, `{others}`
 * (how many more share first place), and, for a round played for a goal, `{target}`, `{value}` and `{goal_measure}`.
 *
 * A round that ended before the reason was kept (before engine 0.4.0) has no line.
 */
final class RoundEndLine
{
    /**
     * @param array{name:string, end_reason:?string} $round a row of RoundService::past()
     * @param list<array{name:string, player:?string, score:int, details:array<string,mixed>}> $leaders RoundService::leaders(): the
     *     subjects in first place
     * @param bool $declared whether the round's end named its winner (the Hall of Fame has a `winner` entry)
     */
    public static function of(Lang $words, array $round, array $leaders, bool $declared): ?string
    {
        $reason = $round['end_reason'];
        if ($reason === null || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason) !== 1) {
            return null;
        }
        $placed = match (true) {
            $leaders === [] => 'none',
            $declared => 'declared',
            count($leaders) > 1 => 'shared',
            default => 'first',
        };
        $first = $leaders[0] ?? null;
        $params = ['round' => $round['name'], 'reason' => $reason,
            'winner' => $words->andList(array_column($leaders, 'name')), 'player' => (string)($first['player'] ?? ''),
            'score' => $first['score'] ?? 0, 'others' => max(0, count($leaders) - 1)];
        $goal = $first['details']['goal'] ?? null;
        if (is_array($goal)) {
            $params += ['target' => (int)($goal['target'] ?? 0), 'value' => (int)round((float)($goal['value'] ?? 0)),
                'goal_measure' => mb_strtolower($words->measure((string)($goal['measure'] ?? 'score')))];
        }
        // a reason named like an outcome must not pick the engine's line for that outcome
        $keys = in_array($reason, ['declared', 'first', 'shared', 'none'], true)
            ? ["hall.ended.$reason.$placed", "hall.ended.$placed"]
            : ["hall.ended.$reason.$placed", "hall.ended.$reason", "hall.ended.$placed"];
        foreach ($keys as $key) {
            if ($words->has($key)) {
                return $words->t($key, $params);
            }
        }
        return null;
    }
}

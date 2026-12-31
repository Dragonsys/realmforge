<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** The places of a ranking in which ties share a place, for the families that rank by more than one number. */
final class SharedRanks
{
    /**
     * The places of rows already in order: a row takes the place of the one before it when it matches that row in every one of $columns,
     * and otherwise its own position, so a tie leaves a gap (1, 1, 3).
     * @param list<array<string,mixed>> $rows
     * @param list<string> $columns
     * @return list<int>
     */
    public static function of(array $rows, array $columns): array
    {
        $ranks = [];
        foreach ($rows as $i => $row) {
            $level = $i > 0;
            foreach ($columns as $column) {
                $level = $level && (int)$row[$column] === (int)$rows[$i - 1][$column];
            }
            $ranks[] = $level ? $ranks[$i - 1] : $i + 1;
        }
        return $ranks;
    }
}

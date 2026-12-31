<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The parts of FamilyGame a family answers with "none" until it has them: no round modifiers, goals or seasons, no notes under the
 * pages' headers, no player editor, no page its ruleset turns off, no daily titles and nobody listed as fallen. A family that has one
 * of them overrides the method, as the empire family does for all of them.
 */
trait FamilyGameBasics
{
    public function roundModifiers(): array
    {
        return [];
    }

    public function roundModifiersOf(int $roundId): array
    {
        return [];
    }

    public function roundGoals(): array
    {
        return [];
    }

    public function roundGoalOf(int $roundId): ?array
    {
        return null;
    }

    public function roundSeasons(): array
    {
        return [];
    }

    public function roundSeasonOf(int $roundId): ?array
    {
        return null;
    }

    public function notes(int $userId): array
    {
        return [];
    }

    public function playerEditor(): ?PlayerEditor
    {
        return null;
    }

    public function pagesOff(): array
    {
        return [];
    }

    public function fallen(int $roundId): array
    {
        return [];
    }

    public function titles(int $roundId): array
    {
        return [];
    }

    /** A 301 to the game's home page at the ruleset's address, with the query string kept: what a family's old or engine-named addresses answer. */
    public function redirectHome(): string
    {
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        if (!headers_sent()) {
            header('Location: ' . $this->homePath() . ($query === '' ? '' : '?' . $query), true, 301);
        }
        return '';
    }
}

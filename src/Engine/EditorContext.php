<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;

/**
 * What the admin's player editor tells a ruleset when it asks for the ruleset's own fields (RulesetInterface::editorFields())
 * and when it sets one (RulesetInterface::editorSet()).
 *
 * - $db: the database. While a field is being set, the editor's transaction is open: a ruleset that keeps state in tables of
 *   its own writes it through this, and it commits or rolls back together with the rest of the save.
 * - $empireId, $userId, $roundId: the empire being edited, its player and its round.
 * - $now: the time of the save (Unix seconds).
 */
final readonly class EditorContext
{
    public function __construct(
        public Database $db,
        public int $empireId,
        public int $userId,
        public int $roundId,
        public int $now,
    ) {}
}

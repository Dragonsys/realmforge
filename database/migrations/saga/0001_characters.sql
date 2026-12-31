-- Saga family (docs/SAGA_PLAN.md#shared-data-model), phase 2: characters, their stats and budgets, and the notes of their last new day.
-- Needs the core tables (users, rounds). Every table belongs to a round and is cleared with it (the family's round purge); the foreign
-- keys to the round cascade as well, so deleting a round row leaves nothing behind. Times are Unix seconds (BIGINT). JSON is kept as
-- TEXT, as in the other families. Items, the inventory and the fight log come with phase 3.

-- A character is one player's hero in one round. `day_idx` is the game day it has last begun, counted on the clock's grid (not from the
-- round's first day), so the scheduler finds the characters that owe a new day with one comparison; `acted_at` is when the player last
-- did something with it, for the game list's active players. `points` are stat points gained and not spent yet.
CREATE TABLE IF NOT EXISTS saga_characters (
    character_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(32) NOT NULL,
    level SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    xp BIGINT UNSIGNED NOT NULL DEFAULT 0,
    hp INT NOT NULL,
    gold BIGINT NOT NULL DEFAULT 0,
    bank BIGINT NOT NULL DEFAULT 0,
    place VARCHAR(32) NULL,
    alive TINYINT(1) NOT NULL DEFAULT 1,
    points INT UNSIGNED NOT NULL DEFAULT 0,
    score BIGINT NOT NULL DEFAULT 0,
    day_idx INT NOT NULL,
    created_at BIGINT NOT NULL,
    acted_at BIGINT NOT NULL,
    -- what the player picked at the start (group => option), the timed effects, what a restart keeps and the ruleset's own values
    choices TEXT NOT NULL,
    buffs TEXT NOT NULL,
    legacy TEXT NOT NULL,
    flags TEXT NOT NULL,
    UNIQUE KEY uq_saga_characters_player (round_id, user_id),
    UNIQUE KEY uq_saga_characters_name (round_id, name),
    KEY idx_saga_characters_score (round_id, score),
    KEY idx_saga_characters_day (day_idx),
    CONSTRAINT fk_saga_characters_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_saga_characters_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per stat the ruleset has, so the schema is the same for every game.
CREATE TABLE IF NOT EXISTS saga_stats (
    character_id INT UNSIGNED NOT NULL,
    stat VARCHAR(32) NOT NULL,
    value INT NOT NULL,
    PRIMARY KEY (character_id, stat),
    CONSTRAINT fk_saga_stats_character FOREIGN KEY (character_id) REFERENCES saga_characters (character_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What is left of each budget (fights, moves...) today.
CREATE TABLE IF NOT EXISTS saga_budgets (
    character_id INT UNSIGNED NOT NULL,
    budget VARCHAR(32) NOT NULL,
    remaining INT NOT NULL,
    PRIMARY KEY (character_id, budget),
    CONSTRAINT fk_saga_budgets_character FOREIGN KEY (character_id) REFERENCES saga_characters (character_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The last new day of a character: which game day of the round it was and the notes the ruleset's daily() hook left (JSON: a list of
-- language keys with their parameters), for the character sheet.
CREATE TABLE IF NOT EXISTS saga_days (
    character_id INT UNSIGNED NOT NULL PRIMARY KEY,
    day_no INT UNSIGNED NOT NULL,
    began_at BIGINT NOT NULL,
    notes TEXT NOT NULL,
    CONSTRAINT fk_saga_days_character FOREIGN KEY (character_id) REFERENCES saga_characters (character_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

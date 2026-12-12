-- Core: the end of a round. Its final standings (the archive) and Hall of Fame stay after its play data is cleared.

ALTER TABLE rounds ADD COLUMN ended_at BIGINT NULL;

-- Every subject's place when the round ended (an empire, in the empire family).
CREATE TABLE IF NOT EXISTS round_results (
    round_id INT UNSIGNED NOT NULL,
    `rank` INT UNSIGNED NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    player VARCHAR(24) NULL,
    score BIGINT NOT NULL,
    -- the family's extra columns as JSON (land, alliance tag, ...)
    details TEXT NOT NULL,
    PRIMARY KEY (round_id, `rank`),
    CONSTRAINT fk_round_results_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The honours of a round: categories such as empire, alliance or honour.<key>, each with its places.
CREATE TABLE IF NOT EXISTS hall_of_fame (
    entry_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    category VARCHAR(48) NOT NULL,
    `rank` INT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    player VARCHAR(24) NULL,
    value BIGINT NOT NULL,
    details TEXT NOT NULL,
    KEY idx_hall_of_fame_round (round_id, category, `rank`),
    CONSTRAINT fk_hall_of_fame_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

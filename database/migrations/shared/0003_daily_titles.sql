-- Shared feature `daily_titles` (docs/REALMFORGE_PLAN.md#shared-features): titles handed out each day, for every
-- family. Owners are owner keys ("empire:12"), so one table serves every family; rows go with their round.

-- Each title's holder now (owner_key NULL when nobody qualifies) and since when.
CREATE TABLE IF NOT EXISTS title_holders (
    round_id INT UNSIGNED NOT NULL,
    title_key VARCHAR(32) NOT NULL,
    owner_key VARCHAR(48) NULL,
    owner_name VARCHAR(64) NULL,
    since BIGINT NULL,
    PRIMARY KEY (round_id, title_key),
    CONSTRAINT fk_title_holders_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Days held and points earned, per owner and title, this round.
CREATE TABLE IF NOT EXISTS title_tally (
    round_id INT UNSIGNED NOT NULL,
    title_key VARCHAR(32) NOT NULL,
    owner_key VARCHAR(48) NOT NULL,
    owner_name VARCHAR(64) NOT NULL,
    days INT UNSIGNED NOT NULL DEFAULT 0,
    points INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (round_id, title_key, owner_key),
    KEY idx_title_tally_owner (round_id, owner_key),
    CONSTRAINT fk_title_tally_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The UTC days (Unix time / 86400) the run has handed out the titles, so a day is never run twice.
CREATE TABLE IF NOT EXISTS title_runs (
    round_id INT UNSIGNED NOT NULL,
    day INT NOT NULL,
    PRIMARY KEY (round_id, day),
    CONSTRAINT fk_title_runs_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

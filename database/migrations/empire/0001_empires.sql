-- Empire family: empires and what they own, and the shared land market. Needs the core tables (users, rounds).
-- Times are Unix seconds (BIGINT), like the scheduler's. Item keys are the ruleset's own keys (gold, plains, soldier).

CREATE TABLE IF NOT EXISTS empires (
    empire_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(32) NOT NULL,
    race VARCHAR(32) NULL,
    population BIGINT NOT NULL DEFAULT 0,
    unrest VARCHAR(32) NOT NULL,
    tax_rate TINYINT UNSIGNED NOT NULL,
    -- DailyTurns: turns banked and turns spent so far (protection lasts a number of spent turns)
    turns INT NOT NULL DEFAULT 0,
    turns_used INT NOT NULL DEFAULT 0,
    score BIGINT NOT NULL DEFAULT 0,
    -- land market: acres bought while turns_used was market_turn, and starter acres bought in all
    market_turn INT NOT NULL DEFAULT -1,
    market_bought INT NOT NULL DEFAULT 0,
    starter_bought INT NOT NULL DEFAULT 0,
    -- ruleset-only state as JSON
    extra TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    last_turn_at BIGINT NULL,
    UNIQUE KEY uq_empires_player (round_id, user_id),
    UNIQUE KEY uq_empires_name (round_id, name),
    KEY idx_empires_score (round_id, score),
    CONSTRAINT fk_empires_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_empires_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS empire_resources (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_resources FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS empire_land (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_land FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS empire_buildings (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_buildings FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS empire_units (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_units FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS empire_workers (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_workers FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS land_market (
    round_id INT UNSIGNED NOT NULL PRIMARY KEY,
    stock INT NOT NULL,
    updated_at BIGINT NOT NULL,
    CONSTRAINT fk_land_market_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

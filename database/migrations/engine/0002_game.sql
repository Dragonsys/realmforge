-- Engine core: players, rounds, empires and what they own, the shared land market, and the news.
-- Times are Unix seconds (BIGINT), like the scheduler's. Item keys are the ruleset's own keys (gold, plains, soldier).

CREATE TABLE IF NOT EXISTS users (
    user_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(24) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at BIGINT NOT NULL,
    last_login BIGINT NULL,
    banned TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rounds (
    round_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(64) NOT NULL,
    ruleset VARCHAR(20) NOT NULL,
    -- active or ended; at most one round is active
    status VARCHAR(16) NOT NULL,
    starts_at BIGINT NOT NULL,
    ends_at BIGINT NOT NULL,
    -- round settings as JSON (phase 8 fills it)
    settings TEXT NOT NULL,
    KEY idx_rounds_status (status, round_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS news (
    news_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    -- the empire the item is about or for (null for round-wide items)
    empire_id INT UNSIGNED NULL,
    -- 1: on the public feed; 0: only in that empire's own report
    public TINYINT(1) NOT NULL,
    -- a language key (news.<event>) and its parameters as JSON
    event VARCHAR(64) NOT NULL,
    params TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    KEY idx_news_feed (round_id, public, news_id),
    KEY idx_news_empire (empire_id, news_id),
    CONSTRAINT fk_news_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_news_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

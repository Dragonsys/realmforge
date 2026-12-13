-- Engine 0.3.0 part 6 batch 2: the military market's sales per round, unit and day (the ruleset's military.market
-- gives each unit a daily supply shared by the round); a new day starts the count again.
CREATE TABLE IF NOT EXISTS military_market (
    round_id INT UNSIGNED NOT NULL,
    unit VARCHAR(32) NOT NULL,
    day INT NOT NULL,
    sold BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (round_id, unit),
    CONSTRAINT fk_military_market_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

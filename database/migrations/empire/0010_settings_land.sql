-- Engine 0.2.0 part 5: the settings a player sets for the empire (empire_settings), and land waiting for a type.
CREATE TABLE IF NOT EXISTS empire_settings (
    empire_id INT UNSIGNED NOT NULL,
    setting_key VARCHAR(32) NOT NULL,
    -- JSON: a map of shares, a rate, or the option chosen
    value TEXT NOT NULL,
    PRIMARY KEY (empire_id, setting_key),
    CONSTRAINT fk_empire_settings FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE empires ADD COLUMN unsettled_land INT NOT NULL DEFAULT 0 AFTER op_tier;

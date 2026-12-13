-- Engine 0.3.0 part 3: upkeep debt per empire and resource, the auto-pay choice, and each round's shared tax rate.
CREATE TABLE IF NOT EXISTS empire_debt (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_debt FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE empires ADD COLUMN debt_auto_pay TINYINT(1) NOT NULL DEFAULT 0 AFTER construction;

CREATE TABLE IF NOT EXISTS round_shared_tax (
    round_id INT UNSIGNED NOT NULL PRIMARY KEY,
    rate DOUBLE NOT NULL,
    CONSTRAINT fk_round_shared_tax FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

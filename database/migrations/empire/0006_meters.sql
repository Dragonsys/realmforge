-- Engine 0.2.0 part 1: meters, and each empire's daily turn bonus.

-- A ruleset's meters (support, morale, approval) per empire: fractions are kept.
CREATE TABLE IF NOT EXISTS empire_meters (
    empire_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    amount DOUBLE NOT NULL,
    PRIMARY KEY (empire_id, item_key),
    CONSTRAINT fk_empire_meters FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The empire's +turns bonus as of its last change: extra turns (or fewer, below 0) handed out by the daily run.
ALTER TABLE empires ADD COLUMN turn_bonus INT NOT NULL DEFAULT 0 AFTER turns_used;

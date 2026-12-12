-- Engine 0.2.0 part 4: spell books (op groups) learned for good, the empire's op tier, and which timed effects came
-- from an enemy (what dispel removes).
CREATE TABLE IF NOT EXISTS empire_op_groups (
    empire_id INT UNSIGNED NOT NULL,
    group_key VARCHAR(32) NOT NULL,
    learned_at BIGINT NOT NULL,
    PRIMARY KEY (empire_id, group_key),
    CONSTRAINT fk_empire_op_groups FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE empires ADD COLUMN op_tier INT NOT NULL DEFAULT 0 AFTER protection_ended_at;
ALTER TABLE empire_effects ADD COLUMN hostile TINYINT(1) NOT NULL DEFAULT 0 AFTER source;

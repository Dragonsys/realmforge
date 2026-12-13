-- Engine 0.3.0 part 4: raider camps per round, the battles fought with them, and what each empire last saw of each.
CREATE TABLE IF NOT EXISTS raider_camps (
    camp_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    camp_key VARCHAR(32) NOT NULL,
    -- unit key => count, resource key => amount and land type => acres, as JSON
    units TEXT NOT NULL,
    loot TEXT NOT NULL,
    land TEXT NOT NULL,
    refilled_at BIGINT NOT NULL,
    -- the empire that raided it last, for a grudge strike
    last_raider_id INT UNSIGNED NULL,
    UNIQUE KEY uq_raider_camps (round_id, camp_key),
    CONSTRAINT fk_raider_camps_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_raider_camps_raider FOREIGN KEY (last_raider_id) REFERENCES empires (empire_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Raids on a camp (kind raid) and a camp's strikes on an empire (kind strike); raids count towards the daily caps.
CREATE TABLE IF NOT EXISTS raider_battles (
    battle_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    camp_id INT UNSIGNED NOT NULL,
    empire_id INT UNSIGNED NOT NULL,
    kind VARCHAR(8) NOT NULL,
    attack_type VARCHAR(32) NOT NULL,
    fought_at BIGINT NOT NULL,
    won TINYINT(1) NOT NULL,
    -- the battle report, as JSON
    result TEXT NOT NULL,
    KEY idx_raider_battles_empire (empire_id, kind, fought_at),
    CONSTRAINT fk_raider_battles_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_raider_battles_camp FOREIGN KEY (camp_id) REFERENCES raider_camps (camp_id) ON DELETE CASCADE,
    CONSTRAINT fk_raider_battles_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What an empire last saw of a camp, from a scout or a raid: its last known strength.
CREATE TABLE IF NOT EXISTS raider_intel (
    empire_id INT UNSIGNED NOT NULL,
    camp_id INT UNSIGNED NOT NULL,
    units TEXT NOT NULL,
    loot TEXT NOT NULL,
    land TEXT NOT NULL,
    seen_at BIGINT NOT NULL,
    source VARCHAR(8) NOT NULL,
    PRIMARY KEY (empire_id, camp_id),
    CONSTRAINT fk_raider_intel_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_raider_intel_camp FOREIGN KEY (camp_id) REFERENCES raider_camps (camp_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Combat, covert ops and magic (phase 6): battles, ops and the timed effects ops leave behind.

-- Every attack, from when it is sent. An attack in flight has resolved_at NULL and its units away from home; the
-- rows also count attacks for the daily caps.
CREATE TABLE IF NOT EXISTS attacks (
    attack_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    attacker_id INT UNSIGNED NOT NULL,
    defender_id INT UNSIGNED NOT NULL,
    attack_type VARCHAR(32) NOT NULL,
    -- unit key => count sent, as JSON
    units TEXT NOT NULL,
    sent_at BIGINT NOT NULL,
    arrives_at BIGINT NOT NULL,
    resolved_at BIGINT NULL,
    won TINYINT(1) NULL,
    -- the battle report, as JSON
    result TEXT NULL,
    KEY idx_attacks_attacker (attacker_id, sent_at),
    KEY idx_attacks_defender (defender_id, sent_at),
    KEY idx_attacks_due (resolved_at, arrives_at),
    CONSTRAINT fk_attacks_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_attacks_attacker FOREIGN KEY (attacker_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_attacks_defender FOREIGN KEY (defender_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every covert op and spell. One planned in WorldCalendar waits with resolved_at NULL until due_at.
CREATE TABLE IF NOT EXISTS spy_ops (
    op_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    caster_id INT UNSIGNED NOT NULL,
    -- NULL for an op on the caster's own empire
    target_id INT UNSIGNED NULL,
    op_key VARCHAR(32) NOT NULL,
    cast_at BIGINT NOT NULL,
    due_at BIGINT NOT NULL,
    resolved_at BIGINT NULL,
    success TINYINT(1) NULL,
    exposed TINYINT(1) NULL,
    -- what the op found or did, as JSON
    result TEXT NULL,
    KEY idx_spy_ops_caster (caster_id, op_key, cast_at),
    KEY idx_spy_ops_due (resolved_at, due_at),
    CONSTRAINT fk_spy_ops_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_spy_ops_caster FOREIGN KEY (caster_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_spy_ops_target FOREIGN KEY (target_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Timed effects: a modifier (RulesetSchema::MODIFIERS) multiplied in until expires_at.
CREATE TABLE IF NOT EXISTS empire_effects (
    effect_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    empire_id INT UNSIGNED NOT NULL,
    modifier VARCHAR(64) NOT NULL,
    value DOUBLE NOT NULL,
    -- the op that set it
    source VARCHAR(32) NOT NULL,
    expires_at BIGINT NOT NULL,
    KEY idx_empire_effects (empire_id, expires_at),
    KEY idx_empire_effects_expiry (expires_at),
    CONSTRAINT fk_empire_effects FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

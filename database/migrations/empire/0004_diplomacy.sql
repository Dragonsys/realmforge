-- Diplomacy (phase 7): treaties, wars, ally aid and alliance groups.

-- A treaty of one of the ruleset's types: proposed by empire_a to empire_b; pending, active or ended.
CREATE TABLE IF NOT EXISTS treaties (
    treaty_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    treaty_type VARCHAR(32) NOT NULL,
    empire_a INT UNSIGNED NOT NULL,
    empire_b INT UNSIGNED NOT NULL,
    status VARCHAR(16) NOT NULL,
    proposed_at BIGINT NOT NULL,
    started_at BIGINT NULL,
    ended_at BIGINT NULL,
    ended_by INT UNSIGNED NULL,
    KEY idx_treaties_a (empire_a, status),
    KEY idx_treaties_b (empire_b, status),
    CONSTRAINT fk_treaties_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_treaties_a FOREIGN KEY (empire_a) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_treaties_b FOREIGN KEY (empire_b) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A declaration of war; ended_at is set when the declarer calls it off or the two sign a treaty.
CREATE TABLE IF NOT EXISTS wars (
    war_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    declarer_id INT UNSIGNED NOT NULL,
    target_id INT UNSIGNED NOT NULL,
    declared_at BIGINT NOT NULL,
    ended_at BIGINT NULL,
    KEY idx_wars_declarer (declarer_id, ended_at),
    KEY idx_wars_target (target_id, ended_at),
    CONSTRAINT fk_wars_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_wars_declarer FOREIGN KEY (declarer_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_wars_target FOREIGN KEY (target_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aid sent to a treaty partner, for the daily cap.
CREATE TABLE IF NOT EXISTS aid_log (
    aid_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sender_id INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    -- {"resources": {...}, "units": {...}} as JSON
    goods TEXT NOT NULL,
    sent_at BIGINT NOT NULL,
    KEY idx_aid_sender (sender_id, sent_at),
    CONSTRAINT fk_aid_sender FOREIGN KEY (sender_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_aid_recipient FOREIGN KEY (recipient_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alliances (
    alliance_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    name VARCHAR(32) NOT NULL,
    tag VARCHAR(5) NOT NULL,
    leader_id INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL,
    UNIQUE KEY uq_alliances_name (round_id, name),
    UNIQUE KEY uq_alliances_tag (round_id, tag),
    CONSTRAINT fk_alliances_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An empire belongs to at most one alliance.
CREATE TABLE IF NOT EXISTS alliance_members (
    empire_id INT UNSIGNED NOT NULL PRIMARY KEY,
    alliance_id INT UNSIGNED NOT NULL,
    joined_at BIGINT NOT NULL,
    KEY idx_alliance_members (alliance_id, joined_at),
    CONSTRAINT fk_alliance_members_alliance FOREIGN KEY (alliance_id) REFERENCES alliances (alliance_id) ON DELETE CASCADE,
    CONSTRAINT fk_alliance_members_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alliance_invites (
    alliance_id INT UNSIGNED NOT NULL,
    empire_id INT UNSIGNED NOT NULL,
    invited_at BIGINT NOT NULL,
    PRIMARY KEY (alliance_id, empire_id),
    CONSTRAINT fk_alliance_invites_alliance FOREIGN KEY (alliance_id) REFERENCES alliances (alliance_id) ON DELETE CASCADE,
    CONSTRAINT fk_alliance_invites_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

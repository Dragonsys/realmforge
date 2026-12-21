-- Engine 0.6.0: group attacks (#229). Allies pool their armies in one attack (combat.group).
-- `server` on the group and its members is unused for now: it names the server an empire or a target lives on, once play
-- between servers exists. A group attack open on this server has it NULL.

-- A group attack: opened by an empire against a target empire (target_empire_id) or a whole alliance (target_alliance_id, a plain
-- column: the alliance may close while the group is open), open until launch_at, then `resolved` (fought once, with the pooled
-- units) or `cancelled` (the units went home again).
CREATE TABLE IF NOT EXISTS group_attacks (
    group_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    opener_id INT UNSIGNED NOT NULL,
    attack_type VARCHAR(32) NOT NULL,
    target_empire_id INT UNSIGNED NULL,
    target_alliance_id INT UNSIGNED NULL,
    target_server VARCHAR(64) NULL,
    status VARCHAR(16) NOT NULL,
    opened_at BIGINT NOT NULL,
    launch_at BIGINT NOT NULL,
    closed_at BIGINT NULL,
    result TEXT NULL,
    KEY idx_group_attacks_due (status, launch_at),
    KEY idx_group_attacks_round (round_id, status),
    CONSTRAINT fk_group_attacks_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_group_attacks_opener FOREIGN KEY (opener_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The empires in a group attack and the units each committed (unit key => count as JSON): they are away from home until the
-- group is resolved or cancelled. An empire is in at most one open group at a time.
CREATE TABLE IF NOT EXISTS group_attack_members (
    group_id INT UNSIGNED NOT NULL,
    empire_id INT UNSIGNED NOT NULL,
    units TEXT NOT NULL,
    server VARCHAR(64) NULL,
    joined_at BIGINT NOT NULL,
    PRIMARY KEY (group_id, empire_id),
    KEY idx_group_members_empire (empire_id),
    CONSTRAINT fk_group_members_group FOREIGN KEY (group_id) REFERENCES group_attacks (group_id) ON DELETE CASCADE,
    CONSTRAINT fk_group_members_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An attack fought as part of a group attack names the group: the group counts once for the daily caps, whoever and however many
-- the members and the battles.
ALTER TABLE attacks ADD COLUMN group_id INT UNSIGNED NULL AFTER attack_type;

-- Engine 0.6.0: nations (#228). Elected alliance leaders and relations between alliances (diplomacy.nations).
-- `home_server` is unused for now: it names the server a whole nation lives on, once play between servers exists.
-- `leader_since` is when the current leader took the lead, for the length of a term.
ALTER TABLE alliances
    ADD COLUMN home_server VARCHAR(64) NULL AFTER tag,
    ADD COLUMN leader_since BIGINT NULL AFTER leader_id;
UPDATE alliances SET leader_since = created_at WHERE leader_since IS NULL;

-- An election in an alliance: of a kind (`term`: the term ran out, `vacancy`: the leader left, `confidence`: enough
-- members filed a motion), open until closes_at and then closed with a result (`won`, `kept`: the leader stays, `failed`).
CREATE TABLE IF NOT EXISTS alliance_elections (
    election_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    alliance_id INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    opened_at BIGINT NOT NULL,
    closes_at BIGINT NOT NULL,
    closed_at BIGINT NULL,
    winner_id INT UNSIGNED NULL,
    result VARCHAR(16) NULL,
    KEY idx_elections_due (status, closes_at),
    KEY idx_elections_alliance (alliance_id, status),
    CONSTRAINT fk_elections_alliance FOREIGN KEY (alliance_id) REFERENCES alliances (alliance_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A member standing in an election.
CREATE TABLE IF NOT EXISTS alliance_candidates (
    election_id INT UNSIGNED NOT NULL,
    empire_id INT UNSIGNED NOT NULL,
    stood_at BIGINT NOT NULL,
    PRIMARY KEY (election_id, empire_id),
    CONSTRAINT fk_candidates_election FOREIGN KEY (election_id) REFERENCES alliance_elections (election_id) ON DELETE CASCADE,
    CONSTRAINT fk_candidates_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One vote per member per election.
CREATE TABLE IF NOT EXISTS alliance_votes (
    election_id INT UNSIGNED NOT NULL,
    voter_id INT UNSIGNED NOT NULL,
    candidate_id INT UNSIGNED NOT NULL,
    voted_at BIGINT NOT NULL,
    PRIMARY KEY (election_id, voter_id),
    KEY idx_votes_candidate (election_id, candidate_id),
    CONSTRAINT fk_votes_election FOREIGN KEY (election_id) REFERENCES alliance_elections (election_id) ON DELETE CASCADE,
    CONSTRAINT fk_votes_voter FOREIGN KEY (voter_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_votes_candidate FOREIGN KEY (candidate_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A member's motion of no confidence in the leader; enough of them open an election.
CREATE TABLE IF NOT EXISTS alliance_motions (
    alliance_id INT UNSIGNED NOT NULL,
    empire_id INT UNSIGNED NOT NULL,
    filed_at BIGINT NOT NULL,
    PRIMARY KEY (alliance_id, empire_id),
    CONSTRAINT fk_motions_alliance FOREIGN KEY (alliance_id) REFERENCES alliances (alliance_id) ON DELETE CASCADE,
    CONSTRAINT fk_motions_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A relation between two alliances, set by their leaders: `war` (declared by alliance_a, in force at once) or `treaty`
-- (proposed by alliance_a, in force once alliance_b's leader accepts) of one of the ruleset's treaty types.
-- The status is pending, active, ended, declined or withdrawn. The rows go when either alliance closes.
CREATE TABLE IF NOT EXISTS alliance_relations (
    relation_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    alliance_a INT UNSIGNED NOT NULL,
    alliance_b INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    treaty_type VARCHAR(32) NULL,
    status VARCHAR(16) NOT NULL,
    proposed_at BIGINT NOT NULL,
    started_at BIGINT NULL,
    ended_at BIGINT NULL,
    ended_by INT UNSIGNED NULL,
    KEY idx_relations_a (alliance_a, status),
    KEY idx_relations_b (alliance_b, status),
    CONSTRAINT fk_relations_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_relations_a FOREIGN KEY (alliance_a) REFERENCES alliances (alliance_id) ON DELETE CASCADE,
    CONSTRAINT fk_relations_b FOREIGN KEY (alliance_b) REFERENCES alliances (alliance_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

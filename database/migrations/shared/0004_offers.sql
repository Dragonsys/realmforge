-- Shared feature `offers` (docs/ENGINE_PLAN.md, 0.4.0 part 4): offers an owner may take or decline, for every
-- family. Owners are owner keys ("empire:12"), so one table serves every family; rows go with their round.

-- An offer made to an owner: what it asks (`price`) and gives (`gives`) as JSON snapshots taken when it was posted, the
-- offer's own `params` (handed to the ruleset action it may run) and when it closes. `status` is open, taken,
-- declined or expired (it also reads expired when its owner fell).
CREATE TABLE IF NOT EXISTS owner_offers (
    offer_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    owner_key VARCHAR(48) NOT NULL,
    kind VARCHAR(32) NOT NULL,
    params TEXT NOT NULL,
    price TEXT NOT NULL,
    gives TEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'open',
    posted_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    closed_at BIGINT NULL,
    KEY idx_owner_offers_owner (round_id, owner_key, status),
    KEY idx_owner_offers_expiry (round_id, status, expires_at),
    CONSTRAINT fk_owner_offers_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The UTC days (Unix time / 86400) the daily run has rolled the offers' chances, so a day is never run twice.
CREATE TABLE IF NOT EXISTS offer_runs (
    round_id INT UNSIGNED NOT NULL,
    day INT NOT NULL,
    PRIMARY KEY (round_id, day),
    CONSTRAINT fk_offer_runs_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

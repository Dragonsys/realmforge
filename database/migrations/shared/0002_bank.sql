-- Shared feature `bank` (docs/REALMFORGE_PLAN.md#shared-features): holdings bought for a term, and when each round's
-- interest on a resource was last paid.

CREATE TABLE IF NOT EXISTS bank_holdings (
    holding_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    owner_key VARCHAR(64) NOT NULL,
    holding_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    rate DOUBLE NOT NULL,
    started_at BIGINT NOT NULL,
    due_at BIGINT NOT NULL,
    KEY idx_bank_holdings_owner (round_id, owner_key),
    CONSTRAINT fk_bank_holdings_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_interest_runs (
    round_id INT UNSIGNED NOT NULL,
    resource_key VARCHAR(32) NOT NULL,
    paid_at BIGINT NOT NULL,
    PRIMARY KEY (round_id, resource_key),
    CONSTRAINT fk_bank_interest_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

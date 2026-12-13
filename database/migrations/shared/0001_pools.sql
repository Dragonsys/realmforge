-- Shared feature `pools` (docs/REALMFORGE_PLAN.md#shared-features): named stores per round, for every family.
-- A pool's row is made with its start amount the first time the round's pools are read or changed.

CREATE TABLE IF NOT EXISTS round_pools (
    round_id INT UNSIGNED NOT NULL,
    pool_key VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (round_id, pool_key),
    CONSTRAINT fk_round_pools_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

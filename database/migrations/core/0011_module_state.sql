-- Core: what a module keeps between a player's moves (docs/MODULES.md#state-between-moves). Written and read only
-- through the module host's Play, one row per name; the engine keeps its own counters here under names that start with
-- an underscore (the daily count). The rows go with their round, and with the module's removal unless the admin keeps
-- its data. There is no key on `modules`: a module removed with its data kept finds its state again when installed.

CREATE TABLE IF NOT EXISTS module_state (
    module VARCHAR(32) NOT NULL,
    owner_key VARCHAR(40) NOT NULL,
    round_id INT UNSIGNED NOT NULL,
    name VARCHAR(65) NOT NULL,
    value TEXT NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (module, owner_key, round_id, name),
    KEY idx_module_state_round (round_id),
    CONSTRAINT fk_module_state_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

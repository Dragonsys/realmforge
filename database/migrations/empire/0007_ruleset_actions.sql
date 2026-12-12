-- Engine 0.2.0 part 2: queued ruleset actions, the nightly run and its reports.

-- A ruleset action that waits: until due_at, or (due_at NULL) until the acting empire's next nightly run.
CREATE TABLE IF NOT EXISTS empire_queued_actions (
    queued_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    empire_id INT UNSIGNED NOT NULL,
    target_id INT UNSIGNED NULL,
    action_key VARCHAR(32) NOT NULL,
    -- the action's item and amount, as JSON
    params TEXT NOT NULL,
    queued_at BIGINT NOT NULL,
    due_at BIGINT NULL,
    KEY idx_empire_queued_actions_due (due_at),
    KEY idx_empire_queued_actions_empire (empire_id),
    CONSTRAINT fk_empire_queued_actions_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_empire_queued_actions_target FOREIGN KEY (target_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The nightly run has been applied to the empire up to this time (Unix seconds).
ALTER TABLE empires ADD COLUMN nightly_at BIGINT NULL AFTER world_day;

-- What the nightly run did to an empire, shown once at the player's next visit.
CREATE TABLE IF NOT EXISTS empire_reports (
    report_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    empire_id INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL,
    -- the run's events, as JSON
    events TEXT NOT NULL,
    seen TINYINT(1) NOT NULL DEFAULT 0,
    KEY idx_empire_reports (empire_id, seen),
    CONSTRAINT fk_empire_reports FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

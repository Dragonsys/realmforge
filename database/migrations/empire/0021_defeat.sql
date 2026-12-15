-- Engine 0.4.0 part 2: defeat, death and starting over. An empire is `active`, or out of play: `dead` or `out`
-- (the ruleset words the second). `out_at` and `out_reason` say when and why; `restarts` counts the times it started
-- again in the round. The row and its final state stay, for the standings.
ALTER TABLE empires
    ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'active' AFTER user_id,
    ADD COLUMN out_at BIGINT NULL AFTER status,
    ADD COLUMN out_reason VARCHAR(32) NULL AFTER out_at,
    ADD COLUMN restarts INT UNSIGNED NOT NULL DEFAULT 0 AFTER out_reason,
    ADD KEY idx_empires_status (round_id, status);

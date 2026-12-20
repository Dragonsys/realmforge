-- Core: the admin's player editor (docs/CORE_SPEC.md#admin-panel). A timed lock on an account, a session version that
-- "sign out everywhere" and a password reset raise, and the admin log: one row for every change an admin makes to a player.
-- Times are Unix seconds.

-- The admin log. admin_user_id is always NULL until players can be admins (a later issue); admin_address is the client
-- address the change came from. user_id names the player but is not a foreign key, so the history outlives the account.
-- `changes` is JSON: field => {from, to}, never a password or a hash.
CREATE TABLE IF NOT EXISTS admin_log (
    log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_at BIGINT NOT NULL,
    admin_user_id INT UNSIGNED NULL,
    admin_address VARCHAR(45) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    action VARCHAR(48) NOT NULL,
    changes TEXT NOT NULL,
    reason VARCHAR(255) NOT NULL,
    PRIMARY KEY (log_id),
    KEY idx_admin_log_player (user_id, log_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- locked_until: the account is shut out like a banned one until that time, then it opens by itself (compared with the
-- clock, so no task is needed). session_version: a session or API call made under an older version stops working.
ALTER TABLE users
    ADD COLUMN locked_until BIGINT NULL,
    ADD COLUMN lock_reason VARCHAR(255) NULL,
    ADD COLUMN locked_at BIGINT NULL,
    ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0;

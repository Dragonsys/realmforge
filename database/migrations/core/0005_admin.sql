-- Core: the admin panel and the JSON API. Settings changed in the admin panel, player bans with a reason,
-- announcements, personal API tokens, and the progress of background backups.

-- Server settings changed in the admin panel; each overrides the same key of config/config.php (value is JSON).
CREATE TABLE IF NOT EXISTS settings (
    name VARCHAR(64) NOT NULL,
    value TEXT NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users ADD COLUMN ban_reason VARCHAR(255) NULL, ADD COLUMN banned_at BIGINT NULL;

-- Notices shown at the top of every page until they expire (or always, with no expiry).
CREATE TABLE IF NOT EXISTS announcements (
    announcement_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    message VARCHAR(500) NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NULL,
    PRIMARY KEY (announcement_id),
    KEY idx_announcements_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A player's personal API tokens. Only the SHA-256 hash of a token is kept; the token is shown once.
CREATE TABLE IF NOT EXISTS api_tokens (
    token_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at BIGINT NOT NULL,
    last_used_at BIGINT NULL,
    PRIMARY KEY (token_id),
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    KEY idx_api_tokens_user (user_id),
    CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Background backups: a job dumps a batch of rows per scheduler run, so a big database never stalls a request.
CREATE TABLE IF NOT EXISTS backup_jobs (
    job_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    file VARCHAR(128) NOT NULL,
    status VARCHAR(16) NOT NULL,
    started_at BIGINT NOT NULL,
    finished_at BIGINT NULL,
    tables TEXT NOT NULL,
    table_index INT UNSIGNED NOT NULL DEFAULT 0,
    row_offset BIGINT UNSIGNED NOT NULL DEFAULT 0,
    rows_done BIGINT UNSIGNED NOT NULL DEFAULT 0,
    error TEXT NULL,
    PRIMARY KEY (job_id),
    KEY idx_backup_jobs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

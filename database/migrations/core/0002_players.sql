-- Core: player accounts, rounds and the news, shared by every game family.
-- Times are Unix seconds (BIGINT), like the scheduler's.

CREATE TABLE IF NOT EXISTS users (
    user_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(24) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at BIGINT NOT NULL,
    last_login BIGINT NULL,
    banned TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rounds (
    round_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(64) NOT NULL,
    ruleset VARCHAR(20) NOT NULL,
    -- active or ended; at most one round is active
    status VARCHAR(16) NOT NULL,
    starts_at BIGINT NOT NULL,
    ends_at BIGINT NOT NULL,
    -- round settings as JSON (phase 8 fills it)
    settings TEXT NOT NULL,
    KEY idx_rounds_status (status, round_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news (
    news_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    -- what the item is about or for, in the family's own terms (an empire id), and its name when posted; null for
    -- round-wide items
    subject_id INT UNSIGNED NULL,
    subject_name VARCHAR(64) NULL,
    -- 1: on the public feed; 0: only in that subject's own report
    public TINYINT(1) NOT NULL,
    -- a language key (news.<event>) and its parameters as JSON
    event VARCHAR(64) NOT NULL,
    params TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    KEY idx_news_feed (round_id, public, news_id),
    KEY idx_news_subject (round_id, subject_id, news_id),
    CONSTRAINT fk_news_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

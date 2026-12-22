-- Core: computer players (docs/CORE_SPEC.md#computer-players). A computer player is an ordinary account (users.computer = 1) with
-- a made-up name, an address that cannot receive mail and a password nobody can use, so it cannot sign in. Its row here says
-- how it plays: a personality and a difficulty, the time zone and hours it plays in, when it next wakes, and the switches the
-- LLM driver reads (llm, model). A player the admin removed keeps its row with retired_at set, so its name and history stay.
-- Times are Unix seconds, except computer_activity.day, which is the UTC date as YYYYMMDD.
ALTER TABLE users
    ADD COLUMN computer TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS computer_players (
    user_id INT UNSIGNED NOT NULL,
    personality VARCHAR(24) NOT NULL,
    difficulty VARCHAR(16) NOT NULL,
    timezone VARCHAR(48) NOT NULL,
    -- the local hour the daily play window opens (0 to 23), how many hours it stays open, and how many sessions it holds
    play_start TINYINT UNSIGNED NOT NULL,
    play_hours TINYINT UNSIGNED NOT NULL,
    sessions TINYINT UNSIGNED NOT NULL,
    -- 1: the admin added it by hand, so the target count does not count it
    manual TINYINT(1) NOT NULL DEFAULT 0,
    llm TINYINT(1) NOT NULL DEFAULT 0,
    model VARCHAR(96) NULL,
    next_wake_at BIGINT NULL,
    last_wake_at BIGINT NULL,
    wakes INT UNSIGNED NOT NULL DEFAULT 0,
    actions INT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    retired_at BIGINT NULL,
    PRIMARY KEY (user_id),
    KEY idx_computer_players_wake (retired_at, next_wake_at),
    CONSTRAINT fk_computer_players_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What each computer player did each UTC day (kept 30 days): sessions, moves played and moves the game refused.
CREATE TABLE IF NOT EXISTS computer_activity (
    user_id INT UNSIGNED NOT NULL,
    day INT UNSIGNED NOT NULL,
    wakes INT UNSIGNED NOT NULL DEFAULT 0,
    actions INT UNSIGNED NOT NULL DEFAULT 0,
    refused INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, day),
    CONSTRAINT fk_computer_activity_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

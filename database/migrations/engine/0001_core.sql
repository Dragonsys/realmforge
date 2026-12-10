-- Engine core: the scheduler's task clocks and log, and rate-limit counters.
-- Game tables (users, rounds, empires, ...) arrive with the engine core in phase 3.

CREATE TABLE IF NOT EXISTS scheduler_tasks (
    task_name VARCHAR(64) NOT NULL PRIMARY KEY,
    -- Unix time the task last ran (less any unused part of an interval, so frequent calls lose no time).
    last_run BIGINT NOT NULL,
    interval_minutes INT NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS scheduler_log (
    log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_name VARCHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL,
    result VARCHAR(1000) NOT NULL DEFAULT '',
    duration_ms DECIMAL(12,2) NOT NULL DEFAULT 0,
    run_time DATETIME NOT NULL,
    KEY idx_scheduler_log_task (task_name, run_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Marks when an outside runner (bin/scheduler.php or /webcron.php) last called the scheduler.
CREATE TABLE IF NOT EXISTS scheduler_runner (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    last_cron_run BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    -- sha256 of the key (for example "admin-login:<address>")
    bucket CHAR(64) NOT NULL PRIMARY KEY,
    window_start BIGINT NOT NULL,
    hits INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

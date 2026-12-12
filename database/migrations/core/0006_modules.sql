-- Core: modules (docs/MODULES.md). Which modules are installed and switched on, their settings, and each player's
-- preferences for them. A module's own tables come from its own migrations and are named mod_<name>_...

CREATE TABLE IF NOT EXISTS modules (
    name VARCHAR(32) NOT NULL,
    version VARCHAR(32) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    installed_at BIGINT NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A module's settings, set in the admin panel (value is JSON).
CREATE TABLE IF NOT EXISTS module_settings (
    module VARCHAR(32) NOT NULL,
    name VARCHAR(64) NOT NULL,
    value TEXT NOT NULL,
    PRIMARY KEY (module, name),
    CONSTRAINT fk_module_settings_module FOREIGN KEY (module) REFERENCES modules (name) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A player's preferences for a module (value is JSON).
CREATE TABLE IF NOT EXISTS module_preferences (
    module VARCHAR(32) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    value TEXT NOT NULL,
    PRIMARY KEY (module, user_id, name),
    KEY idx_module_preferences_user (user_id),
    CONSTRAINT fk_module_preferences_module FOREIGN KEY (module) REFERENCES modules (name) ON DELETE CASCADE,
    CONSTRAINT fk_module_preferences_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

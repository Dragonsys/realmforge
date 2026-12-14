-- Core: a player's own settings for the game's pages, kept across rounds (value is JSON), such as a reminder they
-- switched on or the filters they chose for a list.
CREATE TABLE IF NOT EXISTS player_settings (
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(48) NOT NULL,
    value TEXT NOT NULL,
    PRIMARY KEY (user_id, name),
    CONSTRAINT fk_player_settings_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The war chronicle's record of battles, one row each.
CREATE TABLE IF NOT EXISTS mod_chronicle_battles (
    battle_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    attacker_id INT UNSIGNED NOT NULL,
    attacker VARCHAR(32) NOT NULL,
    defender_id INT UNSIGNED NOT NULL,
    defender VARCHAR(32) NOT NULL,
    kind VARCHAR(32) NOT NULL,
    won TINYINT(1) NOT NULL,
    fought_at BIGINT NOT NULL,
    KEY idx_mod_chronicle_round (round_id, battle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

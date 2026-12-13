-- Engine 0.3.0 part 5 batch 1: treaty tribute. tribute_due holds what partners have paid an empire that it has not
-- collected yet (at its next turn or action): the payer only adds rows and the recipient only deletes its own by id,
-- so neither waits on the other. treaty_tribute keeps each treaty's running total per payer.
CREATE TABLE IF NOT EXISTS tribute_due (
    due_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    empire_id INT UNSIGNED NOT NULL,
    resource VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    KEY idx_tribute_due_empire (empire_id),
    CONSTRAINT fk_tribute_due_empire FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS treaty_tribute (
    treaty_id INT UNSIGNED NOT NULL,
    payer_id INT UNSIGNED NOT NULL,
    resource VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (treaty_id, payer_id, resource),
    CONSTRAINT fk_treaty_tribute_treaty FOREIGN KEY (treaty_id) REFERENCES treaties (treaty_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

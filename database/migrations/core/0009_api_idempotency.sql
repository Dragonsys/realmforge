-- Core: an API action sent with an Idempotency-Key runs once per token and key. The first answer is kept for a day
-- and sent again for a repeat; status is NULL while the first is still running.
CREATE TABLE IF NOT EXISTS api_idempotency (
    token_id INT UNSIGNED NOT NULL,
    idem_key VARCHAR(64) NOT NULL,
    action VARCHAR(32) NOT NULL,
    created_at BIGINT NOT NULL,
    status SMALLINT UNSIGNED NULL,
    body MEDIUMTEXT NULL,
    PRIMARY KEY (token_id, idem_key),
    KEY idx_api_idempotency_created (created_at),
    CONSTRAINT fk_api_idempotency_token FOREIGN KEY (token_id) REFERENCES api_tokens (token_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Core: messages between players. Each side deletes its own copy; the row goes once both have.

CREATE TABLE IF NOT EXISTS messages (
    message_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sender_id INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    subject VARCHAR(100) NOT NULL,
    body TEXT NOT NULL,
    sent_at BIGINT NOT NULL,
    read_at BIGINT NULL,
    sender_deleted TINYINT(1) NOT NULL DEFAULT 0,
    recipient_deleted TINYINT(1) NOT NULL DEFAULT 0,
    KEY idx_messages_inbox (recipient_id, recipient_deleted, message_id),
    KEY idx_messages_sent (sender_id, sender_deleted, message_id),
    CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_recipient FOREIGN KEY (recipient_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

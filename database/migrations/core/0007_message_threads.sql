-- Core: messages in threads, and notices from the game. A thread is a first message and its replies between two
-- players; notices have no sender and gather in one thread per player.

ALTER TABLE messages DROP FOREIGN KEY fk_messages_sender;
ALTER TABLE messages
    MODIFY sender_id INT UNSIGNED NULL,
    ADD COLUMN thread_id BIGINT UNSIGNED NULL AFTER message_id,
    ADD KEY idx_messages_thread (thread_id, message_id);
ALTER TABLE messages
    ADD CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users (user_id) ON DELETE CASCADE;
UPDATE messages SET thread_id = message_id WHERE thread_id IS NULL;

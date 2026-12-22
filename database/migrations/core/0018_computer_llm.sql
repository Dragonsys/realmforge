-- Core: the optional language-model driver for computer players (docs/CORE_SPEC.md#the-language-model-driver). The driver runs only
-- in the command-line worker (bin/computer_players.php). A player's llm and model columns (0017) say whether and with which model it
-- plays that way; these columns and tables hold what the worker needs to remember. Times are Unix seconds, money is in millionths of
-- a US dollar (cost_micro), so no rounding creeps in.
ALTER TABLE computer_players
    -- calls in a row that failed (a call that works sets it back to 0); from 3 the player plays with the built-in strategy
    ADD COLUMN llm_failures TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- when the worker may try the model again after failures
    ADD COLUMN llm_retry_at BIGINT NULL,
    -- set by the admin's Wake now: the worker plays this player at its next run
    ADD COLUMN llm_wake_at BIGINT NULL;

-- Every call to the model: who, when, which model, what it used and cost, how it ended, and a short redacted excerpt of what came back
-- (never the key). Kept 30 days. Today's spend of a player and of the whole game is the sum of its rows for the UTC day.
CREATE TABLE IF NOT EXISTS computer_llm_calls (
    call_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    created_at BIGINT NOT NULL,
    -- play: one step of a session; chat: a reply to a message
    kind VARCHAR(8) NOT NULL,
    model VARCHAR(96) NOT NULL,
    -- ok, error (the provider, the network or an answer that could not be read), blocked (a reply that repeated the instructions)
    status VARCHAR(16) NOT NULL,
    prompt_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    completion_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    cost_micro BIGINT UNSIGNED NOT NULL DEFAULT 0,
    -- tool calls kept, and tool calls dropped as unknown, excluded or invalid
    moves SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    dropped SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    excerpt VARCHAR(400) NOT NULL DEFAULT '',
    PRIMARY KEY (call_id),
    KEY idx_computer_llm_calls_player (user_id, created_at),
    KEY idx_computer_llm_calls_time (created_at),
    CONSTRAINT fk_computer_llm_calls_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The messages sent to a computer player that its chat has seen: when a reply is due and how it ended (pending, replied, skipped).
CREATE TABLE IF NOT EXISTS computer_chat (
    message_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    due_at BIGINT NOT NULL,
    state VARCHAR(12) NOT NULL DEFAULT 'pending',
    handled_at BIGINT NULL,
    PRIMARY KEY (message_id),
    KEY idx_computer_chat_due (state, due_at),
    CONSTRAINT fk_computer_chat_message FOREIGN KEY (message_id) REFERENCES messages (message_id) ON DELETE CASCADE,
    CONSTRAINT fk_computer_chat_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

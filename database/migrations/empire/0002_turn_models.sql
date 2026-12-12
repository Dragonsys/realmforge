-- Turn models (phase 5): economy-tick and world-day progress per empire, planned days and orders in flight.

-- ContinuousWithActions: economy ticks are applied up to ticked_at (Unix seconds); `turns` holds the action turns.
-- WorldCalendar: in-game days up to world_day have been applied (day 0 is the round's first).
ALTER TABLE empires
    ADD COLUMN ticked_at BIGINT NULL AFTER last_turn_at,
    ADD COLUMN world_day INT NULL AFTER ticked_at;

-- WorldCalendar: the actions a player planned, per in-game day and slot (an action key or an order key).
CREATE TABLE IF NOT EXISTS empire_plans (
    empire_id INT UNSIGNED NOT NULL,
    day INT NOT NULL,
    slot TINYINT UNSIGNED NOT NULL,
    action_key VARCHAR(32) NOT NULL,
    -- an order's units as JSON; {} for an action
    params TEXT NOT NULL,
    PRIMARY KEY (empire_id, day, slot),
    CONSTRAINT fk_empire_plans FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Orders in flight: the units left home at sent_at and the order takes effect at arrives_at.
CREATE TABLE IF NOT EXISTS empire_orders (
    order_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    empire_id INT UNSIGNED NOT NULL,
    order_key VARCHAR(32) NOT NULL,
    -- unit key => count, as JSON
    units TEXT NOT NULL,
    sent_at BIGINT NOT NULL,
    arrives_at BIGINT NOT NULL,
    KEY idx_empire_orders_due (arrives_at),
    KEY idx_empire_orders_empire (empire_id),
    CONSTRAINT fk_empire_orders FOREIGN KEY (empire_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

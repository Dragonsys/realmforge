-- Orders family (docs/ORDERS_PLAN.md#orders-a-side-gives-without-a-unit): the sealed orders a side gives as a whole, with no unit to carry
-- them, such as a call to muster at a place or a tithe. One row per side, turn and slot; the slot numbers a side's orders for the turn
-- (1 up), so a side may give several. `type` is one of the ruleset's extra types with side scope, `place` the place it names (null for
-- none) and `extra` its own values as JSON text. Written, replaced and cleared like the unit orders in `ord_orders`, and kept under
-- their turn number once it is settled.
CREATE TABLE IF NOT EXISTS ord_side_orders (
    round_id INT UNSIGNED NOT NULL,
    turn_no INT UNSIGNED NOT NULL,
    side_id INT UNSIGNED NOT NULL,
    slot SMALLINT UNSIGNED NOT NULL,
    type VARCHAR(32) NOT NULL,
    place VARCHAR(32) NULL,
    extra TEXT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (round_id, turn_no, side_id, slot),
    KEY idx_ord_side_orders_side (side_id),
    CONSTRAINT fk_ord_side_orders_turn FOREIGN KEY (round_id, turn_no) REFERENCES ord_turns (round_id, turn_no) ON DELETE CASCADE,
    CONSTRAINT fk_ord_side_orders_side FOREIGN KEY (side_id) REFERENCES ord_sides (side_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

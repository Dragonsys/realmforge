-- Orders family (docs/ORDERS_PLAN.md#data-model): sides, their units, the turns, the sealed orders, what happened and the reports.
-- Needs the core tables (users, rounds). Every table belongs to a round and is cleared with it (OrdersFamily's round purge);
-- the foreign keys to the round cascade as well, so deleting a round row leaves nothing behind. Times are Unix seconds (BIGINT).
-- JSON is kept as TEXT, as in the empire family. A unit's place is not here: it is the core's map_occupants row of kind `unit`.

-- A side is one player's part in one round. `seat` is the ruleset's key for it (null for a side that was spawned).
CREATE TABLE IF NOT EXISTS ord_sides (
    side_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    seat VARCHAR(32) NULL,
    name VARCHAR(32) NOT NULL,
    status ENUM('active', 'dormant', 'out') NOT NULL DEFAULT 'active',
    -- turns in a row in which the side wrote no order at all
    idle_turns SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    joined_at BIGINT NOT NULL,
    score BIGINT NOT NULL DEFAULT 0,
    -- the ruleset's own values, as JSON
    state TEXT NOT NULL,
    UNIQUE KEY uq_ord_sides_player (round_id, user_id),
    UNIQUE KEY uq_ord_sides_seat (round_id, seat),
    KEY idx_ord_sides_score (round_id, score),
    CONSTRAINT fk_ord_sides_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_ord_sides_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ord_units (
    unit_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    side_id INT UNSIGNED NOT NULL,
    type VARCHAR(32) NOT NULL,
    name VARCHAR(32) NULL,
    status ENUM('active', 'destroyed') NOT NULL DEFAULT 'active',
    created_turn INT UNSIGNED NOT NULL,
    ended_turn INT UNSIGNED NULL,
    -- the ruleset's own values, as JSON
    state TEXT NOT NULL,
    KEY idx_ord_units_side (side_id, status),
    KEY idx_ord_units_round (round_id, status),
    CONSTRAINT fk_ord_units_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_ord_units_side FOREIGN KEY (side_id) REFERENCES ord_sides (side_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per turn. The row is the lock that serialises a settlement against order writes: a settlement takes it FOR UPDATE and an
-- order write takes it FOR SHARE. `status` is `open` while orders are taken, `resolving` while a settlement holds it and `resolved` after.
CREATE TABLE IF NOT EXISTS ord_turns (
    round_id INT UNSIGNED NOT NULL,
    turn_no INT UNSIGNED NOT NULL,
    status ENUM('open', 'resolving', 'resolved') NOT NULL DEFAULT 'open',
    opens_at BIGINT NOT NULL,
    deadline BIGINT NOT NULL,
    resolved_at BIGINT NULL,
    PRIMARY KEY (round_id, turn_no),
    KEY idx_ord_turns_due (status, deadline),
    CONSTRAINT fk_ord_turns_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A unit's order for a turn: one row per unit per turn, replaced in place. `place` is a move's target, or the place a support holds
-- or moves into; `from_place` is only for a support of a move (where the supported unit starts); `retreat` is a JSON list of places.
CREATE TABLE IF NOT EXISTS ord_orders (
    round_id INT UNSIGNED NOT NULL,
    turn_no INT UNSIGNED NOT NULL,
    unit_id INT UNSIGNED NOT NULL,
    side_id INT UNSIGNED NOT NULL,
    type VARCHAR(32) NOT NULL,
    place VARCHAR(32) NULL,
    from_place VARCHAR(32) NULL,
    retreat TEXT NULL,
    extra TEXT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (round_id, turn_no, unit_id),
    KEY idx_ord_orders_side (round_id, turn_no, side_id),
    CONSTRAINT fk_ord_orders_turn FOREIGN KEY (round_id, turn_no) REFERENCES ord_turns (round_id, turn_no) ON DELETE CASCADE,
    CONSTRAINT fk_ord_orders_unit FOREIGN KEY (unit_id) REFERENCES ord_units (unit_id) ON DELETE CASCADE,
    CONSTRAINT fk_ord_orders_side FOREIGN KEY (side_id) REFERENCES ord_sides (side_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What happened to each unit in a settled turn: where it started and ended (null when destroyed), the order as applied after
-- normalising (JSON), the outcome and its detail. The source for reports and replays.
CREATE TABLE IF NOT EXISTS ord_results (
    round_id INT UNSIGNED NOT NULL,
    turn_no INT UNSIGNED NOT NULL,
    unit_id INT UNSIGNED NOT NULL,
    start_place VARCHAR(32) NOT NULL,
    end_place VARCHAR(32) NULL,
    applied TEXT NOT NULL,
    outcome VARCHAR(32) NOT NULL,
    detail TEXT NULL,
    PRIMARY KEY (round_id, turn_no, unit_id),
    CONSTRAINT fk_ord_results_turn FOREIGN KEY (round_id, turn_no) REFERENCES ord_turns (round_id, turn_no) ON DELETE CASCADE,
    CONSTRAINT fk_ord_results_unit FOREIGN KEY (unit_id) REFERENCES ord_units (unit_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The record of what happened, from which each side's report is cut: a move, a bounce, a standoff, a dislodgement, a retreat, a
-- destruction, a cut support or a void one, with the places it touched and the sides (a JSON list of ids) it involved.
CREATE TABLE IF NOT EXISTS ord_events (
    event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    turn_no INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    place_a VARCHAR(32) NULL,
    place_b VARCHAR(32) NULL,
    actors TEXT NOT NULL,
    detail TEXT NULL,
    KEY idx_ord_events_turn (round_id, turn_no, event_id),
    CONSTRAINT fk_ord_events_turn FOREIGN KEY (round_id, turn_no) REFERENCES ord_turns (round_id, turn_no) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A side's report of a settled turn, built once at settlement under the side's fog and stored as JSON, so a later change to the
-- fog rules does not rewrite history.
CREATE TABLE IF NOT EXISTS ord_reports (
    side_id INT UNSIGNED NOT NULL,
    turn_no INT UNSIGNED NOT NULL,
    round_id INT UNSIGNED NOT NULL,
    body MEDIUMTEXT NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (side_id, turn_no),
    KEY idx_ord_reports_round (round_id, turn_no),
    CONSTRAINT fk_ord_reports_side FOREIGN KEY (side_id) REFERENCES ord_sides (side_id) ON DELETE CASCADE,
    CONSTRAINT fk_ord_reports_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who holds a place, for a ruleset that gives places an owner; kept by its `settle` hook.
CREATE TABLE IF NOT EXISTS ord_control (
    round_id INT UNSIGNED NOT NULL,
    place_key VARCHAR(32) NOT NULL,
    side_id INT UNSIGNED NULL,
    since_turn INT UNSIGNED NOT NULL,
    PRIMARY KEY (round_id, place_key),
    KEY idx_ord_control_side (side_id),
    CONSTRAINT fk_ord_control_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_ord_control_side FOREIGN KEY (side_id) REFERENCES ord_sides (side_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

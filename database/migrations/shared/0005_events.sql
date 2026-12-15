-- Shared feature `events` (docs/ENGINE_PLAN.md, 0.4.0 part 4): round-wide random events, for every family. A game year's
-- events are drawn once, each with the round day it is due; the daily task strikes the ones due, once. Rows go with
-- their round.

-- One drawn event: the game year (1 on the round's first year) and slot (1 up to `per_year`) it was drawn for, the
-- event's key, the round day it is due (UTC days, or in-game days in a calendar game) and, once it has struck, when and how
-- many owners it hit. The primary key makes the draw and the strike safe to run again.
CREATE TABLE IF NOT EXISTS round_events (
    round_id INT UNSIGNED NOT NULL,
    year INT UNSIGNED NOT NULL,
    slot SMALLINT UNSIGNED NOT NULL,
    event_key VARCHAR(32) NOT NULL,
    due_day INT UNSIGNED NOT NULL,
    struck_at BIGINT NULL,
    hit INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (round_id, year, slot),
    KEY idx_round_events_due (round_id, struck_at, due_day),
    CONSTRAINT fk_round_events_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

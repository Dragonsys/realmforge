-- Traders family (docs/TRADERS_PLAN.md#data-model), phase 2 part 2: the captain's ship and what it has explored. Needs the core tables (rounds,
-- users) and 0001_sectors.sql. Everything belongs to a round and is cleared with it (the family's round purge); the foreign keys cascade as
-- well, so deleting a round row leaves nothing behind. Times are Unix seconds (BIGINT).

-- One ship for each player in a round (the captain's ship: its class, cargo and upgrades come with phase 3). `sector_no` is where it stands.
-- `turns` is what the ship holds, as of `turns_at`: the turns owed since then are paid whenever the ship is next seen (Traders\Turns), so
-- nothing has to run on a clock. `turn_multiplier` is what a jump costs in turns (1.00 is one turn a jump; phase 3's classes set it) and
-- `turn_frac` the hundredths of a turn the ship owes already, so a half-turn a jump costs one turn for every two jumps. `score` is the
-- number of sectors the ship has explored, which is what the rankings order by for now; `turns_used` is what it has spent in all.
-- `turns_warned` is 1 once the reminder has been sent for a full ship, until the ship spends turns again.
CREATE TABLE IF NOT EXISTS tr_ships (
    ship_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    round_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(32) NOT NULL,
    sector_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    turns INT UNSIGNED NOT NULL DEFAULT 0,
    turns_at BIGINT NOT NULL,
    turn_multiplier DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 1.00,
    turn_frac TINYINT UNSIGNED NOT NULL DEFAULT 0,
    turns_used BIGINT UNSIGNED NOT NULL DEFAULT 0,
    score INT UNSIGNED NOT NULL DEFAULT 0,
    turns_warned TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    acted_at BIGINT NOT NULL,
    PRIMARY KEY (ship_id),
    UNIQUE KEY uq_tr_ships_player (round_id, user_id),
    UNIQUE KEY uq_tr_ships_name (round_id, name),
    KEY idx_tr_ships_sector (round_id, sector_no),
    KEY idx_tr_ships_score (round_id, score),
    CONSTRAINT fk_tr_ships_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_tr_ships_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The explored-sector record: one row for each sector a ship has visited (a jump, a flight, or a scan of the sector it stands in) or seen
-- from afar (a long-range scan), with when it first and last saw it. `visited` is 1 for a sector the ship has been to.
CREATE TABLE IF NOT EXISTS tr_explored (
    ship_id INT UNSIGNED NOT NULL,
    sector_no SMALLINT UNSIGNED NOT NULL,
    first_seen BIGINT NOT NULL,
    last_seen BIGINT NOT NULL,
    visited TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (ship_id, sector_no),
    CONSTRAINT fk_tr_explored_ship FOREIGN KEY (ship_id) REFERENCES tr_ships (ship_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

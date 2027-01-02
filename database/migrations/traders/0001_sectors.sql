-- Traders family (docs/TRADERS_PLAN.md#data-model), phase 2 part 1: what the family knows about a sector of the round's universe beyond
-- the core's map. The sectors themselves (their numbers, positions and warp links) are places of the core's graph map (maps, map_places
-- and map_links, database/migrations/core/0013_maps.sql), so there is no second store of them; a sector's place key is its number.
-- Needs the core tables (rounds). Everything belongs to a round and is cleared with it (the family's round purge); the foreign key to
-- the round cascades as well, so deleting a round row leaves nothing behind. Times are Unix seconds (BIGINT).

-- One row for each sector of a round. `zone` is where the sector stands under the law (open, concord, free_port or conflict, see
-- src/Traders/Zone.php); the core's map carries the same word as the terrain of the place, which is what the galaxy map draws. Ports,
-- starbases, black markets and the sector's name and marker come with the phases that build them, as columns or tables of their own.
CREATE TABLE IF NOT EXISTS tr_sectors (
    round_id INT UNSIGNED NOT NULL,
    sector_no SMALLINT UNSIGNED NOT NULL,
    zone VARCHAR(16) NOT NULL DEFAULT 'open',
    PRIMARY KEY (round_id, sector_no),
    KEY idx_tr_sectors_zone (round_id, zone),
    CONSTRAINT fk_tr_sectors_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

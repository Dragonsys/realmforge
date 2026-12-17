-- Core: the map of a round (docs/CORE_SPEC.md#the-map). Places, the links between them and what stands on them, for any game
-- family: the core stores places and occupants, never empires (an occupant is a kind, such as `empire`, and the family's
-- own id for it). Everything is per round. The round's map row owns the rest, so deleting it clears the lot; the core does
-- that when the round ends (MapStore::purgeRound) and whenever the admin regenerates the map.

CREATE TABLE IF NOT EXISTS maps (
    round_id INT UNSIGNED NOT NULL,
    kind VARCHAR(8) NOT NULL,
    width SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    height SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    neighbours TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (round_id),
    CONSTRAINT fk_maps_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A place: a cell of a grid or hex map (x and y are the column and row, or the axial q and r) or a named place of a graph
-- (x and y are where it is drawn). `seq` is its number in the order it was made, 1 up.
CREATE TABLE IF NOT EXISTS map_places (
    round_id INT UNSIGNED NOT NULL,
    place_key VARCHAR(32) NOT NULL,
    seq SMALLINT UNSIGNED NOT NULL,
    x INT NOT NULL,
    y INT NOT NULL,
    terrain VARCHAR(32) NOT NULL,
    PRIMARY KEY (round_id, place_key),
    UNIQUE KEY uq_map_places_seq (round_id, seq),
    KEY idx_map_places_xy (round_id, x, y),
    CONSTRAINT fk_map_places_map FOREIGN KEY (round_id) REFERENCES maps (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The links of a graph map, each stored in both directions. A grid or hex map has none: its neighbours come from x and y.
CREATE TABLE IF NOT EXISTS map_links (
    round_id INT UNSIGNED NOT NULL,
    place_a VARCHAR(32) NOT NULL,
    place_b VARCHAR(32) NOT NULL,
    weight SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (round_id, place_a, place_b),
    KEY idx_map_links_b (round_id, place_b),
    CONSTRAINT fk_map_links_a FOREIGN KEY (round_id, place_a) REFERENCES map_places (round_id, place_key) ON DELETE CASCADE,
    CONSTRAINT fk_map_links_b FOREIGN KEY (round_id, place_b) REFERENCES map_places (round_id, place_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What stands on a place: a kind (`empire`, `camp` or `item`) and the family's id for it. An `item` may have an owner (a
-- holding): owner_kind and owner_ref name it. One row per thing, so it stands in one place only.
CREATE TABLE IF NOT EXISTS map_occupants (
    round_id INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    ref_id INT UNSIGNED NOT NULL,
    place_key VARCHAR(32) NOT NULL,
    owner_kind VARCHAR(16) NULL,
    owner_ref INT UNSIGNED NULL,
    placed_at BIGINT NOT NULL,
    PRIMARY KEY (round_id, kind, ref_id),
    KEY idx_map_occupants_place (round_id, place_key),
    CONSTRAINT fk_map_occupants_place FOREIGN KEY (round_id, place_key) REFERENCES map_places (round_id, place_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

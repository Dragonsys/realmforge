-- Core: the places a viewer has seen (docs/CORE_SPEC.md#the-map), for the map rule `fog.mode: explored`. A place that has been within
-- a viewer's sight stays known to it, with its terrain but not what stands on it now. Per round and per viewer (a kind such as
-- `empire` and the family's own id), and cleared with the round: the rows go with the place (ON DELETE CASCADE), which goes with
-- the round's map row. Nothing is written for a ruleset without explored fog.

CREATE TABLE IF NOT EXISTS map_seen (
    round_id INT UNSIGNED NOT NULL,
    viewer_kind VARCHAR(16) NOT NULL,
    viewer_ref INT UNSIGNED NOT NULL,
    place_key VARCHAR(32) NOT NULL,
    seen_at BIGINT NOT NULL,
    PRIMARY KEY (round_id, viewer_kind, viewer_ref, place_key),
    KEY idx_map_seen_place (round_id, place_key),
    CONSTRAINT fk_map_seen_place FOREIGN KEY (round_id, place_key) REFERENCES map_places (round_id, place_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

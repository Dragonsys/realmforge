-- Core: two subjects may share a place in a round's final standings (#337). A family that lets subjects tie, as the Orders family does
-- for sides that finish level, stores the same `rank` on each of them, so the key now takes the subject too. Rounds already stored keep
-- their rows: each had a different rank, so nothing there changes.

ALTER TABLE round_results DROP PRIMARY KEY, ADD PRIMARY KEY (round_id, `rank`, subject_id);

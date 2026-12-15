-- Core, engine 0.4.0 part 3: why a round ended and who won it. A player's action (or a daily item, or a fall that
-- leaves too few) closes the round at once by setting ends_at to now together with these two columns; the first end
-- wins, and RoundService::end() reads them for the standings, the Hall of Fame winner, the news and the notice.
ALTER TABLE rounds
    ADD COLUMN end_reason VARCHAR(32) NULL AFTER ended_at,
    ADD COLUMN winner_id INT UNSIGNED NULL AFTER end_reason;

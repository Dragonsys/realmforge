-- Engine 0.4.0 part 1: the day each empire was last refilled for by a daily clock (pace.clock).
-- It makes a refill happen once a day however often the task runs, and catches up one that was missed. Empires that
-- exist already start on today's UTC day, so switching a clock on gives them no extra refill.
ALTER TABLE empires ADD COLUMN clock_day INT NOT NULL DEFAULT 0 AFTER nightly_at;
UPDATE empires SET clock_day = FLOOR(UNIX_TIMESTAMP() / 86400) WHERE clock_day = 0;

-- Core: the day's plan of each computer player (docs/CORE_SPEC.md#computer-players), so no two days look alike. 0017 gave a player its usual
-- rhythm (time zone, play_start, play_hours, sessions); each local day the engine rolls a plan from it with the game's dice (never from
-- anything a person can see) and keeps it here, so the scheduler and the worker agree on it and a restart does not change it.
-- Times are Unix seconds. A player without a plan (NULL) gets one at its next wake.
ALTER TABLE computer_players
    -- the local date the plan is for (YYYYMMDD in the player's time zone)
    ADD COLUMN plan_date INT UNSIGNED NULL,
    -- the day's play window: when it opens and when it closes
    ADD COLUMN plan_start BIGINT NULL,
    ADD COLUMN plan_end BIGINT NULL,
    -- how many sessions the window may hold, and how many have been played in it
    ADD COLUMN plan_sessions TINYINT UNSIGNED NULL,
    ADD COLUMN plan_done TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- 1: a day off (no session at all)
    ADD COLUMN plan_off TINYINT(1) NOT NULL DEFAULT 0,
    -- one extra session outside the window, or NULL
    ADD COLUMN plan_extra BIGINT NULL;

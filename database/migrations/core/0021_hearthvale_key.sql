-- Core: the Empire demo's ruleset key is now `hearthvale`, where it was `demo` (#318).
-- The game was always called Hearthvale, and its folder and key now say so. Two stored values name the key: the ruleset the
-- admin switched to (the settings table keeps it as JSON text) and the ruleset of every round, so a Hall of Fame row still
-- finds the game's name. The old key keeps working where nothing can be migrated (Rulesets::canonical()), and these
-- statements change nothing on a server that never ran the demo. Hearthvale has no tables or migrations of its own to rename.

UPDATE settings SET value = '"hearthvale"' WHERE name = 'game.ruleset' AND value = '"demo"';

UPDATE rounds SET ruleset = 'hearthvale' WHERE ruleset = 'demo';

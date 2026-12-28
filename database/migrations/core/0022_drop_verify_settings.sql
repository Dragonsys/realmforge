-- Core: the engine no longer keeps lists of tested rulesets and modules (#327), so the two settings that switched the check on
-- and off, rulesets.verify and modules.verify, are gone. An admin may have saved either one in the Settings page; those rows
-- mean nothing now, and the Settings page would otherwise carry them as stored values nothing can edit. Deleting rows that are
-- not there changes nothing, so a server that never saved them, or a second run, is left as it was.

DELETE FROM settings WHERE name IN ('rulesets.verify', 'modules.verify');

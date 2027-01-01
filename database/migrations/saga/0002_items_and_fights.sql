-- Saga family (docs/SAGA_PLAN.md#shared-data-model), phase 3: what a character owns and wears, and the log of its fights.
-- Needs 0001 (saga_characters). Like the tables of 0001 they belong to a round and are cleared with it: the foreign keys cascade from the
-- character, and a character goes with its round.

-- What a character owns. One row for each item it carries (`slot` empty) and one for each item it wears (`slot` is where), so an item can
-- be worn and also carried, and a worn item is never more than one. The pack is counted by the ruleset's `item_types` (how many of one item,
-- how many of a kind), and what an item gives while worn comes from the ruleset's `items`, so the table holds only keys and counts.
CREATE TABLE IF NOT EXISTS saga_inventory (
    character_id INT UNSIGNED NOT NULL,
    item VARCHAR(32) NOT NULL,
    slot VARCHAR(32) NOT NULL DEFAULT '',
    quantity INT UNSIGNED NOT NULL,
    PRIMARY KEY (character_id, item, slot),
    KEY idx_saga_inventory_slot (character_id, slot),
    CONSTRAINT fk_saga_inventory_character FOREIGN KEY (character_id) REFERENCES saga_characters (character_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A fight, from its first blow to its end: against a monster of the ruleset (`kind` monster; `foe` is the monster's key) or against another
-- character's saved stats (`kind` duel; `foe` is its name as it was and `foe_character_id` is who it was). A fight that is not over has
-- `status` active and the foe's hit points as they stand, which is all a page needs to take it up again (the fighter's own hit points and
-- buffs are on its character). `log` is every blow, in order, as JSON, and `outcome` what the end paid or cost, as JSON. `open` is 1 while a
-- fight is on and NULL after, which the unique key turns into the rule that a character is in one fight at a time.
CREATE TABLE IF NOT EXISTS saga_fights (
    fight_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    kind VARCHAR(12) NOT NULL,
    character_id INT UNSIGNED NOT NULL,
    foe_character_id INT UNSIGNED NULL,
    foe VARCHAR(64) NOT NULL,
    foe_level SMALLINT UNSIGNED NOT NULL,
    place VARCHAR(32) NULL,
    status VARCHAR(12) NOT NULL,
    open TINYINT NULL,
    rounds SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    hp_start INT NOT NULL,
    foe_hp INT NOT NULL,
    foe_max_hp INT NOT NULL,
    log TEXT NOT NULL,
    outcome TEXT NOT NULL,
    started_at BIGINT NOT NULL,
    ended_at BIGINT NULL,
    UNIQUE KEY uq_saga_fights_open (character_id, open),
    KEY idx_saga_fights_character (character_id, fight_id),
    KEY idx_saga_fights_foe (foe_character_id, kind, ended_at),
    KEY idx_saga_fights_round (round_id),
    CONSTRAINT fk_saga_fights_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_saga_fights_character FOREIGN KEY (character_id) REFERENCES saga_characters (character_id) ON DELETE CASCADE,
    CONSTRAINT fk_saga_fights_foe FOREIGN KEY (foe_character_id) REFERENCES saga_characters (character_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

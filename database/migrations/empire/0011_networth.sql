-- Engine 0.3.0 part 1: each empire's net worth, ranked like score, and the ruleset's ranking columns as saved.
ALTER TABLE empires ADD COLUMN networth BIGINT NOT NULL DEFAULT 0 AFTER score;
-- JSON: column key => number, worked out when the empire is saved
ALTER TABLE empires ADD COLUMN ranking_columns TEXT NULL AFTER networth;
ALTER TABLE empires ADD INDEX idx_empires_networth (round_id, networth);

-- Engine 0.3.0 part 2: each job's average worker skill, and the buildings under way (a JSON list per empire).
ALTER TABLE empire_workers ADD COLUMN skill DOUBLE NULL AFTER amount;
ALTER TABLE empires ADD COLUMN construction TEXT NULL AFTER ranking_columns;

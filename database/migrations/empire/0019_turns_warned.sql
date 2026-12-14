-- Engine 0.3.0 part 8 batch 1: whether an empire's player was already reminded that its stored turns are nearly
-- full; cleared once its turns drop below the warning mark again.
ALTER TABLE empires ADD COLUMN turns_warned TINYINT(1) NOT NULL DEFAULT 0 AFTER turns;

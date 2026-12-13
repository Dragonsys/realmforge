-- Engine 0.3.0 part 5 batch 3: the terms a proposer set for a treaty of a type with `custom` bounds (JSON: defend,
-- covert, tribute and binding_hours); NULL for a treaty on its type's own terms.
ALTER TABLE treaties ADD COLUMN terms TEXT NULL AFTER status;

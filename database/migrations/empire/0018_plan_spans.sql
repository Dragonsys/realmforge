-- Engine 0.3.0 part 6 batch 3: a plan may fill several slots in a row (an action, attack or op with `days`, or a
-- management step that costs turns). The plan sits in its last slot; each earlier slot it fills points to it through
-- main_day and main_slot. Plan keys for management steps (build:<building>, train:<unit>, treaty:<type>) are longer.
ALTER TABLE empire_plans
    MODIFY action_key VARCHAR(48) NOT NULL,
    ADD COLUMN main_day INT NULL AFTER params,
    ADD COLUMN main_slot TINYINT UNSIGNED NULL AFTER main_day;

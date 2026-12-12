-- Engine 0.2.0 part 3: an empire may leave its new-empire protection early (combat.leave_protection).
ALTER TABLE empires ADD COLUMN protection_ended_at BIGINT NULL AFTER nightly_at;

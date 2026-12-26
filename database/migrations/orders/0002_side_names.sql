-- Orders family, phase 2 (docs/ORDERS_PLAN.md): two sides of a round may not share a name. Joining checks it under the round's row
-- lock; the key is the guard behind that check, and what the rankings and the news rely on to tell sides apart.
ALTER TABLE ord_sides ADD UNIQUE KEY uq_ord_sides_name (round_id, name);

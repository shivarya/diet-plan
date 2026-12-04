-- Migration 008 — choose every meal, and make any meal low-carb.
--
-- Breakfast, lunch and dinner used to be always on (only brunch and the evening
-- snack were opt-in), so a "brunch + light dinner" week was impossible. Each of
-- the five slots now has its own include_* switch (the three new ones default on,
-- so existing users see no change). low_carb_meals lists the slots the user wants
-- low-carb and high-protein, e.g. ["dinner"]: PlanEngine picks those from
-- is_low_carb && is_high_protein dishes (relaxing if a strict day runs dry) and
-- never gives them a roti/rice side. NULL means none.
--
-- Run: mysql -u <user> -p <db> < database/migrations/008_meal_slots.sql

ALTER TABLE dietary_preferences
  ADD COLUMN include_breakfast TINYINT(1) NOT NULL DEFAULT 1 AFTER kid_age,
  ADD COLUMN include_lunch     TINYINT(1) NOT NULL DEFAULT 1 AFTER include_brunch,
  ADD COLUMN include_dinner    TINYINT(1) NOT NULL DEFAULT 1 AFTER include_lunch,
  ADD COLUMN low_carb_meals    JSON NULL AFTER nutrition_gate_enabled;

<?php
/**
 * Dietary-preference helpers shared by the preference controller and PlanEngine.
 *
 * day_rules is keyed by weekday name; each value is { diet, egg, onion, garlic }:
 *   - meat/fish is allowed only when diet is 'nonveg'
 *   - egg / onion / garlic are independent toggles: 1 = allowed, 0 = excluded
 *   - diet is also the legacy 3-level label (veg | egg = veg + egg | nonveg), emitted
 *     from the flags so older clients still read it; egg is the source of truth
 * Defaults encode a vegetarian standing diet:
 *   - egg excluded on Tuesday / Thursday / Saturday
 *   - onion & garlic excluded on Thursday
 * Everything else allows egg, and every value is editable per day.
 */

const WEEKDAY_KEYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
const DIET_LEVELS = ['veg', 'egg', 'nonveg'];
/** Meal slots in render/selection order (PlanEngine::SLOT_ORDER). */
const MEAL_SLOTS = ['breakfast', 'brunch', 'lunch', 'dinner', 'snack'];

/** Map day_of_week index (0=Mon .. 6=Sun) to its weekday key. */
function weekdayKey(int $dow): string
{
  return WEEKDAY_KEYS[$dow % 7];
}

/** Build one day's rule from meat/egg/onion/garlic flags (diet is the derived legacy label). */
function dayRule(bool $meat, bool $egg, int $onion = 1, int $garlic = 1): array
{
  return [
    'diet'   => $meat ? 'nonveg' : ($egg ? 'egg' : 'veg'),
    'egg'    => $egg ? 1 : 0,
    'onion'  => $onion,
    'garlic' => $garlic,
  ];
}

/** May this day's dishes contain meat or fish? */
function ruleAllowsMeat(array $rules): bool
{
  return ($rules['diet'] ?? 'veg') === 'nonveg';
}

/** May this day's dishes contain egg? */
function ruleAllowsEgg(array $rules): bool
{
  return !empty($rules['egg']);
}

/** The default per-day rule set (vegetarian standing diet). */
function defaultDayRules(): array
{
  return [
    'monday'    => dayRule(false, true),
    'tuesday'   => dayRule(false, false),
    'wednesday' => dayRule(false, true),
    'thursday'  => dayRule(false, false, 0, 0),
    'friday'    => dayRule(false, true),
    'saturday'  => dayRule(false, false),
    'sunday'    => dayRule(false, true),
  ];
}

/** Coerce arbitrary input into a complete, valid day_rules array. */
function normalizeDayRules($input): array
{
  $defaults = defaultDayRules();
  if (!is_array($input)) {
    return $defaults;
  }
  $out = [];
  foreach (WEEKDAY_KEYS as $day) {
    $src = is_array($input[$day] ?? null) ? $input[$day] : [];
    $base = $defaults[$day];

    // Meat follows diet; egg is its own flag, else implied by a legacy diet level
    // (old clients send 'egg'/'nonveg' for an egg-allowed day). A rule with only an
    // egg flag (pre-diet clients) is vegetarian.
    $diet = isset($src['diet']) && in_array($src['diet'], DIET_LEVELS, true) ? $src['diet'] : null;
    if ($diet !== null) {
      $meat = $diet === 'nonveg';
      $egg = isset($src['egg']) ? (bool)$src['egg'] : $diet !== 'veg';
    } elseif (isset($src['egg'])) {
      $meat = false;
      $egg = (bool)$src['egg'];
    } else {
      $meat = ruleAllowsMeat($base);
      $egg = ruleAllowsEgg($base);
    }

    $onion  = isset($src['onion'])  ? (int)!!$src['onion']  : $base['onion'];
    $garlic = isset($src['garlic']) ? (int)!!$src['garlic'] : $base['garlic'];
    $out[$day] = dayRule($meat, $egg, $onion, $garlic);
  }
  return $out;
}

/**
 * Coerce input into the list of low-carb meal slots: known slot keys only, each
 * once, in MEAL_SLOTS order. Accepts an array or its JSON string (the DB column).
 */
function normalizeLowCarbMeals($input): array
{
  if (is_string($input)) {
    $input = json_decode($input, true);
  }
  if (!is_array($input)) {
    return [];
  }
  $wanted = array_map(fn($s) => strtolower((string)$s), array_values($input));
  return array_values(array_filter(MEAL_SLOTS, fn($slot) => in_array($slot, $wanted, true)));
}

/**
 * Load a user's preferences, creating a default row if none exists.
 * Returns a normalized associative array with decoded day_rules.
 */
function loadOrCreatePreferences($db, int $userId): array
{
  $row = $db->fetchOne("SELECT * FROM dietary_preferences WHERE user_id = ?", [$userId]);

  if (!$row) {
    $defaults = defaultDayRules();
    $db->insert(
      "INSERT INTO dietary_preferences (user_id, day_rules) VALUES (?, ?)",
      [$userId, json_encode($defaults)]
    );
    $row = $db->fetchOne("SELECT * FROM dietary_preferences WHERE user_id = ?", [$userId]);
  }

  $row['day_rules'] = normalizeDayRules(json_decode($row['day_rules'] ?? 'null', true));
  $row['low_carb_meals'] = normalizeLowCarbMeals($row['low_carb_meals'] ?? null);
  // Cast numeric columns for clean JSON output.
  foreach (['daily_calorie_target', 'protein_floor_g', 'carb_ceiling_g', 'calcium_target_mg', 'has_kid', 'kid_age',
    'include_breakfast', 'include_brunch', 'include_lunch', 'include_dinner', 'include_evening_snack',
    'include_accompaniment', 'dal_per_week', 'nutrition_gate_enabled'] as $k) {
    if (isset($row[$k]) && $row[$k] !== null) {
      $row[$k] = (int)$row[$k];
    }
  }
  return $row;
}

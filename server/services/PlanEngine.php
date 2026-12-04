<?php

require_once __DIR__ . '/../utils/preferences.php';
require_once __DIR__ . '/../utils/recipes.php';

/**
 * PlanEngine — rule-based weekly meal planner + single-slot shuffle.
 *
 * Selection is soft-scored (not hard-filtered) so a small recipe pool never runs
 * dry: per-day meat/egg/onion/garlic rules are applied as a hard filter, then the
 * remaining recipes are ranked by a weight-loss-friendly score (protein, calcium,
 * low-carb, vitamins, weight-loss tag) with penalties for repeating within the
 * week and for blowing the daily carb budget. A little jitter keeps regenerated
 * plans and shuffles varied.
 */
class PlanEngine
{
  private $db;
  private array $byMealType = ['breakfast' => [], 'brunch' => [], 'lunch' => [], 'dinner' => [], 'snack' => []];
  /** Bread/rice accompaniments — meal-type-agnostic, chosen as meal sides. */
  private array $accompanimentPool = [];
  private array $kidPool = [];
  private array $recipeById = [];
  /** recipe_id => penalty for appearing in the user's recent plans (cross-week variety). */
  private array $recentPenalty = [];
  /** When false, scoreRecipe() skips all nutrient-based bonuses/penalties (user opt-out). */
  private bool $nutritionGateEnabled = true;
  /** Slot render/selection order; which slots are active depends on preferences. */
  private const SLOT_ORDER = MEAL_SLOTS;
  /** The plan when every meal is switched off (an empty week is never what the user meant). */
  private const DEFAULT_SLOTS = ['breakfast', 'lunch', 'dinner'];
  /**
   * Recipe meal types a slot picks from. Brunch is a late breakfast or an early lunch, and
   * the catalogue tags only a handful of dishes as brunch, so it draws on both.
   */
  private const SLOT_SOURCES = ['breakfast' => ['breakfast'], 'brunch' => ['brunch', 'breakfast', 'lunch'],
    'lunch' => ['lunch'], 'dinner' => ['dinner'], 'snack' => ['snack']];
  /** Name/ingredient keywords that mark a dish as a dal/legume ("dal on the plate"). */
  private const DAL_KEYWORDS = ['dal', 'daal', 'dhal', 'sambar', 'kadhi', 'khichdi',
    'rajma', 'chana', 'chole', 'chickpea', 'lentil', 'masoor', 'moong', 'toor', 'urad'];

  /** A slot remembers this many recipes it was shuffled away from; none comes back until they run out. */
  public const SHUFFLE_HISTORY = 30;
  /** A shuffle avoids look-alikes of the current dish and the last few it replaced (current + 4). */
  private const SIMILAR_WINDOW = 5;
  /** A shuffle picks at random among this many best-scored candidates. */
  private const SHUFFLE_TOP_K = 24;
  /** Name words that don't tell dishes apart: "Easy Jain Palak Paneer Recipe" is Palak Paneer. */
  private const NAME_FILLER = ['recipe', 'style', 'easy', 'quick', 'instant', 'healthy', 'homemade', 'home', 'made',
    'high', 'protein', 'low', 'carb', 'calorie', 'with', 'and', 'the', 'of', 'an', 'in', 'ki', 'ka', 'ke', 'wala',
    'wali', 'special', 'tasty', 'simple', 'best', 'perfect', 'restaurant', 'dhaba', 'street', 'no', 'onion', 'garlic',
    'jain', 'without', 'veg', 'vegetable', 'mix', 'mixed'];
  /** Spellings of the same dish word (applied after a plural "s" is dropped). */
  private const NAME_SYNONYMS = ['spinach' => 'palak', 'omelet' => 'omelette', 'omlet' => 'omelette',
    'cheela' => 'chilla', 'chila' => 'chilla', 'daal' => 'dal', 'dhal' => 'dal', 'dhaal' => 'dal', 'lentil' => 'dal',
    'chapati' => 'roti', 'chapathi' => 'roti', 'curd' => 'dahi', 'yogurt' => 'dahi', 'yoghurt' => 'dahi',
    'chickpea' => 'chana', 'chole' => 'chana', 'chhole' => 'chana', 'chane' => 'chana', 'channa' => 'chana',
    'potato' => 'aloo', 'cauliflower' => 'gobi', 'gobhi' => 'gobi', 'kebab' => 'kabab', 'sabji' => 'sabzi',
    'subzi' => 'sabzi', 'subji' => 'sabzi'];
  /** Main ingredients: a shuffle never follows a dish with another of the same one (paneer after paneer). */
  private const KEY_INGREDIENTS = ['paneer', 'tofu', 'soya', 'chana', 'rajma', 'dal', 'moong', 'masoor', 'urad',
    'egg', 'omelette', 'mushroom', 'palak', 'aloo', 'gobi', 'chicken', 'fish', 'mutton', 'prawn', 'oats', 'besan',
    'cheese', 'corn', 'quinoa', 'chaap'];
  /** recipe id => its name words, filled as shuffles need them. */
  private array $nameWords = [];
  /**
   * Each meal's share of the day's carb and calorie targets, among the meals still to
   * plan that day (mealBudget). A low-carb meal needs little of the carb budget, so it
   * counts LOW_CARB_WEIGHT there and the other meals get the rest.
   */
  private const SLOT_WEIGHT = ['breakfast' => 3, 'brunch' => 4, 'lunch' => 4, 'dinner' => 3, 'snack' => 1];
  private const LOW_CARB_WEIGHT = 1;
  /** Score lost per gram of carbs / kcal over the meal's budget. */
  private const CARB_PENALTY = 1.0;
  private const CALORIE_PENALTY = 0.12;
  /** "slot:rules json" => the best low-carb tier that slot has under those rules (lowCarbTier). */
  private array $tierCache = [];

  /** Score jitter source; defaults to mt_rand(0..500)/100. Injectable for golden tests. */
  private $jitter;

  /**
   * @param mixed         $db         Database wrapper (may be null when $recipeRows is given).
   * @param array|null    $recipeRows Pre-loaded recipe rows instead of `SELECT * FROM recipes`
   *                                  (scripts/engine-golden.php — the Android app's guest-mode
   *                                  engine is a Kotlin twin of this class, kept in parity by those goldens).
   * @param callable|null $jitter     fn(): float added to every score; null = random 0..5.
   */
  public function __construct($db, ?array $recipeRows = null, ?callable $jitter = null)
  {
    $this->db = $db;
    $this->jitter = $jitter ?? fn() => mt_rand(0, 500) / 100.0;
    $this->loadRecipes($recipeRows ?? $this->db->fetchAll("SELECT * FROM recipes"));
  }

  private function loadRecipes(array $rows): void
  {
    foreach ($rows as $r) {
      // Normalize flags/nutrition to ints for scoring; keep raw row for output.
      foreach (['calories', 'protein_g', 'carbs_g', 'fat_g', 'fiber_g', 'calcium_mg',
        'vitamin_score', 'contains_egg', 'contains_onion', 'contains_garlic',
        'is_kid_friendly', 'is_high_protein', 'is_low_carb', 'is_weight_loss'] as $c) {
        $r[$c] = (int)$r[$c];
      }
      $r['id'] = (int)$r['id'];
      $r['is_dal'] = self::isDalRecipe($r) ? 1 : 0;
      $this->recipeById[$r['id']] = $r;

      // Breads/rice are accompaniments — never picked as a main or kid add-on.
      if (in_array($r['dish_category'] ?? 'main', ['bread', 'rice'], true)) {
        $this->accompanimentPool[] = $r;
        continue;
      }
      foreach (self::SLOT_SOURCES as $slot => $types) {
        if (in_array($r['meal_type'], $types, true)) {
          $this->byMealType[$slot][] = $r;
        }
      }
      if ($r['is_kid_friendly'] === 1) {
        $this->kidPool[] = $r;
      }
    }
  }

  /**
   * Seed cross-week variety: penalise recipes used in the user's recent plans so
   * the catalogue actually rotates over a month instead of repeating the same
   * top-scored dishes every week. More-recent plans penalise more heavily, so old
   * favourites gradually cycle back in. Soft (vs. the hard within-week penalty) so
   * a small eligible pool never runs dry.
   */
  private function loadRecentUsage(int $userId, int $plans = 4): void
  {
    $this->recentPenalty = [];
    $planRows = $this->db->fetchAll(
      "SELECT id FROM meal_plans WHERE user_id = ?
        ORDER BY week_start_date DESC, id DESC LIMIT " . (int)$plans,
      [$userId]
    );
    if (empty($planRows)) {
      return;
    }

    $rank = [];                 // plan_id => weight (most recent = highest)
    $ids = [];
    $weight = count($planRows);
    foreach ($planRows as $pr) {
      $rank[(int)$pr['id']] = $weight--;
      $ids[] = (int)$pr['id'];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $items = $this->db->fetchAll(
      "SELECT meal_plan_id, recipe_id FROM meal_plan_items WHERE meal_plan_id IN ($placeholders)",
      $ids
    );
    foreach ($items as $it) {
      $rid = (int)$it['recipe_id'];
      $penalty = ($rank[(int)$it['meal_plan_id']] ?? 1) * 16; // ~16..64 over four weeks
      if (($this->recentPenalty[$rid] ?? 0) < $penalty) {
        $this->recentPenalty[$rid] = $penalty;
      }
    }
  }

  /** The active meal slots for a user, in render order, based on their toggles (all off = the default three). */
  public function enabledSlots(array $prefs): array
  {
    $on = [
      'breakfast' => (int)($prefs['include_breakfast'] ?? 1) === 1,
      'brunch'    => (int)($prefs['include_brunch'] ?? 0) === 1,
      'lunch'     => (int)($prefs['include_lunch'] ?? 1) === 1,
      'dinner'    => (int)($prefs['include_dinner'] ?? 1) === 1,
      'snack'     => (int)($prefs['include_evening_snack'] ?? 0) === 1,
    ];
    $slots = array_values(array_filter(self::SLOT_ORDER, fn($slot) => $on[$slot]));
    return $slots ?: self::DEFAULT_SLOTS;
  }

  /** Is this slot one the user wants low-carb and high-protein? */
  private function isLowCarbSlot(string $slot, array $prefs): bool
  {
    return in_array($slot, normalizeLowCarbMeals($prefs['low_carb_meals'] ?? []), true);
  }

  /**
   * The slots that get a bread/rice side: lunch and dinner, with brunch standing in for
   * lunch when lunch is off (it's then the midday meal). A low-carb meal never gets one.
   */
  public function accompaniedSlots(array $prefs): array
  {
    if ((int)($prefs['include_accompaniment'] ?? 1) !== 1) {
      return [];
    }
    $slots = $this->enabledSlots($prefs);
    $midday = in_array('lunch', $slots, true) ? 'lunch' : 'brunch';
    return array_values(array_filter($slots, fn($slot) =>
      ($slot === $midday || $slot === 'dinner') && !$this->isLowCarbSlot($slot, $prefs)));
  }

  /** [carbs g, kcal] for "no budget": scoring ignores it (kid add-ons). */
  private const NO_BUDGET = [-1, -1];

  /** The day's [carb limit g, calorie target kcal]; a target of 0 or less means none. */
  private static function dayTargets(array $prefs): array
  {
    $carbs = (int)($prefs['carb_ceiling_g'] ?? 120);
    $kcal = (int)($prefs['daily_calorie_target'] ?? 0);
    return [$carbs > 0 ? $carbs : -1, $kcal > 0 ? $kcal : -1];
  }

  /**
   * This meal's [carbs g, kcal]: its weighted share of what the day has left, among the
   * meals still to plan ($slotsLeft, this one first). Splitting the day this way keeps the
   * first meal from using the whole budget, and lets later meals use what earlier ones
   * didn't. Never below 0, so a day that's already over still penalises every gram.
   */
  private function mealBudget(string $slot, array $slotsLeft, array $left, array $prefs): array
  {
    $carbWeight = fn($s) => $this->isLowCarbSlot($s, $prefs) ? self::LOW_CARB_WEIGHT : self::SLOT_WEIGHT[$s];
    $kcalWeight = fn($s) => self::SLOT_WEIGHT[$s];
    if (!in_array($slot, $slotsLeft, true)) {
      $slotsLeft[] = $slot;
    }
    $share = fn($weight, $total) => $total < 0 ? -1
      : (int)round(max(0.0, $total * ($weight($slot) / array_sum(array_map($weight, $slotsLeft)))));
    return [$share($carbWeight, $left[0]), $share($kcalWeight, $left[1])];
  }

  /** $budget after $r is eaten: never below 0 (that would read as "no budget"), and "no budget" stays none. */
  private static function spend(array $budget, array $r): array
  {
    return [
      $budget[0] < 0 ? -1 : max(0, $budget[0] - (int)$r['carbs_g']),
      $budget[1] < 0 ? -1 : max(0, $budget[1] - (int)$r['calories']),
    ];
  }

  /** The slot the weekly dal target steers: lunch, or brunch when lunch is off; null if neither is on. */
  public function dalSlot(array $prefs): ?string
  {
    $slots = $this->enabledSlots($prefs);
    foreach (['lunch', 'brunch'] as $slot) {
      if (in_array($slot, $slots, true)) {
        return $slot;
      }
    }
    return null;
  }

  /**
   * The mains a slot can pick from on a day: its meal types filtered by the day's rules,
   * and for a low-carb slot only the best low-carb tier that has any dish (lowCarbTier).
   */
  private function slotPool(string $slot, array $rules, array $prefs): array
  {
    $pool = $this->filterByRules($this->byMealType[$slot] ?? [], $rules);
    return $this->isLowCarbSlot($slot, $prefs) ? self::lowCarbTier($pool)[1] : $pool;
  }

  /**
   * [tier, dishes] for a low-carb slot: tier 2 = low-carb and high-protein dishes, 1 =
   * low-carb only, 0 = no low-carb dish fits (the whole pool). Relaxing like this keeps a
   * strict day (no egg, onion or garlic) from running dry.
   */
  private static function lowCarbTier(array $pool): array
  {
    $strict = array_values(array_filter($pool, fn($r) => $r['is_low_carb'] === 1 && $r['is_high_protein'] === 1));
    if ($strict) {
      return [2, $strict];
    }
    $low = array_values(array_filter($pool, fn($r) => $r['is_low_carb'] === 1));
    return $low ? [1, $low] : [0, $pool];
  }

  /** A recipe's own low-carb tier (see lowCarbTier). */
  private static function recipeLowCarbTier(array $r): int
  {
    return $r['is_low_carb'] === 1 ? ($r['is_high_protein'] === 1 ? 2 : 1) : 0;
  }

  /**
   * May this recipe be the main of $slot on day $dow? It must fit the day's rules, be one
   * of the slot's meal types, and for a low-carb slot be in the best tier that day has.
   * Checks AI picks, and stored plans after the settings change.
   */
  public function slotAccepts(int $recipeId, string $slot, int $dow, array $prefs): bool
  {
    $r = $this->recipeById[$recipeId] ?? null;
    $rules = $prefs['day_rules'][weekdayKey($dow)];
    if (!$r || !in_array($r['meal_type'], self::SLOT_SOURCES[$slot] ?? [], true)
      || !$this->recipeSatisfiesRules($recipeId, $rules)) {
      return false;
    }
    return !$this->isLowCarbSlot($slot, $prefs) || $this->meetsLowCarbTier($r, $slot, $dow, $prefs);
  }

  /** Is $r in the best low-carb tier that $slot has under day $dow's rules? */
  private function meetsLowCarbTier(array $r, string $slot, int $dow, array $prefs): bool
  {
    $rules = $prefs['day_rules'][weekdayKey($dow)];
    $key = $slot . ':' . json_encode($rules);
    if (!isset($this->tierCache[$key])) {
      $this->tierCache[$key] = self::lowCarbTier($this->filterByRules($this->byMealType[$slot] ?? [], $rules))[0];
    }
    return self::recipeLowCarbTier($r) >= $this->tierCache[$key];
  }

  /** Is this a dal/legume dish? Matched on name + ingredients (no manual tagging). */
  private static function isDalRecipe(array $r): bool
  {
    $ingredients = $r['ingredients'] ?? '';
    if (is_array($ingredients)) {
      $ingredients = implode(' ', $ingredients);
    }
    $hay = strtolower(($r['name'] ?? '') . ' ' . (string)$ingredients);
    foreach (self::DAL_KEYWORDS as $k) {
      if (strpos($hay, $k) !== false) {
        return true;
      }
    }
    return false;
  }

  /**
   * Does a recipe fit the day's meat and egg rules? The two are independent, so a
   * non-veg day can still exclude egg. food_type and contains_egg are judged
   * independently by the YouTube-import AI extraction and occasionally disagree (a
   * recipe tagged food_type='veg' that still lists egg among its ingredients) --
   * check contains_egg too so that drift can't slip an egg dish past an egg-free day.
   */
  private static function foodTypeAllowed(string $foodType, int $containsEgg, bool $meat, bool $egg): bool
  {
    if ($foodType === 'nonveg' && !$meat) return false;                      // meat/fish needs a nonveg day
    if (($foodType === 'egg' || $containsEgg === 1) && !$egg) return false;  // egg needs an egg-allowed day
    return true;
  }

  /** Apply a day's diet/egg/onion/garlic rules as a hard filter. */
  private function filterByRules(array $pool, array $rules): array
  {
    $meat = ruleAllowsMeat($rules);
    $egg = ruleAllowsEgg($rules);
    return array_values(array_filter($pool, function ($r) use ($rules, $meat, $egg) {
      if (!self::foodTypeAllowed($r['food_type'] ?? 'veg', (int)($r['contains_egg'] ?? 0), $meat, $egg)) return false;
      if (empty($rules['onion']) && $r['contains_onion'] === 1) return false;
      if (empty($rules['garlic']) && $r['contains_garlic'] === 1) return false;
      return true;
    }));
  }

  /**
   * $budget is [carbs g, kcal] this dish may use (a meal's share, or for a side what its
   * main left), or -1 for no limit (kid add-ons).
   */
  private function scoreRecipe(array $r, array $usedIds, array $budget, bool $allowUsed): float
  {
    $score = 0.0;
    if ($this->nutritionGateEnabled) {
      $score += 2.0 * $r['protein_g'] + 0.02 * $r['calcium_mg'] + 4.0 * $r['vitamin_score'];
      if ($r['is_low_carb'] === 1)     $score += 8;
      if ($r['is_weight_loss'] === 1)  $score += 6;
      if ($r['is_high_protein'] === 1) $score += 3;

      // Penalise overshooting the meal's share of the day's carb and calorie targets.
      [$carbs, $kcal] = $budget;
      if ($carbs >= 0 && $r['carbs_g'] > $carbs) {
        $score -= self::CARB_PENALTY * ($r['carbs_g'] - $carbs);
      }
      if ($kcal >= 0 && $r['calories'] > $kcal) {
        $score -= self::CALORIE_PENALTY * ($r['calories'] - $kcal);
      }
    }

    // Variety: strongly avoid repeats within the week.
    if (in_array($r['id'], $usedIds, true)) {
      $score -= $allowUsed ? 50 : 500;
    }

    // Cross-week variety: softly demote dishes from the user's recent plans.
    if (!empty($this->recentPenalty[$r['id']])) {
      $score -= $this->recentPenalty[$r['id']];
    }

    // Jitter (0..5) so regenerations/shuffles vary.
    $score += ($this->jitter)();
    return $score;
  }

  /**
   * Pick the best recipe from $pool. $excludeIds are hard-excluded (e.g. the
   * current dish during a shuffle). Falls back to allowing already-used recipes
   * if the filtered pool is otherwise exhausted.
   */
  private function selectBest(array $pool, array $usedIds, array $budget, array $excludeIds = []): ?array
  {
    $best = null;
    $bestScore = -INF;
    foreach ($pool as $r) {
      if (in_array($r['id'], $excludeIds, true)) continue;
      $score = $this->scoreRecipe($r, $usedIds, $budget, false);
      if ($score > $bestScore) {
        $bestScore = $score;
        $best = $r;
      }
    }
    return $best;
  }

  /**
   * Pick a recipe at random from the top-scoring eligible candidates. Used by
   * shuffle: a strictly-greedy pick oscillates among the 3-4 highest-scored
   * dishes (and the dish just shuffled away, being high-scored, keeps winning
   * back), so repeated shuffles feel stuck. Shortlisting the top-K by score and
   * choosing one at random keeps the weight-loss bias while surfacing real variety.
   */
  private function selectRandomTop(array $pool, array $usedIds, array $budget, array $excludeIds = [], int $k = 12): ?array
  {
    $scored = [];
    foreach ($pool as $r) {
      if (in_array($r['id'], $excludeIds, true)) continue;
      $scored[] = ['r' => $r, 's' => $this->scoreRecipe($r, $usedIds, $budget, false)];
    }
    if (empty($scored)) {
      return null;
    }
    usort($scored, fn($a, $b) => $b['s'] <=> $a['s']);
    $top = array_slice($scored, 0, min($k, count($scored)));
    return $top[mt_rand(0, count($top) - 1)]['r'];
  }

  /**
   * Pick a bread/rice side for a meal, honouring the day's rules and week variety.
   * $budget is what the meal has left after its main. Prefers rice when there is carb
   * room left, otherwise a (lower-carb) roti/bread, and none when there's no room for
   * one at all (a tight weight-loss carb target). Appends the chosen id to $usedIds so
   * the week stays varied.
   */
  private function selectAccompaniment(array $rules, array &$usedIds, array $budget): ?array
  {
    $pool = $this->filterByRules($this->accompanimentPool, $rules);
    if ($this->nutritionGateEnabled && $budget[0] >= 0) {
      // Only a side that fits what the meal has left: on a tight carb target that can be none.
      $pool = array_values(array_filter($pool, fn($r) => $r['carbs_g'] <= $budget[0]));
    }
    if (empty($pool)) {
      return null;
    }
    $wantRice = $budget[0] < 0 || $budget[0] >= 45; // enough budget for a rice portion
    $primary = array_values(array_filter(
      $pool,
      fn($r) => $r['dish_category'] === ($wantRice ? 'rice' : 'bread')
    ));
    $pick = $this->selectBest(!empty($primary) ? $primary : $pool, $usedIds, $budget);
    if (!$pick) {
      $pick = $this->selectBest($pool, $usedIds, $budget);
    }
    if ($pick) {
      $usedIds[] = $pick['id'];
    }
    return $pick;
  }

  /**
   * Generate and persist a weekly plan. Replaces any existing plan for the same
   * (user, weekStart). Returns the assembled plan.
   */
  public function generateWeeklyPlan(int $userId, string $weekStart, string $generatedBy = 'rule'): array
  {
    $this->loadRecentUsage($userId);
    $prefs = loadOrCreatePreferences($this->db, $userId);
    $plan = $this->buildPlanData($prefs);
    return $this->persistPlan($userId, $weekStart, $generatedBy, $plan);
  }

  /** Build (without persisting) the rule-based plan structure of recipe rows. */
  public function buildRulePlanRows(int $userId): array
  {
    $this->loadRecentUsage($userId);
    return $this->buildPlanData(loadOrCreatePreferences($this->db, $userId));
  }

  /**
   * Build a plan for explicit preferences + recent-usage penalties, without touching
   * the DB. Used by scripts/engine-golden.php to pin the Kotlin twin's behaviour.
   */
  public function buildPlanForPreferences(array $prefs, array $recentPenalty = []): array
  {
    $this->recentPenalty = $recentPenalty;
    $prefs['day_rules'] = normalizeDayRules($prefs['day_rules'] ?? null);
    return $this->buildPlanData($prefs);
  }

  /** Core selection loop: returns [dow => ['meals' => [...], 'sides' => [...], 'kid' => recipeRow|null]]. */
  private function buildPlanData(array $prefs): array
  {
    $dayRules = $prefs['day_rules'];
    $hasKid = (int)$prefs['has_kid'] === 1;
    $slots = $this->enabledSlots($prefs);
    $sideSlots = $this->accompaniedSlots($prefs);
    $dalSlot = $this->dalSlot($prefs);
    $this->nutritionGateEnabled = (int)($prefs['nutrition_gate_enabled'] ?? 1) === 1;

    $usedIds = [];        // week-level variety for adult meals
    $usedSideIds = [];    // week-level variety for accompaniments
    $usedKidIds = [];     // week-level variety for kid add-ons
    $plan = [];           // [dow => ['meals' => [...], 'sides' => [...], 'kid' => recipe|null]]

    // Reserve N lunches (brunches when lunch is off) for a dal/legume main, spread
    // across the week, so the user gets dal a predictable number of times. The other
    // days keep dal off that slot, so the total stays at the chosen target.
    $dalPerWeek = max(0, min(7, (int)($prefs['dal_per_week'] ?? 3)));
    $dalDays = [];
    for ($i = 0; $i < $dalPerWeek; $i++) {
      $dalDays[intdiv($i * 7, $dalPerWeek)] = true; // e.g. 3 -> Mon/Wed/Fri
    }

    for ($dow = 0; $dow < 7; $dow++) {
      $rules = $dayRules[weekdayKey($dow)];
      $left = self::dayTargets($prefs); // [carbs g, kcal] the day's meals have left
      $plan[$dow] = ['meals' => [], 'sides' => [], 'kid' => null];

      foreach ($slots as $i => $slot) {
        $budget = $this->mealBudget($slot, array_slice($slots, $i), $left, $prefs);
        $pool = $this->slotPool($slot, $rules, $prefs);
        if (empty($pool)) {
          continue; // no eligible recipe for this slot/day
        }

        // Steer the midday meal toward / away from dal to honour the weekly dal target.
        if ($slot === $dalSlot && $dalPerWeek > 0) {
          $wantDal = isset($dalDays[$dow]);
          $steered = array_values(array_filter(
            $pool,
            fn($r) => $wantDal ? (int)($r['is_dal'] ?? 0) === 1 : (int)($r['is_dal'] ?? 0) === 0
          ));
          if (!empty($steered)) {
            $pool = $steered; // fall back to the full pool only if steering empties it
          }
        }

        $pick = $this->selectBest($pool, $usedIds, $budget);
        if ($pick) {
          $plan[$dow]['meals'][$slot] = $pick;
          $usedIds[] = $pick['id'];
          $left = self::spend($left, $pick);

          // Indian lunch/dinner: pair the main with a roti/rice side.
          if (in_array($slot, $sideSlots, true)) {
            $side = $this->selectAccompaniment($rules, $usedSideIds, self::spend($budget, $pick));
            if ($side) {
              $plan[$dow]['sides'][$slot] = $side;
              $left = self::spend($left, $side);
            }
          }
        }
      }

      if ($hasKid) {
        $kidPool = $this->filterByRules($this->kidPool, $rules);
        if (!empty($kidPool)) {
          // Kid add-ons may repeat across the week but prefer variety.
          $kid = $this->selectBest($kidPool, $usedKidIds, self::NO_BUDGET);
          if ($kid) {
            $plan[$dow]['kid'] = $kid;
            $usedKidIds[] = $kid['id'];
          }
        }
      }
    }

    return $plan;
  }

  /** Persist a built plan structure ([dow => meals/kid]) in a transaction. */
  private function persistPlan(int $userId, string $weekStart, string $generatedBy, array $plan): array
  {
    $this->db->beginTransaction();
    try {
      // Replace any existing plan for this week.
      $existing = $this->db->fetchOne(
        "SELECT id FROM meal_plans WHERE user_id = ? AND week_start_date = ?",
        [$userId, $weekStart]
      );
      if ($existing) {
        $this->db->execute("DELETE FROM meal_plans WHERE id = ?", [$existing['id']]); // cascades items
      }

      $planId = $this->db->insert(
        "INSERT INTO meal_plans (user_id, week_start_date, generated_by) VALUES (?, ?, ?)",
        [$userId, $weekStart, $generatedBy]
      );

      $itemSql = "INSERT INTO meal_plan_items (meal_plan_id, day_of_week, meal_type, recipe_id, is_kid_addon, slot_role, servings)
                  VALUES (?, ?, ?, ?, ?, ?, ?)";
      foreach ($plan as $dow => $day) {
        foreach ($day['meals'] as $slot => $recipe) {
          $this->db->insert($itemSql, [$planId, $dow, $slot, $recipe['id'], 0, 'main', 1]);
          if (!empty($day['sides'][$slot])) {
            $this->db->insert($itemSql, [$planId, $dow, $slot, $day['sides'][$slot]['id'], 0, 'side', 1]);
          }
        }
        if (!empty($day['kid'])) {
          $kid = $day['kid'];
          $this->db->insert($itemSql, [$planId, $dow, $kid['meal_type'], $kid['id'], 1, 'main', 1]);
        }
      }

      $this->db->commit();
    } catch (Throwable $e) {
      $this->db->rollback();
      throw $e;
    }

    return $this->getAssembledPlan($userId, (int)$planId);
  }

  /**
   * Replace a single meal_plan_item with a different recipe that still satisfies
   * that day's rules. Returns the hydrated replacement item.
   */
  public function shuffleItem(int $userId, int $itemId): array
  {
    $item = $this->db->fetchOne(
      "SELECT i.* FROM meal_plan_items i
         JOIN meal_plans p ON p.id = i.meal_plan_id
        WHERE i.id = ? AND p.user_id = ?",
      [$itemId, $userId]
    );
    if (!$item) {
      throw new Exception('Plan item not found');
    }

    $this->loadRecentUsage($userId);
    $prefs = loadOrCreatePreferences($this->db, $userId);
    $this->nutritionGateEnabled = (int)($prefs['nutrition_gate_enabled'] ?? 1) === 1;
    $isKid = (int)$item['is_kid_addon'] === 1;

    // Exclude every recipe already used in this plan (so the shuffle is genuinely new),
    // plus the current recipe.
    $planItems = $this->db->fetchAll(
      "SELECT recipe_id FROM meal_plan_items WHERE meal_plan_id = ?",
      [$item['meal_plan_id']]
    );
    $excludeIds = array_map(fn($x) => (int)$x['recipe_id'], $planItems);

    $pick = $this->pickReplacement($item, $prefs, $excludeIds);
    if (!$pick) {
      throw new Exception('No alternative recipe available for this slot');
    }
    $newMealType = $this->replaceItemRecipe($item, $pick);

    return [
      'item_id' => $itemId,
      'day_of_week' => (int)$item['day_of_week'],
      'meal_type' => $newMealType,
      'is_kid_addon' => $isKid,
      'slot_role' => $item['slot_role'] ?? 'main',
      'servings' => (int)$item['servings'],
      'recipe' => hydrateRecipe($this->recipeById[$pick['id']]),
    ];
  }

  /**
   * A recipe to put in place of a plan item that satisfies its day's current rules,
   * or null if none does. The pool is kid-friendly dishes of any meal type for a kid
   * add-on, bread/rice for a side, else the slot's mains (slotPool: low-carb if the
   * user made that meal low-carb).
   * $planRecipeIds (every recipe in the plan) are excluded so the pick is genuinely
   * new, and so is the slot's own shuffle_history (the last SHUFFLE_HISTORY dishes it
   * showed): without it, a recipe shuffled away is eligible again on the very next
   * tap, and since the top-scored shortlist barely changes between calls, a few taps
   * would cycle right back to it. The pick also shouldn't look like what the user just
   * saw (freshDishes). Each of these relaxes in turn if the pool runs dry.
   */
  private function pickReplacement(array $item, array $prefs, array $planRecipeIds): ?array
  {
    $rules = $prefs['day_rules'][weekdayKey((int)$item['day_of_week'])];
    $isSide = ($item['slot_role'] ?? 'main') === 'side';
    if ((int)$item['is_kid_addon'] === 1) {
      $pool = $this->filterByRules($this->kidPool, $rules);
    } elseif ($isSide) {
      $pool = $this->filterByRules($this->accompanimentPool, $rules);
    } else {
      $pool = $this->slotPool($item['meal_type'], $rules, $prefs);
    }
    // The slot's share of the whole day (a kid add-on has none): other meals are as planned.
    $budget = (int)$item['is_kid_addon'] === 1
      ? self::NO_BUDGET
      : $this->mealBudget($item['meal_type'], $this->enabledSlots($prefs), self::dayTargets($prefs), $prefs);
    $history = self::shuffleHistory($item);
    $k = self::SHUFFLE_TOP_K;

    $excludeWithHistory = array_values(array_unique(array_merge($planRecipeIds, $history)));
    $recent = array_merge([(int)$item['recipe_id']], array_slice($history, 0, self::SIMILAR_WINDOW - 1));
    return $this->selectRandomTop($this->freshDishes($pool, $recent, $isSide), [], $budget, $excludeWithHistory, $k)
      ?? $this->selectRandomTop($pool, [], $budget, $excludeWithHistory, $k)
      ?? $this->selectRandomTop($pool, [], $budget, $planRecipeIds, $k)
      ?? $this->selectRandomTop($pool, [], $budget, [(int)$item['recipe_id']], $k);
  }

  /**
   * $pool without look-alikes of the $recent dishes (the current one first): no name
   * that is mostly the same words, or contained in the other ("Palak Paneer" after
   * "Jain Palak Paneer"), no second roti or pulao in a row for a side, and nothing
   * sharing the current dish's main ingredient (paneer after paneer). The catalogue
   * holds the same dish from several channels, and the score favours paneer, so
   * without this a run of shuffles looks like the same dish over and over.
   */
  private function freshDishes(array $pool, array $recent, bool $isSide): array
  {
    $seen = [];
    foreach ($recent as $id) {
      if (isset($this->recipeById[$id])) {
        $seen[] = $this->dishWords($id);
      }
    }
    if (!$seen) {
      return $pool;
    }
    $currentKeys = array_intersect($seen[0], self::KEY_INGREDIENTS);
    return array_values(array_filter($pool, function ($r) use ($seen, $currentKeys, $isSide) {
      $words = $this->dishWords($r['id']);
      if (array_intersect($currentKeys, $words)) {
        return false;
      }
      foreach ($seen as $s) {
        if (self::similarDishes($words, $s, $isSide)) {
          return false;
        }
      }
      return true;
    }));
  }

  /** The words of a recipe's name that identify the dish (NAME_FILLER dropped, NAME_SYNONYMS merged), in order. */
  private function dishWords(int $id): array
  {
    if (!isset($this->nameWords[$id])) {
      $words = [];
      foreach (preg_split('/[^a-z]+/', strtolower((string)($this->recipeById[$id]['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $w) {
        if (strlen($w) > 3 && substr($w, -1) === 's' && substr($w, -2) !== 'ss') {
          $w = substr($w, 0, -1);
        }
        $w = self::NAME_SYNONYMS[$w] ?? $w;
        if (strlen($w) > 1 && !in_array($w, self::NAME_FILLER, true) && !in_array($w, $words, true)) {
          $words[] = $w;
        }
      }
      $this->nameWords[$id] = $words;
    }
    return $this->nameWords[$id];
  }

  /** Do two dishes look alike: one name within the other, half their words shared, or (sides) the same last word? */
  private static function similarDishes(array $a, array $b, bool $isSide): bool
  {
    if (!$a || !$b) {
      return false;
    }
    $common = count(array_intersect($a, $b));
    if ($common === min(count($a), count($b)) || $common * 2 >= count(array_unique(array_merge($a, $b)))) {
      return true;
    }
    return $isSide && $a[count($a) - 1] === $b[count($b) - 1];
  }

  /** The recipe ids a slot has shown via shuffle, newest first. */
  private static function shuffleHistory(array $item): array
  {
    $history = json_decode((string)($item['shuffle_history'] ?? '[]'), true);
    return is_array($history) ? array_map('intval', $history) : [];
  }

  /**
   * Point a plan item at $pick, remembering the recipe it replaces in the slot's
   * shuffle_history (capped). A kid add-on takes its new recipe's meal_type; adult
   * slots stay on their slot. Returns the item's meal_type afterwards.
   */
  private function replaceItemRecipe(array $item, array $pick): string
  {
    $history = array_slice(array_unique(array_merge([(int)$item['recipe_id']], self::shuffleHistory($item))), 0, self::SHUFFLE_HISTORY);
    $mealType = (int)$item['is_kid_addon'] === 1 ? $pick['meal_type'] : $item['meal_type'];
    $this->db->execute(
      "UPDATE meal_plan_items SET recipe_id = ?, meal_type = ?, shuffle_history = ? WHERE id = ?",
      [$pick['id'], $mealType, json_encode(array_values($history)), (int)$item['id']]
    );
    return $mealType;
  }

  /**
   * Bring a stored plan in line with the user's settings as they are now. Dishes are
   * checked when they're picked, but the plan outlives that: the user can change a
   * day's rules or their meals in Settings later, and a catalogue fix can reclassify a
   * recipe (a "veg" dish found to contain chicken). So, in order:
   *  - meals the user switched off go, and so do sides on a slot that no longer takes
   *    one (roti/rice switched off, or the meal made low-carb);
   *  - every dish that breaks its day's rules, or a low-carb meal's (slotAccepts), is
   *    swapped for one that fits, picked the way a shuffle picks, or dropped if none does;
   *  - every meal switched on gets a main where it has none, and a side where it takes one.
   * Returns the number of items changed.
   */
  public function enforcePlan(int $userId, int $planId, array $prefs): int
  {
    $items = $this->db->fetchAll("SELECT * FROM meal_plan_items WHERE meal_plan_id = ? ORDER BY id", [$planId]);
    $slots = $this->enabledSlots($prefs);
    $sideSlots = $this->accompaniedSlots($prefs);
    $changed = 0;

    $kept = [];
    foreach ($items as $it) {
      $isSide = ($it['slot_role'] ?? 'main') === 'side';
      $unwanted = (int)$it['is_kid_addon'] !== 1
        && (!in_array($it['meal_type'], $slots, true) || ($isSide && !in_array($it['meal_type'], $sideSlots, true)));
      if ($unwanted) {
        $this->db->execute("DELETE FROM meal_plan_items WHERE id = ?", [(int)$it['id']]);
        $changed++;
      } else {
        $kept[] = $it;
      }
    }

    $broken = array_values(array_filter($kept, fn($it) => $this->breaksSettings($it, $prefs)));
    $missing = $this->missingItems($kept, $slots, $sideSlots);
    if (empty($broken) && empty($missing)) {
      return $changed;
    }

    $this->loadRecentUsage($userId);
    $this->nutritionGateEnabled = (int)($prefs['nutrition_gate_enabled'] ?? 1) === 1;
    $planRecipeIds = array_map(fn($x) => (int)$x['recipe_id'], $kept);
    $dropped = [];
    foreach ($broken as $item) {
      $pick = $this->pickReplacement($item, $prefs, $planRecipeIds);
      if ($pick) {
        $this->replaceItemRecipe($item, $pick);
        $planRecipeIds[] = (int)$pick['id'];
      } else {
        $this->db->execute("DELETE FROM meal_plan_items WHERE id = ?", [(int)$item['id']]);
        $dropped[(int)$item['id']] = true;
      }
      $changed++;
    }
    if ($dropped) {
      $kept = array_values(array_filter($kept, fn($it) => !isset($dropped[(int)$it['id']])));
      $missing = $this->missingItems($kept, $slots, $sideSlots);
    }

    $sql = "INSERT INTO meal_plan_items (meal_plan_id, day_of_week, meal_type, recipe_id, is_kid_addon, slot_role, servings)
            VALUES (?, ?, ?, ?, 0, ?, 1)";
    $filledMain = [];
    foreach ($missing as $slotItem) {
      $key = $slotItem['day_of_week'] . ':' . $slotItem['meal_type'];
      // A side needs a main beside it: one kept, or one just filled.
      if ($slotItem['slot_role'] === 'side' && !$slotItem['has_main'] && !isset($filledMain[$key])) {
        continue;
      }
      $pick = $this->pickReplacement($slotItem, $prefs, $planRecipeIds);
      if (!$pick) {
        continue;
      }
      $this->db->insert($sql, [$planId, $slotItem['day_of_week'], $slotItem['meal_type'], $pick['id'], $slotItem['slot_role']]);
      $planRecipeIds[] = (int)$pick['id'];
      if ($slotItem['slot_role'] === 'main') {
        $filledMain[$key] = true;
      }
      $changed++;
    }
    return $changed;
  }

  /** Does a kept plan item break the day's rules, or (a main) its slot's low-carb choice? */
  private function breaksSettings(array $it, array $prefs): bool
  {
    $recipeId = (int)$it['recipe_id'];
    // A recipe gone from the catalogue isn't shown at all, so it can't break a rule.
    if (!isset($this->recipeById[$recipeId])) {
      return false;
    }
    $dow = (int)$it['day_of_week'];
    if (!$this->recipeSatisfiesRules($recipeId, $prefs['day_rules'][weekdayKey($dow)])) {
      return true;
    }
    $isMain = (int)$it['is_kid_addon'] !== 1 && ($it['slot_role'] ?? 'main') === 'main';
    return $isMain && $this->isLowCarbSlot($it['meal_type'], $prefs)
      && !$this->meetsLowCarbTier($this->recipeById[$recipeId], $it['meal_type'], $dow, $prefs);
  }

  /**
   * Slot items an enabled meal lacks, in day then slot order (main before side), shaped
   * like plan items for pickReplacement: recipe_id 0 and no shuffle history. A broken
   * item still counts as present (it is about to be swapped, not removed).
   */
  private function missingItems(array $kept, array $slots, array $sideSlots): array
  {
    $has = [];
    foreach ($kept as $it) {
      if ((int)$it['is_kid_addon'] !== 1) {
        $has[(int)$it['day_of_week']][$it['meal_type']][$it['slot_role'] ?? 'main'] = true;
      }
    }
    $missing = [];
    for ($dow = 0; $dow < 7; $dow++) {
      foreach ($slots as $slot) {
        $hasMain = !empty($has[$dow][$slot]['main']);
        $roles = $hasMain ? [] : ['main'];
        if (in_array($slot, $sideSlots, true) && empty($has[$dow][$slot]['side'])) {
          $roles[] = 'side';
        }
        foreach ($roles as $role) {
          $missing[] = ['id' => 0, 'day_of_week' => $dow, 'meal_type' => $slot, 'recipe_id' => 0,
            'is_kid_addon' => 0, 'slot_role' => $role, 'shuffle_history' => null, 'has_main' => $hasMain];
        }
      }
    }
    return $missing;
  }

  /**
   * Build the full assembled plan response (days, meals, kid add-ons, totals). Each
   * day is labelled with its current rules, so the plan is first made to follow them
   * and the user's meal choices (enforcePlan) — otherwise a day marked veg could still
   * list an egg dish, or a meal switched off could still show.
   */
  public function getAssembledPlan(int $userId, int $planId): array
  {
    $plan = $this->db->fetchOne(
      "SELECT * FROM meal_plans WHERE id = ? AND user_id = ?",
      [$planId, $userId]
    );
    if (!$plan) {
      throw new Exception('Meal plan not found');
    }

    $prefs = loadOrCreatePreferences($this->db, $userId);
    $this->enforcePlan($userId, $planId, $prefs);
    $items = $this->db->fetchAll(
      "SELECT * FROM meal_plan_items WHERE meal_plan_id = ?
        ORDER BY day_of_week, is_kid_addon,
                 FIELD(meal_type,'breakfast','brunch','lunch','dinner','snack'),
                 FIELD(slot_role,'main','side')",
      [$planId]
    );

    $days = [];
    for ($dow = 0; $dow < 7; $dow++) {
      $days[$dow] = [
        'day_of_week' => $dow,
        'weekday' => weekdayKey($dow),
        'rules' => $prefs['day_rules'][weekdayKey($dow)],
        'meals' => [],
        'kid_addons' => [],
        'totals' => ['calories' => 0, 'protein_g' => 0, 'carbs_g' => 0, 'calcium_mg' => 0],
      ];
    }

    foreach ($items as $it) {
      $dow = (int)$it['day_of_week'];
      $recipe = hydrateRecipe($this->recipeById[(int)$it['recipe_id']] ?? null);
      if (!$recipe) {
        continue;
      }
      $slotRole = $it['slot_role'] ?? 'main';
      $entry = [
        'item_id' => (int)$it['id'],
        'meal_type' => $it['meal_type'],
        'is_kid_addon' => (int)$it['is_kid_addon'] === 1,
        'slot_role' => $slotRole,
        'servings' => (int)$it['servings'],
        'recipe' => $recipe,
      ];
      if ($entry['is_kid_addon']) {
        $days[$dow]['kid_addons'][] = $entry;
      } else {
        $slot = $it['meal_type'];
        if (!isset($days[$dow]['meals'][$slot])) {
          $days[$dow]['meals'][$slot] = ['main' => null, 'side' => null];
        }
        $days[$dow]['meals'][$slot][$slotRole === 'side' ? 'side' : 'main'] = $entry;
        // Adult-meal totals (main + roti/rice side) — the user's intake.
        $days[$dow]['totals']['calories']   += $recipe['calories'];
        $days[$dow]['totals']['protein_g']   += $recipe['protein_g'];
        $days[$dow]['totals']['carbs_g']     += $recipe['carbs_g'];
        $days[$dow]['totals']['calcium_mg']  += $recipe['calcium_mg'];
      }
    }

    // Present the week starting from *today*, each day tagged with its real date,
    // so the user always sees the current day first. A weekday's dishes stay pinned
    // to that weekday (rules are per-weekday) — we just rotate the start and attach
    // dates. Seven consecutive days cover each weekday exactly once.
    $today = new DateTime('today');
    $ordered = [];
    for ($offset = 0; $offset < 7; $offset++) {
      $date = (clone $today)->modify("+{$offset} days");
      $idx = ((int)$date->format('N')) - 1; // Mon=0 .. Sun=6, matches stored day_of_week
      $day = $days[$idx];
      $day['date'] = $date->format('Y-m-d');
      $ordered[] = $day;
    }

    return [
      'id' => (int)$plan['id'],
      'user_id' => (int)$plan['user_id'],
      'week_start_date' => $plan['week_start_date'],
      'generated_by' => $plan['generated_by'],
      'created_at' => $plan['created_at'],
      'days' => $ordered,
    ];
  }

  /** Compact recipe list for the AI planner (id + tags + macros). Mains only — sides are auto-added. */
  public function compactRecipeCatalog(): array
  {
    $out = [];
    foreach ($this->recipeById as $r) {
      if (in_array($r['dish_category'] ?? 'main', ['bread', 'rice'], true)) {
        continue; // accompaniments are chosen by the engine, not the AI
      }
      $out[] = [
        'id' => $r['id'],
        'name' => $r['name'],
        'meal_type' => $r['meal_type'],
        'food_type' => $r['food_type'] ?? 'veg',
        'protein_g' => $r['protein_g'],
        'carbs_g' => $r['carbs_g'],
        'calcium_mg' => $r['calcium_mg'],
        'egg' => $r['contains_egg'],
        'onion' => $r['contains_onion'],
        'garlic' => $r['contains_garlic'],
        'kid' => $r['is_kid_friendly'],
        'low_carb' => $r['is_low_carb'],
        'high_protein' => $r['is_high_protein'],
      ];
    }
    return $out;
  }

  /** Expose a recipe row (int-normalized) by id, or null. */
  public function getRecipeRow(int $id): ?array
  {
    return $this->recipeById[$id] ?? null;
  }

  /** Validate that a recipe satisfies a given day's rules (defense for AI output). */
  public function recipeSatisfiesRules(int $recipeId, array $rules): bool
  {
    $r = $this->recipeById[$recipeId] ?? null;
    if (!$r) return false;
    if (!self::foodTypeAllowed($r['food_type'] ?? 'veg', (int)($r['contains_egg'] ?? 0), ruleAllowsMeat($rules), ruleAllowsEgg($rules))) return false;
    if (empty($rules['onion']) && $r['contains_onion'] === 1) return false;
    if (empty($rules['garlic']) && $r['contains_garlic'] === 1) return false;
    return true;
  }

  /** Persist an AI-proposed plan structure: [dow => ['meals'=>[slot=>recipeId], 'kid'=>[recipeId,...]]]. */
  public function persistResolvedPlan(int $userId, string $weekStart, array $resolved): array
  {
    $this->loadRecentUsage($userId);
    $prefs = loadOrCreatePreferences($this->db, $userId);
    $sideSlots = $this->accompaniedSlots($prefs);
    $this->nutritionGateEnabled = (int)($prefs['nutrition_gate_enabled'] ?? 1) === 1;

    $usedSideIds = [];
    $plan = [];
    for ($dow = 0; $dow < 7; $dow++) {
      $rules = $prefs['day_rules'][weekdayKey($dow)];
      $plan[$dow] = ['meals' => [], 'sides' => [], 'kid' => null];
      $left = self::dayTargets($prefs);
      $slots = array_keys($resolved[$dow]['meals'] ?? []);

      foreach ($slots as $i => $slot) {
        $row = $this->recipeById[(int)$resolved[$dow]['meals'][$slot]] ?? null;
        if (!$row) {
          continue;
        }
        $budget = $this->mealBudget($slot, array_slice($slots, $i), $left, $prefs);
        $plan[$dow]['meals'][$slot] = $row;
        $left = self::spend($left, $row);

        // Pair lunch/dinner mains with a roti/rice side, just like the rule path.
        if (in_array($slot, $sideSlots, true)) {
          $side = $this->selectAccompaniment($rules, $usedSideIds, self::spend($budget, $row));
          if ($side) {
            $plan[$dow]['sides'][$slot] = $side;
            $left = self::spend($left, $side);
          }
        }
      }

      $kidIds = $resolved[$dow]['kid'] ?? [];
      if (!empty($kidIds)) {
        $row = $this->recipeById[(int)$kidIds[0]] ?? null;
        if ($row) {
          $plan[$dow]['kid'] = $row;
        }
      }
    }
    return $this->persistPlan($userId, $weekStart, 'ai', $plan);
  }
}

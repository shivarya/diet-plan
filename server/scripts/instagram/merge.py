#!/usr/bin/env python3
"""
Instagram saved-reel recipes -> catalogue (see scripts/instagram/README.md).

The sibling `insta-kb` project turns saved Instagram posts into notes and, for
single-dish food reels, writes one structured recipe JSON per reel using the
same schema as the YouTube pipeline's Stage B (.claude/agents/youtube-extractor.md).
This script is the Stage C equivalent of scripts/youtube/merge.py for those files:
match INDB nutrition where possible, validate, skip every dish the catalogue
already has, and append the rest to recipes.json.

  python scripts/instagram/merge.py --dry-run     # counts + reasons, writes nothing
  python scripts/instagram/merge.py               # append new dishes to recipes.json

Then: python scripts/audit-catalog.py ; php scripts/seed.php
"""
import argparse
import difflib
import glob
import importlib.util
import json
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))

# Reuse the YouTube merge's helpers (name normalisation, slugs, INDB nutrition
# matching, enums) so both importers judge "same dish" and nutrition identically.
_spec = importlib.util.spec_from_file_location("youtube_merge", os.path.join(HERE, "..", "youtube", "merge.py"))
yt = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(yt)

DEFAULT_SOURCE = os.environ.get("INSTAKB_RECIPES_DIR") or os.path.normpath(
    os.path.join(HERE, "..", "..", "..", "..", "..", "insta-kb", "data", "recipes"))

SHORTCODE_RE = re.compile(r"instagram\.com/(?:reel|reels|p|tv)/([A-Za-z0-9_-]+)")

# Words that do not change which dish it is.
FILLER = {"recipe", "style", "easy", "quick", "simple", "homemade", "home", "special", "best",
          "perfect", "authentic", "traditional", "instant", "and", "with", "the", "a", "ka", "ki", "ke"}


def name_key(name):
    """Order-insensitive dish key: 'Butter Paneer Masala' == 'Paneer Butter Masala'."""
    return " ".join(sorted(set(yt.norm(name).split()) - FILLER))


def find_duplicate(name, names_norm, names_key, fuzzy):
    """Return (existing name, why) if the catalogue already has this dish, else None."""
    n, k = yt.norm(name), name_key(name)
    if n in names_norm:
        return names_norm[n], "same name"
    if k and k in names_key:
        return names_key[k], "same words"
    tokens = set(n.split()) - FILLER
    best, best_ratio = None, 0.0
    for other, original in names_norm.items():
        if not tokens & set(other.split()):
            continue
        ratio = difflib.SequenceMatcher(None, n, other).ratio()
        if ratio > best_ratio:
            best, best_ratio = original, ratio
    if best and best_ratio >= fuzzy:
        return best, f"near-identical name ({best_ratio:.2f})"
    return None


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--source", default=DEFAULT_SOURCE,
                    help="folder of <shortcode>.json recipe files written by insta-kb")
    ap.add_argument("--nutrition-threshold", type=float, default=0.85)
    ap.add_argument("--fuzzy", type=float, default=0.92,
                    help="name similarity at or above which a dish counts as already in the catalogue")
    args = ap.parse_args()

    files = sorted(glob.glob(os.path.join(args.source, "*.json")))
    if not files:
        print(f"No recipe files in {args.source}")
        return 0

    existing = json.load(open(yt.RECIPES, encoding="utf-8"))
    existing_slugs = {r["slug"] for r in existing}
    merged_shortcodes = set()
    for r in existing:
        m = SHORTCODE_RE.search(r.get("video_url") or "")
        if m:
            merged_shortcodes.add(m.group(1))
    names_norm = {yt.norm(r["name"]): r["name"] for r in existing}
    names_key = {name_key(r["name"]): r["name"] for r in existing if name_key(r["name"])}
    indb_lookup, indb_by_first_word = yt.load_indb_nutrition()

    accepted, already_merged, duplicates, dropped, rejected = [], [], [], [], []
    verified = estimated = 0

    for path in files:
        fname = os.path.splitext(os.path.basename(path))[0]
        try:
            e = json.load(open(path, encoding="utf-8"))
        except Exception as ex:
            rejected.append((fname, f"unreadable JSON: {ex}"))
            continue
        code = e.get("shortcode") or fname
        if code in merged_shortcodes:
            already_merged.append(code)
            continue
        if not e.get("is_recipe"):
            dropped.append((code, e.get("reason", "not a recipe")))
            continue
        if e.get("meal_type") in ("dessert", "beverage"):
            e["meal_type"] = "snack"      # same recovery as youtube/merge.py
        if (e.get("meal_type") not in yt.MEAL or e.get("food_type") not in yt.FOOD
                or e.get("dish_category") not in yt.CAT or e.get("difficulty") not in yt.DIFF
                or not e.get("name") or not e.get("ingredients") or not e.get("instructions")):
            rejected.append((code, "invalid/missing fields"))
            continue

        name = e["name"].strip()
        dup = find_duplicate(name, names_norm, names_key, args.fuzzy)
        if dup:
            duplicates.append((code, name, dup[0], dup[1]))
            continue

        author = (e.get("author") or "instagram").lstrip("@")
        base_slug = f"{yt.slugify(name)}-ig-{yt.channel_slug(author)}"
        slug, n = base_slug, 2
        while slug in existing_slugs:
            slug = f"{base_slug}-{n}"
            n += 1
        existing_slugs.add(slug)

        nutrition, _ = yt.match_nutrition(name, indb_lookup, indb_by_first_word, args.nutrition_threshold)
        if nutrition:
            nutrition_source = "verified"
            verified += 1
        else:
            nutrition_source = "estimated"
            estimated += 1
            nutrition = {
                "calories": e["estimated_calories"], "protein_g": e["estimated_protein_g"],
                "carbs_g": e["estimated_carbs_g"], "fat_g": e["estimated_fat_g"],
                "fiber_g": e["estimated_fiber_g"], "calcium_mg": e["estimated_calcium_mg"],
                "vitamin_score": 2,
            }

        accepted.append({
            "slug": slug,
            "name": name,
            "cuisine": (e.get("cuisine") or "Indian").strip()[:64],
            "meal_type": e["meal_type"],
            "food_type": e["food_type"],
            "dish_category": e["dish_category"],
            "servings": int(e.get("servings") or 2),
            "calories": nutrition["calories"], "protein_g": nutrition["protein_g"],
            "carbs_g": nutrition["carbs_g"], "fat_g": nutrition["fat_g"],
            "fiber_g": nutrition["fiber_g"], "calcium_mg": nutrition["calcium_mg"],
            "vitamin_score": nutrition["vitamin_score"],
            "nutrition_source": nutrition_source,
            "contains_egg": int(e.get("contains_egg") or 0),
            "contains_onion": int(e.get("contains_onion") or 0),
            "contains_garlic": int(e.get("contains_garlic") or 0),
            "is_kid_friendly": int(e.get("is_kid_friendly") or 0),
            "is_high_protein": int(e.get("is_high_protein") or 0),
            "is_low_carb": int(e.get("is_low_carb") or 0),
            "is_weight_loss": int(e.get("is_weight_loss") or 0),
            "ingredients": [str(x).strip().lower() for x in e["ingredients"] if str(x).strip()][:20],
            "instructions": e["instructions"].strip(),
            "prep_time_min": int(e.get("prep_time_min") or 20),
            "difficulty": e["difficulty"],
            # Instagram thumbnails are expiring CDN links, so leave the image empty:
            # backfill-images.php / the lazy on-view fetch fills it like any curated recipe.
            "image_url": None,
            "video_url": e.get("source_url") or f"https://www.instagram.com/reel/{code}/",
            "source_channel": f"@{author} (Instagram)",
        })
        # A second reel of the same dish in this run must also count as a duplicate.
        names_norm[yt.norm(name)] = name
        if name_key(name):
            names_key[name_key(name)] = name

    print(f"files={len(files)} | already_merged={len(already_merged)} "
          f"duplicates(dish already in catalogue)={len(duplicates)} accepted={len(accepted)} "
          f"dropped(not-a-recipe)={len(dropped)} rejected={len(rejected)}")
    print(f"  nutrition: verified(INDB match)={verified} estimated(AI fallback)={estimated}")
    for a in accepted:
        print(f"  + {a['name']}  [{a['slug']}]")
    for code, name, match, why in duplicates:
        print(f"  = {name} ({code}) skipped: catalogue has '{match}' ({why})")
    for code, why in dropped + rejected:
        print(f"  x {code}: {why}")

    if args.dry_run:
        print(f"\n[dry-run] would grow recipes.json {len(existing)} -> {len(existing) + len(accepted)}")
        return 0
    if not accepted:
        print("\nNothing to append.")
        return 0

    # Append in the file's one-object-per-line style, same as youtube/merge.py.
    text = open(yt.RECIPES, encoding="utf-8").read()
    head = text[:text.rstrip().rfind("]")].rstrip()
    block = ",\n" + ",\n".join("  " + json.dumps(a, ensure_ascii=False) for a in accepted) + "\n"
    open(yt.RECIPES, "w", encoding="utf-8").write(head + block + "]\n")
    print(f"\nrecipes.json now has {len(existing) + len(accepted)} dishes (+{len(accepted)}). "
          "Run: python scripts/audit-catalog.py ; php scripts/seed.php")
    return 0


if __name__ == "__main__":
    sys.exit(main())

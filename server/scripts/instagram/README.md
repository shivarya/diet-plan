# Instagram saved reels -> catalogue

Adds recipes from the food reels saved on Instagram, alongside the YouTube
import (`scripts/youtube/`). Collection, transcription and extraction happen in
the separate `insta-kb` project; this folder only holds the last step.

## How it fits together

1. **`insta-kb`** (sibling project, `Projects/insta-kb`) reads the saved posts,
   transcribes each reel and writes a knowledge-base note. For a reel that shows
   ONE dish with ingredients and a method it also writes
   `insta-kb/data/recipes/<shortcode>.json`, using the same criteria and fields
   as the YouTube Stage B (`.claude/agents/youtube-extractor.md`) plus
   `shortcode`, `source_url` and `author`.
2. **`merge.py`** (here) reads those files and appends the new dishes to
   `database/seed/recipes.json`.

```
cd server
python scripts/instagram/merge.py --dry-run    # what would be added / skipped, and why
python scripts/instagram/merge.py              # append to recipes.json
python scripts/audit-catalog.py                # same audit as after a YouTube merge
php scripts/seed.php                           # load into the DB
```

`--source <folder>` or `INSTAKB_RECIPES_DIR` points at a different recipe folder.

## No duplicates

A reel is skipped when:

- its shortcode is already in the catalogue (`video_url`), so re-running is safe;
- the dish is already in the catalogue under any source: same normalised name
  (the YouTube rule), the same words in a different order ("Butter Paneer
  Masala" / "Paneer Butter Masala", ignoring filler such as "easy" or
  "recipe"), or a near-identical name (`--fuzzy`, default 0.92);
- an earlier reel in the same run already supplied that dish.

Every skip is printed with the catalogue dish it matched, so a wrong match is
easy to spot; lower or raise `--fuzzy` if needed.

## What lands in the DB

- `video_url`: the reel's URL. `source_channel`: `@creator (Instagram)`.
- `image_url`: empty. Instagram thumbnails are expiring links, so the image is
  filled by `backfill-images.php` / the lazy on-view fetch, like curated recipes.
- Nutrition: INDB match when confident (`verified`), otherwise the extraction's
  estimate (`estimated`), exactly as in the YouTube merge.
- Slug: `<dish>-ig-<creator>`.

---
name: diet-deploy-api
description: Deploy the Diet Plan PHP backend to cPanel and verify it — upload server files, configure .env, import the DB schema, seed recipes, and health-check the live API. Use when deploying or updating the Diet Plan server.
---

Deploy the Diet Plan **PHP** API (`server/`) to cPanel at `https://shivarya.dev/diet_plan/`. Backend is PHP + MySQL (front-controller `index.php` with `.htaccess`). Same pattern as the expense-tracker / split-cash servers.

**Host (GoDaddy cPanel):** SSH via the root helper `connect_ssh.ps1` — `ssh -i C:\Users\Ash\.ssh\cpanel_key hm5pno1wummg@184.168.101.66`. PHP 8.4 + Composer 2.9 are on the host. **`shivarya.dev`'s document root is `~/public_html/shivarya.dev/` — NOT `~/public_html/`.** Each API is a subfolder there (`shivarya.dev/expense_tracker`, `shivarya.dev/split_cash`, `shivarya.dev/diet_plan`). Deploying to `~/public_html/diet_plan` will be shadowed by the portfolio SPA's catch-all and silently serve `index.html`.

## Steps

1. **Pre-flight (local)**: `cd "c:\Users\Ash\Documents\Projects\apps\diet-plan\server" ; composer install` and smoke-test with `php -S localhost:8000` → `curl http://localhost:8000/health`.
2. **Upload** the `server/` contents to `~/public_html/shivarya.dev/diet_plan` (scp a tarball excluding `.env`/`vendor`/`php_errors.log`, extract on host, then `composer install --no-dev --optimize-autoloader` on the host). The `--exclude=./database/seed/indb` keeps the multi-MB INDB workbook + intermediate JSON (git-ignored enrichment working data) out of the upload — only `database/seed/recipes.json` is needed on the host. Keep `.htaccess` — it uses `RewriteBase /diet_plan/` and routes to the absolute `/diet_plan/index.php` so the parent SPA catch-all does not shadow it; it also protects `.env`.
   ```powershell
   tar -czf "$env:TEMP\dp.tgz" -C server --exclude=./vendor --exclude=./.env --exclude=./php_errors.log --exclude=./database/seed/indb .
   scp -i C:\Users\Ash\.ssh\cpanel_key "$env:TEMP\dp.tgz" hm5pno1wummg@184.168.101.66:~/dp.tgz
   ssh -i C:\Users\Ash\.ssh\cpanel_key hm5pno1wummg@184.168.101.66 "mkdir -p ~/public_html/shivarya.dev/diet_plan && tar xzf ~/dp.tgz -C ~/public_html/shivarya.dev/diet_plan && rm ~/dp.tgz && cd ~/public_html/shivarya.dev/diet_plan && composer install --no-dev --optimize-autoloader"
   ```
3. **Configure** the production `.env` on the server (do NOT upload your local `.env`):
   - `DB_HOST, DB_NAME=<cpanelprefix>_diet_plan, DB_USER, DB_PASS`
   - `JWT_SECRET` (a long random secret)
   - `GOOGLE_CLIENT_ID` = the **Web** OAuth client ID (must match `app.json` `extra.googleClientId`; `GOOGLE_ALLOWED_AUDIENCES` stays blank for Android-only)
   - `AI_PROVIDER=groq`, `AI_MODEL=llama-3.3-70b-versatile`, `GROQ_API_KEY`
   - `ALLOW_DEV_LOGIN=false`
   - `PREMIUM_EMAILS=` comma-separated emails comped to premium (no billing yet)
   - `ADMIN_EMAILS=` comma-separated curator emails (can set recipe images for all users; admins are premium too)
   - Env-only changes (e.g. adding an email to `PREMIUM_EMAILS`/`ADMIN_EMAILS`) take effect on the user's next launch — **no redeploy needed**.
4. **Database**:
   - **Fresh DB**: create the MySQL DB + user in cPanel, import `server/database/schema.sql`, then **seed**: `php scripts/seed.php`, then **populate dish photos**: `php scripts/backfill-images.php` (resolves a LoremFlickr image per recipe, stored once).
   - **Existing/live DB (updates)**: do NOT re-import `schema.sql` (it's `CREATE TABLE IF NOT EXISTS` — won't alter existing tables). Apply the numbered `database/migrations/NNN_*.sql` in order (back up first, e.g. `mysqldump ... | gzip > backup.sql.gz`), then re-run `php scripts/seed.php` if `recipes.json` changed — run `python scripts/audit-catalog.py` locally first and get it to exit 0 (then `php scripts/backfill-images.php` to populate photos for any newly added recipes — idempotent, only fills empty `image_url`; most YouTube-imported recipes already carry a thumbnail `image_url` so this mainly covers older/INDB-style entries). Since 2026-10-07 `seed.php` keeps an `image_url` already in the DB (admin-picked and lazily fetched photos are not wiped by a reseed). Migrations so far: `001_food_type_slots_sides.sql`, `002_recipe_details.sql`, `003_dal_per_week.sql` (`dietary_preferences.dal_per_week`), `004_recipe_provenance.sql` (`recipes.nutrition_source`/`source_channel`), `005_dessert_category_and_nutrition_gate.sql` (`recipes.dish_category` adds `dessert`, `dietary_preferences.nutrition_gate_enabled`), `006_shuffle_history.sql` (`meal_plan_items.shuffle_history` — lets `shuffleItem()` exclude recently-shown recipes per slot, not just recipes currently elsewhere in the week's plan), `007_catalog_sync.sql` (index `recipes(updated_at, id)` for the native app's public catalogue delta sync), `008_meal_slots.sql` (`dietary_preferences.include_breakfast/include_lunch/include_dinner` + `low_carb_meals` — deploy it **before** the 2.0.6 app, which sends these fields; an API without it ignores them). When SSH-ing into a live remote DB, strip `\r` from `.env` values read via `grep`/`cut` (`| tr -d '\r\n'`) — a CRLF-edited `.env` can otherwise silently break `mysql -h "$DB_HOST"`.
5. **Verify**: `Invoke-RestMethod https://shivarya.dev/diet_plan/health` returns `{ "success": true, ... }` (works before the DB exists — `/health` does not touch the DB). `GET /recipes` without a token must return a 401 JSON (proves routing reaches `index.php`, not the SPA). With a valid Bearer token, spot-check `POST /meal-plans/generate?mode=rule` and confirm Thursday has no egg/onion/garlic. The native app's public catalogue must answer **without** a token: `GET /catalog/meta` (`{count, max_updated_at, max_id}`), `GET /catalog/recipes?limit=2` (gzip, with a `next` cursor) and `GET /catalog/ids`. After a deploy that changes recipes, rebuild the app's bundled catalogue from prod before the next app release (`android/`: `.\gradlew.bat :app:refreshCatalog`).
6. **Mobile**: point `app.json` `extra.apiUrl` at `https://shivarya.dev/diet_plan` and set `extra.googleClientId`; ship via EAS (see `play-store-assets` for icons).

## Rules

- Never overwrite the server `.env` with local secrets, and never commit `.env`.
- Set `.env` permissions to `600` on the host; keep `block-insecure=false` in `composer.json` (pins for `firebase/php-jwt`/`google/apiclient` are flagged by recent advisories but required by `google/apiclient`).
- Back up the DB before importing migrations on production.
- If `/health` fails after deploy: check `php_errors.log`, DB credentials, and that the `.htaccess` rewrite is intact.

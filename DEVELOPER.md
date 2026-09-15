# WP Blog Importer — Technical Documentation

**Version:** 1.1.0  
**Author:** Rexdevai  
**Stack:** PHP 8.1+ · WordPress 6.0+

---

## Architecture overview

WP Blog Importer follows a single-feed, single-run model. Each execution reads a configured RSS feed, processes up to N items, and writes standard WordPress posts. There are no custom database tables — all state lives in `wp_options`, `wp_postmeta`, and WordPress transients.

The import flow is linear:

```
RSS feed → WBI_RSS_Reader → WBI_Importer → WBI_Gemini → wp_insert_post()
                                        → sideload_image()
                                        → assign_category()
```

Triggering is either:
- **WP-Cron** (fallback, requires site traffic)
- **Server cron** via REST endpoint `GET /wp-json/wp-blog-importer/v1/run?secret={token}` (recommended)

No external dependencies. No Composer. No REST client libraries — all HTTP via `wp_remote_get()` / `wp_remote_post()`.

---

## Class map

| File | Class | Responsibility |
|---|---|---|
| `wp-blog-importer.php` | — | Constants, loader, activation hooks, REST endpoint functions |
| `class-rss-reader.php` | `WBI_RSS_Reader` | HTTP fetch, XML parse, image/embed/category extraction |
| `class-gemini.php` | `WBI_Gemini` | Gemini API wrapper, prompt builder, structured response parser |
| `class-importer.php` | `WBI_Importer` | Orchestrates full import flow, deduplication, locking, cooldown, logging |
| `class-cron.php` | `WBI_Cron` | WP-Cron interval registration, cron hook → importer bridge |
| `class-admin.php` | `WBI_Admin` | Admin menu, settings API registration, page render, action handlers |

All classes are guarded with `class_exists()` at the top of each file — safe to use alongside other plugins that share similar prefixes at the class level.

---

## Constants

Defined in `wp-blog-importer.php`:

| Constant | Description |
|---|---|
| `WBI_VERSION` | Plugin version string. Used in User-Agent headers |
| `WBI_PLUGIN_DIR` | Absolute path to plugin folder (with trailing slash) |
| `WBI_PLUGIN_URL` | URL to plugin folder (with trailing slash) |
| `WBI_PLUGIN_FILE` | Absolute path to main plugin file |
| `WBI_FETCH_LIMIT` | `60` — Max items fetched from the feed per run (to skip duplicates and reach new items) |

---

## WordPress options

All options use the `wai_` prefix (legacy from original development, kept for DB continuity).

| Option key | Type | Description |
|---|---|---|
| `wai_gemini_api_key` | string | Gemini API key |
| `wai_gemini_model` | string | Model slug, e.g. `gemini-2.0-flash` |
| `wai_feed_url` | string | RSS feed URL |
| `wai_per_run` | int | Items to import per execution (1–20) |
| `wai_post_status` | string | Post status: draft / publish / pending / private |
| `wai_post_author` | int | WordPress user ID for imported posts |
| `wai_cron_frequency` | string | WP-Cron interval slug |
| `wai_gemini_cooldown_hours` | int | Hours to pause after a fatal Gemini error (1–168) |
| `wai_exclude_selectors` | string | Newline-separated CSS selectors to strip when scraping article pages |
| `wai_last_run` | array | `{ timestamp: string, stats: { imported, skipped, errors, fatal } }` |
| `wai_activity_log` | array | Rolling log buffer, max 200 entries, newest first |
| `wbi_cron_secret` | string | 32-char token for REST endpoint authentication |

Transients:

| Key | TTL | Description |
|---|---|---|
| `wai_import_lock` | 900s | Concurrency lock — prevents overlapping runs |
| `wai_gemini_cooldown` | Configurable | Stores cooldown expiry timestamp when active |

Post meta:

| Key | Description |
|---|---|
| `wai_source_url` | Original RSS item URL — primary deduplication key |

---

## RSS reader (WBI_RSS_Reader)

### `fetch(string $feed_url, int $limit): array`

Makes an HTTP GET with a browser-style User-Agent (some feeds block generic bots). Parses the XML body with `simplexml_load_string()` using `LIBXML_NOCDATA`. Returns an array of item arrays.

Each item contains:

```php
[
    'title'       => string,
    'description' => string,   // Plain text, stripped of HTML
    'link'        => string,
    'date'        => string,   // pubDate as-is from feed
    'image'       => string,   // Primary image URL (empty string if none)
    'images'      => string[], // All image URLs found in the item
    'embeds'      => string[], // Normalized YouTube/Vimeo embed URLs
    'links'       => array,    // [ ['url' => string, 'text' => string], ... ]
    'category'    => string,   // First category name (empty if none)
    'categories'  => string[], // All category names
]
```

### Image extraction order

1. `<media:content url="...">` (namespace `media`)
2. `<media:thumbnail url="...">` (namespace `media`)
3. Regex fallback on raw XML for `<media:content>` and `<media:thumbnail>`
4. `<enclosure url="..." type="image/*">`
5. First `<img src="...">` found in `<content:encoded>` or `<description>`

Video thumbnail URLs (YouTube, Vimeo, Dailymotion, Twitch, JTVNW) are filtered out via `VIDEO_THUMB_HOSTS`.

Noise URLs matching `IMAGE_NOISE_PATTERNS` (logos, icons, favicons, ad pixels, trackers) are filtered silently.

### Description extraction

Prefers `<content:encoded>` (namespace `content`) over `<description>`. Converts `<br>` and `</p>` to newlines, then strips all HTML tags. Collapses 3+ newlines to 2. Strips common ad text lines (`Publicidad`, `Advertisement`).

### Embed extraction

Scans all HTML sources for `<iframe src="...">` tags. Normalizes:
- `youtube.com/watch?v=ID` → `youtube.com/embed/ID`
- `youtu.be/ID` → `youtube.com/embed/ID`
- `vimeo.com/ID` → `player.vimeo.com/video/ID`

Other hosts in the `ALLOWED_EMBED_HOSTS` list pass through unchanged. Unknown hosts are dropped.

### Article scraping (`fetch_article_assets`)

If the feed item has no embeds or fewer than 2 images, `WBI_Importer` calls `fetch_article_assets(url)` to scrape the original article page. This method:

1. GETs the page HTML
2. Isolates article content using `DOMXPath` queries (`<article>`, `.entry`, `<main>`)
3. Strips unwanted elements (nav, footer, aside, scripts, comments, ads)
4. Extracts `<img>` tags and `<iframe>` embeds from the cleaned HTML

This is an opt-in behavior controlled by `wai_exclude_selectors`: add CSS selectors to suppress elements before extraction.

---

## Gemini API wrapper (WBI_Gemini)

### `generate(array $data): array`

Returns `['title' => string, 'body' => string]`. Both are empty strings on any error.

### Request structure

```
POST https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent?key={api_key}
Content-Type: application/json
```

Key parameters:

| Parameter | Value | Notes |
|---|---|---|
| `temperature` | `0.8` | Enough creativity without hallucination |
| `maxOutputTokens` | `8192` | Upper bound — actual length is prompt-controlled |
| `responseMimeType` | `application/json` | Forces structured output |
| `responseSchema` | `{ title: string, body: string }` | Enforces field names and types |

### Prompt design

The prompt sends the article title, date, category, description, available embeds, and available external links. Key instructions to Gemini:

- Produce completely original Spanish content — no literal copying
- `title`: 40–70 characters, keyword-first, no clickbait, no HTML
- `body`: semantic HTML only (`<p>`, `<h2>`, `<h3>`, `<ul>`, `<strong>`, `<em>`, `<blockquote>`, `<iframe>`, `<a>`)
- No `<h1>` (WordPress already renders the post title as H1)
- Length adaptive: 350–500 words (light source), 500–700 (moderate), 700–1000 (abundant)
- No markdown, no em dashes, no AI disclosure phrases, no source URL

### Response parsing (`parse_response`)

1. Decode outer Gemini envelope JSON
2. Extract `candidates[0].content.parts[0].text`
3. Strip any residual ` ```json ``` ` markdown wrappers Gemini occasionally adds
4. Decode inner content JSON
5. Fallback: if inner JSON fails, try extracting `{...}` with regex
6. Clean title: strip HTML tags, trim `*#` markdown chars, replace em dashes with `: `
7. Return `['title' => string, 'body' => string]`

### Fatal HTTP codes

`[400, 401, 403, 429]` — these trigger the cooldown in `WBI_Importer`. Other non-200 responses (500, 503) are logged as transient errors and do not activate the cooldown.

---

## Import orchestrator (WBI_Importer)

### `run(): array`

Entry point. Returns `['imported' => int, 'skipped' => int, 'errors' => int, 'fatal' => int]`.

**Execution guards (checked before any work):**

1. Cooldown active? → return immediately with WARNING log
2. Lock transient set? → return immediately with WARNING log
3. Lock set → wrapped in `try/finally` to guarantee release

### `do_run(array $stats): array`

Internal method called inside the lock:

1. Validate API key and feed URL are configured
2. `load_existing_urls()` — bulk load all `wai_source_url` values into memory
3. `add_filter('wp_kses_allowed_html', ...)` — whitelist `<iframe>`, `<figure>`, `<figcaption>`
4. Fetch up to `WBI_FETCH_LIMIT` items from the feed
5. Loop items: skip duplicates, process up to `per_run` new items
6. On `fatal` result: activate cooldown and break loop immediately
7. `remove_filter` for kses
8. Update `wai_last_run` option

### `process_item(array $item): string`

Returns `'imported' | 'skipped' | 'errors' | 'fatal'`.

Flow:

```
is_duplicate()? → 'skipped'
fetch_article_assets() if needed (no embeds or < 2 images)
gemini->generate()
  → fatal HTTP code? → 'fatal'
  → empty result? → 'errors'
wp_insert_post() → 'errors' on WP_Error
update_post_meta(wai_source_url)
assign_category()
attach_featured_image()
insert_content_images()
ensure_embeds_present()
→ 'imported'
```

### Deduplication

`load_existing_urls()` runs one direct `$wpdb->get_results()` query at the start of each run and populates `$this->existing_urls` as a hash map `[url => post_id]`. `is_duplicate()` checks this map with `isset()` — O(1) per item. Newly imported URLs are added to the map immediately to prevent duplicates within the same run.

### Image sideloading (`sideload_image`)

Does not use `media_sideload_image()`. Instead:

1. `wp_remote_get()` with a browser User-Agent and 30s timeout
2. Detect extension from `Content-Type` header; fall back to URL path extension
3. `wp_tempnam()` to create a temp file
4. `file_put_contents()` the response body
5. `media_handle_sideload(['name' => basename, 'tmp_name' => $tmp], $post_id)`
6. `unlink()` temp file in both success and error cases
7. Sets `_wp_attachment_image_alt` from filename (dashes/underscores → spaces)

This approach bypasses `allow_url_fopen` restrictions that affect `media_sideload_image()`.

### Content image insertion (`insert_content_images`)

Downloads each content image, gets the attachment URL at `large` size, wraps in `<figure class="wp-block-image size-large"><img ...></figure>`, and inserts one image after every 2nd `</p>` tag in the post content. Uses `wp_update_post()` after building the final HTML.

### Embed validation (`validate_iframes`)

`preg_replace_callback` on all `<iframe>` tags in the generated HTML. Each `src` is checked against:
1. The list of embed URLs passed from the feed item
2. `ALLOWED_EMBED_HOSTS` list (YouTube, Vimeo, Dailymotion, Twitch)

Iframes with unknown sources are stripped silently.

### Category assignment (`assign_category`)

1. `get_term_by('name', $name, 'category')` — exact name match
2. If not found: `wp_insert_term($name, 'category')`
3. If `wp_insert_term` returns a `term_exists` error, extract the existing term ID from error data
4. `wp_set_post_categories($post_id, [$term_id], false)`

### Logging (`WBI_Importer::log`)

Static method. Prepends `[YYYY-MM-DD HH:MM:SS] [LEVEL] message` to the `wai_activity_log` array option. Trims to 200 entries. If `WP_DEBUG_LOG` is true, also calls `error_log()` with the `WP-Blog-Importer:` prefix.

---

## Admin panel (WBI_Admin)

Registered as a top-level menu (`add_menu_page`) with two submenus: **Configuración** and **Posts importados**.

### Settings form

Uses `options.php` + `settings_fields()` (WordPress native Settings API). This avoids all nonce-related "link has expired" issues that affect custom `admin-post.php` handlers for option saves.

Option group: `wbi_settings_group`

### Action handlers (admin-post.php)

Used only for non-option actions:

| Action | Handler | Description |
|---|---|---|
| `wbi_import_now` | `handle_import_now` | Runs `WBI_Importer::run()` immediately |
| `wbi_clear_log` | `handle_clear_log` | Empties `wai_activity_log` |
| `wbi_clear_cooldown` | `handle_clear_cooldown` | Deletes `wai_gemini_cooldown` transient |
| `wbi_reset_dupes` | `handle_reset_dupes` | Deletes all `wai_source_url` postmeta rows |

All handlers: `current_user_can('manage_options')` + `check_admin_referer(NONCE_ACTION)`.

### Hooks on option change

| Hook | Action |
|---|---|
| `update_option_wai_cron_frequency` | `WBI_Cron::reschedule($new)` |
| `update_option_wai_gemini_api_key` | `WBI_Importer::clear_cooldown()` |
| `update_option_wai_gemini_model` | `WBI_Importer::clear_cooldown()` |

### Posts subpage

Queries `wp_posts` joined with `wp_postmeta` (key `wai_source_url`) to list only imported posts. Supports:
- Full-text search (`s` parameter → `WP_Query`)
- Status filter (`post_status` parameter)
- Pagination (20 per page)

Shows columns: ID, title (with edit/view links), author, status badge, category, featured image indicator, source URL (truncated), date.

---

## Cron (WBI_Cron)

### Custom WP-Cron intervals

| Slug | Interval |
|---|---|
| `wai_every_30min` | 1800s |
| `hourly` | 3600s (WP built-in) |
| `wai_every_2hours` | 7200s |
| `wai_every_6hours` | 21600s |
| `wai_every_12hours` | 43200s |
| `daily` | 86400s (WP built-in) |

### `reschedule(string $new_frequency)`

Unschedules the existing `wai_import_cron_hook` event (if any) and schedules a new one with the given frequency. Called from admin on frequency option change.

---

## REST endpoint

Registered on `rest_api_init`:

```
GET /wp-json/wp-blog-importer/v1/run?secret={32-char-token}
```

**Permission callback (`wbi_rest_permission`):**  
Retrieves `wbi_cron_secret` from options. If empty, auto-generates and saves one, then returns `false` (first request always fails, forcing the admin to see the secret in the panel). Compares with `hash_equals()` to prevent timing attacks.

**Callback (`wbi_rest_run_import`):**  
Instantiates `WBI_Importer`, calls `run()`, returns stats as JSON with HTTP 200.

**Response example:**
```json
{ "imported": 3, "skipped": 2, "errors": 0, "fatal": 0 }
```

---

## Known issues and gotchas

**1. Cron hook name inconsistency**  
`wbi_activate()` and `wbi_deactivate()` reference `wai_import_cron_hook`. Verify this matches the hook registered in `WBI_Cron::init()`. A mismatch means the cron is scheduled but never runs, or is never cleaned up on deactivation.

**2. Debug log entries in production (class-rss-reader.php)**  
Lines 8–12 and 774–783 contain `error_log()` calls wrapped in `WP_DEBUG` guards that were added during development. They are harmless in production but should be removed before release.

**3. `wp_kses_post` strips iframes if filter is missing**  
`format_content()` calls `wp_kses_post()` at the end. The `kses_allow_embeds` filter is added at the start of `do_run()` and removed at the end. If `format_content()` is ever called outside this context (e.g. directly from a REST handler), iframes will be stripped. Consider passing the kses array directly to `wp_kses()` instead of relying on the filter.

**4. `sanitize_selectors` strips valid CSS**  
The regex `/^[a-zA-Z0-9_\-\.#\[\]="\' ]+$/` rejects selectors containing `>`, `+`, `:`, `,`. Valid selectors like `div.entry > .ad` or `.sidebar:not(.main)` are silently dropped. Expand the character class if complex selectors are needed.

**5. Article scraping is always-on**  
If a feed item has no embeds and fewer than 2 images, the importer makes an additional HTTP GET to the source article page. This is useful for image-rich sites but doubles the request count per item. Consider adding an admin toggle to disable scraping entirely.

---

## Version history

| Version | Notes |
|---|---|
| 1.1.0 | Structured Gemini JSON output, category assignment, inline image insertion, embed detection, server cron REST endpoint, cooldown system, concurrency lock, posts admin subpage |
| 1.0.0 | Initial release: RSS import, Gemini rewrite, featured image, WP-Cron, basic admin panel |

# WP Blog Importer

> WordPress plugin — Imports posts from any RSS feed and rewrites them with Gemini AI into original, natural-sounding Spanish articles.

**Author:** Rexdevai  
**Version:** 1.1.0  
**Requires:** WordPress 6.0+ · PHP 8.1+  
**License:** GPL v2 or later

---

## What it does

WP Blog Importer reads items from any RSS 2.0 feed and uses the Google Gemini API to generate completely original articles in Spanish. The output preserves all key facts (names, dates, titles, figures) but rewrites structure, tone, and phrasing from scratch — producing content that reads like it was written by a person, not a machine.

Posts are created as **drafts** for manual review before publishing. A server-side cron endpoint allows fully autonomous imports with no dependency on site traffic.

---

## Key features

**Import engine**

- Reads any standard RSS 2.0 feed — not tied to any specific site
- Duplicate detection via `wai_source_url` postmeta — each article is only ever imported once
- In-memory URL cache loaded at run start for efficient deduplication at scale
- Concurrency lock (transient-based) prevents overlapping import runs
- Configurable items per run (1–20)

**Gemini AI rewriting**

- Structured JSON output (`responseSchema`) guarantees a clean `title` + `body` split every time
- Adaptive length: Gemini adjusts article length to the information available in the source
- Semantic HTML output: `<p>`, `<h2>`, `<h3>`, `<ul>`, `<strong>`, `<blockquote>`, `<iframe>`
- Embed detection: YouTube/Vimeo iframes found in the feed are included in the generated article
- Automatic cooldown on fatal API errors (429, 401, 403, 400) — configurable pause duration

**Media handling**

- Featured image downloaded via `wp_remote_get` + `media_handle_sideload` (works even when `allow_url_fopen` is disabled)
- Additional inline images from the feed inserted between paragraphs automatically
- Video embeds validated against an allowlist of trusted hosts before insertion
- All image operations are non-fatal — post is created regardless of image success

**Category assignment**

- RSS `<category>` tags are read from each feed item
- Category is created automatically if it does not exist in WordPress
- Post is assigned to the category on import

**Admin panel**

- Top-level menu entry with dashicon (Blog Importer)
- Settings page: API key, model selector (with free-text custom model field), feed URL, items per run, post status, post author, cooldown hours
- Status panel: last run timestamp, per-run stats (imported / skipped / errors / fatal)
- Activity log with 200-entry rolling buffer, color-coded by level (INFO / WARNING / ERROR)
- Imported posts subpage with search, status filter, pagination, category, image status, and source URL
- "Import now" button for manual on-demand runs
- Cooldown banner with one-click reset when Gemini returns a fatal error

**Server cron (recommended)**

- REST endpoint: `GET /wp-json/wp-blog-importer/v1/run?secret={token}`
- Secret auto-generated on activation, displayed in the settings panel
- Works independently of site traffic — ideal for sites with `DISABLE_WP_CRON = true`
- Full crontab command shown in the panel, ready to paste into cPanel

---

## Installation

1. Upload the `wp-blog-importer/` folder to `/wp-content/plugins/`.
2. Activate from **WordPress → Plugins**.
3. Go to **Blog Importer → Configuration**.
4. Enter your Gemini API key (get one at [Google AI Studio](https://aistudio.google.com/app/apikey)).
5. Set your RSS feed URL and items per run.
6. Copy the crontab command from the panel into your server's cron scheduler.
7. Click **Import now** to test.

---

## Server cron setup

With `DISABLE_WP_CRON` active, add one of these lines to your crontab (cPanel → Cron Jobs):

```
# Every hour
0 * * * * curl -s "https://yoursite.com/wp-json/wp-blog-importer/v1/run?secret=YOUR_SECRET" >/dev/null 2>&1

# Every 30 minutes
*/30 * * * * curl -s "https://yoursite.com/wp-json/wp-blog-importer/v1/run?secret=YOUR_SECRET" >/dev/null 2>&1
```

The exact command with your secret is shown in the settings panel.

---

## Configuration options

| Option | Default | Description |
|---|---|---|
| Gemini API Key | — | Required. From Google AI Studio |
| Gemini Model | `gemini-2.0-flash` | Selector + free-text for any model |
| RSS Feed URL | — | Any RSS 2.0 feed |
| Items per run | `5` | 1–20. Each item = one Gemini API call |
| Post status | `draft` | draft / publish / pending / private |
| Post author | First admin | Any user with `edit_posts` capability |
| Cooldown hours | `24` | Pause after fatal Gemini error (1–168h) |
| Exclude selectors | — | CSS selectors to strip when scraping article pages |

---

## File structure

```
wp-blog-importer/
├── wp-blog-importer.php          Main file: constants, class loader, activation hooks, REST endpoint
├── includes/
│   ├── class-rss-reader.php      RSS fetch + XML parse, image/embed/category extraction
│   ├── class-gemini.php          Gemini API wrapper, prompt builder, structured JSON response parser
│   ├── class-importer.php        Orchestrates the full flow: RSS → Gemini → media → post → category
│   ├── class-cron.php            Custom WP-Cron intervals, cron hook registration
│   └── class-admin.php           Admin menu, settings registration, render, action handlers
├── uninstall.php                 Cleans all plugin options on deletion (posts are preserved)
└── readme.txt                    WordPress.org plugin readme
```

---

## Compatibility

- WordPress 6.0+
- PHP 8.1+ (uses `str_starts_with`, `str_contains`, named arguments, union types)
- No Composer, no npm, no external dependencies
- Compatible with LiteSpeed, Cloudflare, and servers with `DISABLE_WP_CRON = true`
- Designed to coexist with other plugins using similar prefixes — all classes and constants use the `WBI_` prefix

---

## Security

- REST endpoint protected by a 32-character secret token (auto-generated, stored in `wp_options`)
- All admin actions verified with `check_admin_referer()` and `manage_options` capability check
- Settings saved via WordPress native `options.php` + `settings_fields()` — nonce handled by WordPress core
- `wp_kses_post()` applied to all Gemini-generated HTML before insertion
- `<iframe>` sources validated against an explicit allowlist of embed hosts
- Image filenames sanitized with `sanitize_file_name()` before upload

---

## Credits

Developed by **Rexdevai** using WordPress best practices and AI-assisted development workflows. All product decisions, architecture, and feature design were defined by the author.

---

*[ES] Versión en español disponible en [README.es.md](README.es.md)*

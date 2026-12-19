# LynxChan PHP 8.2+ Port

A modular PHP 8.2+ (PDO MySQL + local disk storage) port of LynxChan that renders the attached `LynxChanFront-Placeholder-master` frontend **unmodified** via PHP `DOMDocument` / `DOMXPath` while preserving LynxChan's exact URL, form, and `/.api/*` JSON contracts.

## Requirements

- PHP 8.2+ with extensions: `pdo_mysql`, `dom`, `libxml`, `gd`, `fileinfo`, `mbstring` (optional: `imagick`, `ffmpeg` on `PATH` for video thumbnails)
- MySQL 8.0+ or MariaDB 10.6+

## Quick Setup

1. Create the MySQL database:
   ```bash
   mysql -u root -p -e "CREATE DATABASE lynxchan CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   ```

2. Configure `.env`:
   ```bash
   cp .env.example .env
   # Edit DB_DSN, DB_USER, DB_PASS, TRIPCODE_SECRET, and ADMIN_PASSWORD
   ```

3. Run the setup & seed CLI (creates all tables from `sql/schema.sql`, seeds a global admin with `role = 0`, and creates `/b/`):
   ```bash
   php bin/setup.php
   ```

4. Start the PHP development server:
   ```bash
   php -S 127.0.0.1:8080 router.php
   ```
   Open `http://127.0.0.1:8080/` (front page), `http://127.0.0.1:8080/b/` (default board), or `http://127.0.0.1:8080/login.html` (admin login).

### Apache Deployment

Point your VirtualHost `DocumentRoot` to `public/` and ensure `mod_rewrite` + `AllowOverride All` are enabled (`public/.htaccess` routes all requests through `public/index.php`).

## Architecture

- `public/index.php`, `router.php`, `public/.htaccess` — Single front controller
- `frontend/` — Unmodified `LynxChanFront-Placeholder-master` templates & static assets (served at `/.static/*`)
- `storage/media/` — Local SHA-256 deduplicated uploads (`<sha256>.<ext>` + `t_<sha256>.<ext>`, served at `/.media/*`)
- `sql/schema.sql` — Normalized InnoDB `utf8mb4` schema (`boards`, `threads`, `posts`, `files`, `post_files`, `users`, `sessions`, `bans`, `reports`, `captchas`, `filters`, `rules`, `banners`, `settings`, `board_volunteers`, `tripcodes`)
- `src/` — Modular backend:
  - `Db.php` — PDO MySQL prepared-statement wrapper
  - `Router.php` — URL routing, static/media serving, form & `/.api/*` JSON dispatch
  - `DomManipulator.php` — `templateSettings.json` loader and `DOMDocument`/`DOMXPath` template engine
  - `Markdown.php` — LynxChan markdown (`>>123`, `>greentext`, `[spoiler]`, `==redtext==`, `'''bold'''`, `''italic''`, `[code]`), word filters, and DES/SHA tripcodes (`#pass`, `##secure`, `#rs`)
  - `MediaOps.php` — Local storage, SHA-256 deduplication, GD/Imagick/ffmpeg thumbnails
  - `PostingOps.php` — Thread/reply creation, sage & bump limit, thread pruning, deletion & reporting
  - `AccountOps.php` — Registration, `password_hash`, `login`/`hash` session cookies, profile settings
  - `BoardOps.php` — Board creation, directory search/sorting, settings flags, volunteers, ownership transfer
  - `CaptchaOps.php` — PHP GD 6-char captcha generator (`/captcha.js`) and validator (`/.api/solveCaptcha`)
  - `Renderer.php` — HTML pages, LynxChan JSON (`1.json`, `res/<id>.json`, `catalog.json`), and RSS 2.0 (`index.rss`)

## Phase 2 & Phase 3 Features

### Overboard & Thread Archiving
- **Overboard URLs**: Default `/overboard/` (all indexed boards) and `/sfw/` (SFW indexed boards only), configurable via `global_settings` (`overboard`, `sfwOverboard`) or `config.php` (`overboard_uri`, `sfw_overboard_uri`).
- Each overboard serves `/<uri>/`, `/<uri>/1.json`, `/<uri>/catalog.html`, and `/<uri>/catalog.json`. Boards with the `unindex` flag are excluded; non-SFW boards are excluded from the SFW overboard.
- **Archives**: Staff can archive threads via `/archiveThread.js` (`/.api/archiveThread`), and boards with the `archive` setting auto-archive pruned threads. Archived threads remain readable at `/<board>/res/<id>.html` and `.json` while rejecting new replies, and are browsable/searchable at `/archives.js`.

### Media Management, Custom MIME Thumbs & Offense Records
- **Media Management** (global staff): `/mediaManagement.js` (paginated/filterable, orphaned filter), `/mediaDetails.js`, `/deleteMedia.js`, `/removeFiles.js`, `/unlinkSingle.js`, `/checkFileIdentifier.js`.
- **Custom MIME Thumbnails** (global admin): `/customThumbs.js`, `/createMimeThumb.js`, `/deleteMimeThumb.js` (served at `/.mime_thumbs/<file>` and automatically used by `MediaOps` for matching non-image/video MIME types).
- **Offense Records** (board/global staff): Every ban/warning placed via `BanOps` is automatically logged to `offenses` and viewable at `/offenseRecord.js?ip=...` or `/offenseRecord.js?boardUri=b&postId=123`.

### Posting Graphs & Scheduled Cron (`bin/cron.php`)
- Hourly posting totals are recorded in `post_stats` on every new thread/reply and rendered as PHP GD PNGs at `/graphs/<YYYY-MM-DD>.png` (indexed at `/graphs.js`).
- Run `bin/cron.php` periodically via crontab to prune expired captchas, bypasses, account tokens, sessions, and orphaned files in `storage/media/`, and refresh board stats and today's graph PNG:
  ```cron
  */15 * * * * /usr/bin/php /path/to/lynxchan-php/bin/cron.php >> /var/log/lynxchan-cron.log 2>&1
  ```

### Maintenance Mode
- Toggle `maintenance` in `/globalSettings.js`. When enabled, non-admin visitors receive HTTP `503` with `pages/maintenance.html` (and `maintenanceImage.png`), while `/login.html`, `/login.js`, `/.static/*`, `/captcha.js`, `/noCookieCaptcha.js`, and authenticated global admins continue to work normally.

### Account Lifecycle, No-Cookie Captcha & Languages
- **Account Emails**: `/requestAccountRecovery.js`, `/recoverAccount.js`, `/requestEmailConfirmation.js`, `/confirmEmail.js` render `frontend/templates/emails/{recoveryEmail,resetEmail,confirmationEmail}.html`. Set `MAIL_ENABLED=1` (and `MAIL_FROM`) in `.env` to send via PHP `mail()`; when disabled, rendered emails are logged to `storage/mail.log` for local testing.
- **No-Cookie Captcha**: `/noCookieCaptcha.js` and `/solveCaptcha.js` allow solving a captcha without cookies and copying the solved 24-char captcha ID.
- **Languages** (global admin): `/languages.js`, `/addLanguage.js`, `/deleteLanguage.js`.

### PHP Addon System (`addons/*/addon.php`)
- Addons live in `addons/<name>/addon.php` and are enabled by listing `<name>` in `config.php` (`enabled_addons`, empty by default) or `ENABLED_ADDONS=example` in `.env`.
- An addon returns an associative array defining optional hooks:
  - `beforePost(array $context): array` — inspect/modify post fields or throw an exception to reject a post.
  - `afterPost(array $context): void` — react after a thread or reply is created.
  - `beforeRender(string $pageKey, string $html): string` — transform rendered HTML before output.
  - `registerRoutes(): array` — map `<action>` keys to `callable(array $request): array` served at `/addon.js?addon=<name>&action=<action>`.
- See `addons/example/addon.php` for a working reference implementation.

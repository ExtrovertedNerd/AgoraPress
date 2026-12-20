# Changelog archive

Older AgoraPress releases, kept so the living [CHANGELOG.md](CHANGELOG.md) stays short.

Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

This file covers **0.3.14-beta** through **0.2.0-beta**. Current work lives in `CHANGELOG.md`.

## [0.3.14-beta] - 2026-10-31

Apache-safe root `.htaccess` and one-click update health probe. Schema `AP_DB_VERSION` **14** (unchanged); no telemetry by default.

### Package

- Beta package `0.3.14-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Fixed

- Shipped root `.htaccess` used an Apache `<If>` expression (`m~...~i`) that some Apache builds reject with `Cannot parse condition clause`, causing HTTP 500 on every path. Root `.htaccess` no longer contains `<If>`. SVG `Content-Security-Policy` and `nosniff` headers moved to `ap-content/uploads/.htaccess` inside `<IfModule mod_headers.c>` and `<FilesMatch "\.svg$">` (best effort). The same policy is in the SVG `location` of `docker/nginx.conf.example` (AP-033).
- The updater keeps an existing root `.htaccess` and an existing `ap-content/uploads/.htaccess`. When the package copy differs, it writes `.htaccess.ap-new` in that directory and logs a notice. After files and migrations, it probes the site with a short loopback GET of the home URL and `/ap-json/`. A 5xx restores the pre-update files and `.htaccess`, reports `rolled_back`, and leaves maintenance off. If the loopback cannot be reached, the update stands and a warning is recorded (AP-033).

## [0.3.13-beta] - 2026-10-31

Plugin zip install and upgrade (`AP_Plugin_Installer`). Own-account password and email changes require the current password. An administrator changing another user's password or email is recorded in `{prefix}activity_log`. Schema `AP_DB_VERSION` **14**; no telemetry by default.

### Package

- Beta package `0.3.13-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- `AP_Plugin_Installer::validate()` / `install()` / `restorePrevious()` / `latestBackup()` / `listInstalled()`, and `ap_validate_plugin_zip()` / `ap_install_plugin()` / `ap_restore_previous_plugin()` / `ap_list_installed_plugins()`
- `AP_Plugin_Install_Result` (`slug`, `name`, `version`, `previous_version`, `action` `installed`|`upgraded`|`restored`, `backup_path`, `activated`) or `AP_Plugin_Install_Error` (`code`, `message`)
- Options: `overwrite` and `activate` apply only as boolean `true`; optional `expected_sha256` is checked before anything is extracted
- Cap `install_plugins` (administrators only). Plugins → **Upload plugin (.zip)**: POST, multipart, nonce `plugin-upload`, file field `pluginzip`, checkbox **Activate after install**
- An existing slug is not replaced on the first POST. The screen shows the installed version and the new version; **Replace plugin** is a second POST (nonce `plugin-overwrite`)
- **Restore previous version** on a row when a backup exists (POST, nonce `restore-plugin_{slug}`). The current copy is backed up first
- Staging under `{content}/.ap-plugin-staging/`; backups under `{content}/.ap-plugin-backups/` (keep last **5**, filter `ap_plugin_zip_max_backups`). Nothing is extracted straight into the plugins directory
- Zip check is magic bytes, not the extension. Reject absolute paths, `..`, backslashes, drive letters, NUL bytes, symlinks, and special files. Entry-count and uncompressed-size caps reject bombs
- One top-level slug folder (main file `{slug}/{slug}.php`, or the only header PHP directly in that folder) or one flat `{slug}.php`, with **Plugin Name** and **Version**. A theme (`Theme Name` in `style.css` at the archive root or one directory down) or a core package is rejected
- Size cap default **20 MiB** (`ap_plugin_zip_max_bytes`); **5000** entries (`ap_plugin_zip_max_entries`); **128 MiB** uncompressed (`ap_plugin_zip_max_uncompressed_bytes`)
- Actions `ap_plugin_before_install` / `ap_plugin_after_install`, `ap_plugin_before_upgrade` / `ap_plugin_after_upgrade`, `ap_plugin_before_restore` / `ap_plugin_after_restore`, `ap_plugin_before_activate` / `ap_plugin_after_activate`, `ap_plugin_before_deactivate` / `ap_plugin_after_deactivate`
- Operator how-to: [docs/admin.md](docs/admin.md#plugin-zip-installer). Developer API: [docs/plugins.md](docs/plugins.md#plugin-installer)
- `{prefix}activity_log`: an administrator who changes another user's password or email on user-edit is recorded with actor id, target id, field name (`password` or `user_email`), UTC time, and IP. The password is not stored

### Changed

- Schema `AP_DB_VERSION` **14** (`{prefix}activity_log` for admin password and email changes on another user; the password is not stored)
- A plugin that was active stays active after upgrade or restore. If `activate` fails, the new files stay and the plugin is inactive; that failure does not restore the previous version
- A failed swap puts the timestamped backup back. There is no `php ap-cli plugin install`
- The Plugins screen calls `install()` and does not fire legacy `ap_plugin_installed`. `installFromZip()` / `handleUpload()` remain on the **40 MiB** `DEFAULT_MAX_BYTES` path

### Security

- Profile (`profile.php`) and Users → Edit of your own account require **Current password** (`current_password`, `autocomplete="current-password"`) to change the password or the email. Display name and the other profile fields save without it. The check is `AP_User::checkPassword()` (`password_verify`). The submitted value is not logged, echoed, or stored
- Missing current password: `Enter your current password to change your password or email.` Wrong current password: `Your current password is incorrect.` The rejected password and email stay as stored; other submitted fields still save. Nonce and capability checks are unchanged
- Failed checks use `AP_Rate_Limit` action `current_password`, per user id and per IP (default 5 failures / 15 minutes). Options `rate_limit_current_password_max`, `rate_limit_current_password_window`, and `rate_limit_current_password_lockout` (no ACP screen). Filter `ap_current_password_rate_limits`. Over the limit: `Too many attempts, try again in N minutes.` A successful check clears both counters
- An administrator with `edit_users` may set another user's password or email without that user's current password. Each such change is appended to `{prefix}activity_log` (actor id, target id, field `password` or `user_email`, UTC time, IP). The password is not stored. Editing your own row is not exempt and is not written to the log
- A successful own password change destroys that user's other sessions and remember-me tokens, rotates this session id, and keeps this browser signed in. An administrator reset of another user's password destroys all of that user's sessions. An email change does not, by itself, destroy sessions
- `AP_Account_Notice` emails the account on a password change. An email change notifies the old address and confirms the new one (`text/plain`; what changed, UTC time, and IP; no password and no reset key). Outbound mail that is disabled or not configured is skipped; the reason is logged and the account change stands
- Actions `ap_password_changed` and `ap_email_changed` (account user id, actor user id, context `self` or `admin`). Depth: [docs/security.md](docs/security.md#profile-re-authentication)
- REST HTTP Basic authentication uses the same login lockout as the sign-in form (`AP_Rate_Limit` action `login`, per IP and per identity). While the lockout holds, the password is not checked and the response is **429** (AP-001)
- SVG uploads are parsed with DOM. The element and attribute allowlist is applied to entity-decoded values. `javascript:`, `data:`, and `vbscript:` URLs are rejected, and `animate` / `set` that set `href` are rejected. Uploaded SVG is served with `Content-Security-Policy: script-src 'none'; sandbox` and `X-Content-Type-Options: nosniff` (AP-002)
- Password-protected posts do not put the body in feeds, Open Graph, Twitter, or the meta description, JSON-LD, search, or the sitemap (AP-003)

### Fixed

- REST HTTP Basic authentication now uses the login lockout. A locked client gets **429** and the password is not checked (AP-001)
- SVG uploads are parsed with DOM against an entity-decoded allowlist. `javascript:`, `data:`, and `vbscript:` URLs are blocked, as are `animate` / `set` `href` values. Uploads are served with `Content-Security-Policy: script-src 'none'; sandbox` and `X-Content-Type-Options: nosniff` (AP-002)
- Password-protected posts no longer leak the body in feeds, Open Graph, Twitter, or the meta description, JSON-LD, search, or the sitemap. Public text is `This post is password protected.` (AP-003)

## [0.3.11-beta] - 2026-09-15

Forum Move / Merge / Split UI, front Report, last-post recount. Schema `AP_DB_VERSION` **13**; no telemetry by default.

### Package

- Beta package `0.3.11-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- Topic toolbar **Move** (`ap_forum_move_topic`) when `move_topics` or `moderate_forum`; destination forums the actor can also moderate (not categories, not current)
- ACP Topics row **Move** + bulk **Move to…** (same destination rule)
- Topic toolbar **Merge** (`ap_forum_merge_topic`) into a topic the actor can moderate; ACP Topics bulk **Merge into…**
- Topic toolbar **Split** (`ap_forum_split_topic`): checkbox per post, new title, optional dest forum; original keeps ≥1 post
- **Report** on each post (`ap_forum_report_post`) when logged-in + `view_forum`; inserts `{prefix}reports` type `post`, status `open`

### Changed

- Schema stays `AP_DB_VERSION` **13** (no bump). No shadow / “moved from” stub topics
- `mergeTopics` retargets `{prefix}topic_subscriptions` source → target; duplicate `(user_id, target_id)` pairs are dropped
- One `AP_Forum::refreshForumLastPost($forumId)` on every delete / restore / move / merge / split / post-unapprove path
- Move keeps the same `topic_id` and slug; `{prefix}topic_subscriptions` stay on that id

### Fixed

- Board-index Last Post never prints a deleted topic: stale / missing / unapproved pointer recounts, then renders or shows empty
- Empty board (or only deleted / unapproved content) clears `last_post_id` / `last_topic_id` / `last_poster_id` / `last_post_time`
- Deleting a topic that is not last leaves the real last post in place
- Failed report insert does not claim success; guests cannot report; one open report per user per post

## [0.3.10-beta] - 2026-09-14

Spoilers, ACP author picker, topic email notify, `ap_comments_template()`. Schema `AP_DB_VERSION` **13**; no telemetry by default.

### Package

- Beta package `0.3.10-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- `[spoiler]` / `[spoiler=Label]` / `[spoiler title="Label"]` → `<details class="ap-spoiler">`; default label **Spoiler**; toolbar on post, page, comment, forum
- ACP **Author** `<select>` on Add New and Edit for posts and pages (`edit_others_posts` / `edit_others_pages`)
- Topic email notify: site option, user option, and per-topic Subscribe (all default **off**); `{prefix}topic_subscriptions`; `AP_Cron` worker; own rate bucket (`forum_notify_max_per_minute` default 4), not `rate_limit_mail`
- `ap_comments_template()` — theme `comments.php` or core fallback; no auto-inject

### Changed

- `AP_DB_VERSION` **13**. `topic_track` / `forum_track` stay unread tracking
- Insert and update persist `post_author` when the actor may set it
- Agora `single.php` calls `ap_comments_template()` (exactly one form)

### Fixed

- Closed spoiler body is unreadable; excerpts, feeds, Open Graph, search snippets, and forum last-post blurbs omit inner text
- Crafted author POST cannot assign an id the actor may not set
- Failed topic-notify send does not claim success and does not drop the subscription

## [0.3.9-beta] - 2026-09-13

Default category, Agora scheme preview, editor contrast. Schema stays `AP_DB_VERSION` **12**; no telemetry by default.

### Package

- Beta package `0.3.9-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Set as default** on Posts → Categories (`manage_categories` + nonce)
- Agora Theme Option `agora_visitor_color_preview` (default off): six-swatch header; pick is `?agora_scheme=` / cookie only, never writes `agora_color_scheme`
- Editor contrast: `.ap-editor` inherits `color-scheme`; `--ap-editor-*` with `Canvas`/`Field` fallbacks

### Changed

- `ensureDefaultCategory()` seeds Uncategorized only when no living default exists; it does not clobber a valid `default_category`
- Writing Default Post Category lists living ids only (no magic `0`). Uncategorized is deletable once it is not the default
- Public “Posted in” lists skip empty-name terms and omit the line when none remain

### Fixed

- Categories screen no longer re-locks Uncategorized as the default
- Failed delete of the current default (or last remaining category) uses an honest message
- Empty-name terms no longer print “Posted in , ,”
- Editor toolbar readable on `color-scheme: dark` pages without Agora CSS

## [0.3.8-beta] - 2026-09-09

Verification and password-reset emails include the full `{siteurl}/ap-admin/login.php` address. Schema stays `AP_DB_VERSION` **12**; privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.8-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Fixed

- **Mail action links:** `AP_Registration::loginActionUrl()` no longer short-circuits to `AP_Admin::url()`, which is path-only (`/ap-admin/login.php`) when `AP_SITEURL` is unset. Verification and reset messages now the `siteurl` option so the link is `{siteurl}/ap-admin/login.php?action=verifyemail|rp&…`.

## [0.3.7-beta] - 2026-09-09

SMTP mail, first-party register gate, reserved names, group-only forums, and the documentation pass for humans and Grok Bot. Schema stays `AP_DB_VERSION` **12**; privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.7-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- Settings → Mail, `wp_mail()` shim, Site Health, mail rate limit
- Register gate: `ap_hp`, ~3s fill, GET ticket; failed send keeps pending user
- Users: admin can activate a pending account
- Public reserved logins; ACP/CLI may still create them
- Action `ap_user_created` after `AP_User::create()`
- Operator guides: `docs/install.md`, `docs/updates.md`, `docs/rewrites.md`, `docs/cli.md`, `docs/admin.md`, `docs/forums.md`, `docs/roles.md`, `docs/rest.md`, `docs/security.md`, `docs/troubleshooting.md`
- Trusted-agent handbook `docs/bot_handbook.md` and lookup catalog `docs/features_and_functions.md`. `docs/README.md` is the only audience index (no `docs/index.md`)
- Agora blog lists and singles show linked categories

### Changed

- Root `README.md` Documentation table lists every topic guide
- Integrator docs tightened against 0.3.7-beta

### Fixed

- Installer creates `ap-content/uploads/` when missing

### Removed

- Site-specific plugins and themes other than default Agora (`ap-content/themes/agora/` only)

## [0.3.6-beta] - 2026-09-06

ACP Edit User loads the selected account, not the logged-in admin. No schema change (`AP_DB_VERSION` **12**); privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.6-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Fixed

- **ACP Edit User form:** `admin-header.php` assigned `$user` to the current admin, overwriting the target loaded in `user-edit.php`. Header now uses `$ap_admin_user`; Edit User keeps `$editUser` so fields show the selected user, not the logged-in administrator.

### Tests

- Edit-user form renders target login/email/id, not the actor; header include no longer clobbers a screen-local `$user`

## [0.3.5-beta] - 2026-08-14

Installer contrast, plugin zip install, Hall of Fame handshake, unified Agora desktop width. No schema change (`AP_DB_VERSION` **12**); privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.5-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Plugin zip upload:** Plugins screen installs a classic plugin from a `.zip` (`AP_Plugin_Installer`) — single-file or `folder/plugin.php`, optional overwrite, delete when inactive
- **Hall of Fame handshake:** Join writes a short-lived proof file; the project API fetches it to confirm domain control before listing the site

### Changed

- **Agora desktop width:** blog, pages, and forums share one shell (`--ap-max` 68rem) so the header/main/footer no longer jump between views

### Fixed

- **Installer dark mode:** form fields, buttons, and notices stay readable when the browser is in dark mode (no white text on a white field)

### Tests

- Plugin zip installer (folder + single-file, overwrite, path traversal); installer dark-mode CSS; Hall of Fame handshake client; Agora unified shell width

## [0.3.4-beta] - 2026-08-11

Site Icon (favicon pack) for Settings → General. No schema change (`AP_DB_VERSION` **12**); privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.4-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Site Icon (favicon pack):** Settings → General; option `site_icon` = attachment ID (`0` = none)
- **Derivatives on set/change:** PNG **32 / 180 / 192 / 512** plus multi-size `.ico` (GD or Imagick); previous pack cleaned on replace/remove
- **Front-end head tags:** `AP_Media::printSiteIconTags()` on `ap_head` when set (`rel="icon"` + `apple-touch-icon`); filter `ap_site_icon_meta_tags`
- **Developer docs:** `docs/site-icon.md` (admin flow, sizes, head output, hooks)

### Tests

- Option save/preserve/remove on General settings; site-icon generation/cleanup helpers; head tag output when set vs unset; rewrite leaves static root `favicon.ico` alone

## [0.3.3-beta] - 2026-08-10

Comment display and ownership: NBSP rendering, edit/delete own comments by role. No schema change (`AP_DB_VERSION` **12**); privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.3-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Fixed

- **Literal `&nbsp;` in comments:** visual editor often inserts non-breaking spaces; display escaped them to `&amp;nbsp;`. `AP_Content_Format::normalizeNbsp()` converts entities and Unicode NBSP to ordinary spaces on format and on comment insert/update.

### Added

- **Comment ownership caps:** `delete_own_comments` (Subscriber+), `edit_own_comments` (Author+); meta caps map by ownership; moderators keep full access via `moderate_comments`; `ensureDefaults()` merges caps on upgrade
- **Front-end edit/delete** on comments the viewer can manage (Agora / ZeroShits); **Admin** comment editor (`ap-admin/comment.php`)

### Tests

- NBSP normalization; role matrix for delete-own / edit-own / admin edit-all

## [0.3.2-beta] - 2026-08-10

Blog comment posting fix for logged-in users. No schema change (`AP_DB_VERSION` **12**); privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.2-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Fixed

- **Logged-in blog comments never saved:** handler called non-existent `AP_User::get()`; now uses `AP_User::getById()` / `ap_get_user_by('id', …)`. Guests were unaffected.
- POST exceptions redirect with `comment_error=server`; success distinguishes approved vs pending (`comment_ok=1` / `pending`); `comment_moderation` honored for logged-in users.

### Tests

- Logged-in form post regression; guest pending signal; `comment_moderation` holds inserts unless status forced.

## [0.3.1-beta] - 2026-08-09

Plugin admin pages in the Control Panel (registry + allowlisted router). No schema change (`AP_DB_VERSION` **12**); privacy posture unchanged (no telemetry by default).

### Package

- Beta package `0.3.1-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Plugin admin pages (ACP registry + router):** `ap_register_admin_page()` / `AP_Admin_Menu` allowlist; router `admin.php?page={id}` (capability gate, no arbitrary path includes); sidebar merge; Plugins **Settings** action; WP shims (`add_options_page`, etc.); docs in `docs/plugins.md`

### Changed

- Registered pages merge alongside hardcoded ACP entries; core menu items and module filters unchanged.

## [0.3.0-beta] - 2026-08-07

Schema `AP_DB_VERSION` **12** (topic type enum). Privacy posture unchanged: no telemetry by default; board stats are local DB aggregates only.

### Package

- Beta package `0.3.0-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Forum UI phpBB-parity** (board index + topic view): category columns, read/unread row classes, topic types (`standard` / `sticky` / `announcement` / `rules`), two-pane posts with author pane, first-unread jump, board footer totals, migration **12** type normalize/backfill, Agora theme markup/CSS, helpers/tests for stats and read markers

### Changed

- Forum read-tracking and stats helpers for board index aggregates; profile location/signature fields for author pane.

## [0.2.1-beta] - 2026-08-06

Schema `AP_DB_VERSION` **11**. Privacy posture unchanged: no telemetry by default; optional local analytics only.

### Package

- Beta package `0.2.1-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Forum likes & moderation UI:** thumbs-up; edit/delete own when ACL allows; mod soft-delete and lock; `like_count` + usermeta counters; migration **11** (`forum_post_likes`); `AP_Forum_Like` / `AP_Forum_Stats`
- **Theme Options Settings API:** `ap_theme_options_register`, `theme_mods_{stylesheet}`, `ap_get_theme_mod` / `ap_set_theme_mod` + WP shims

### Changed

- README and developer docs for schema v11, forum likes/moderation, Theme Options API.

### Fixed

- Forum post-count hooks re-register correctly after `ap_reset_hooks()`.

## [0.2.0-beta] - 2026-08-05

First public beta. Schema `AP_DB_VERSION` **10**. Privacy posture unchanged: no telemetry by default; optional local analytics only.

### Package

- Beta package `0.2.0-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Added

- **Local site analytics** (admin-only, privacy-respecting): opt-in (`analytics_enabled`, default **off**); retention (`analytics_retention_days`, default **90**); server-side pageview recorder on public GET/HEAD (no front-end JS/third-party); skips ap-admin, feeds, REST, bots, `manage_options` users, `DNT: 1`; migration **10**: `analytics_hits` + `analytics_daily`; cron prune; ACP **Tools → Analytics**
- **ap-cli `post`**: list / get / create / update from local `--file` paths only
- Default **Agora** theme header: guests see **Log in** (and **Register** when enabled)

### Changed

- Visual **WYSIWYG editor** for posts, pages, comments, forums; legacy Markdown/BBCode still converts on display
- Concise public docs; core updater no longer rewrites `install/` or `ap-config-sample.php` on disk
- Product README and developer docs refreshed for MVP surface

### Fixed

- Published posts showed raw markup instead of formatted HTML
- Default theme menus could render twice; long unbroken strings wrap; dark color schemes use scheme-matched editor fields

### Added (MVP surface)

**Forums**

- ACP **visibility & permissions** per forum by user level with presets + custom matrix (forum-only)

**Appearance & editor**

- **Additional CSS** on Appearance → Theme Options (`custom_css` on `ap_head`)
- **Visual | Text** mode switcher; media scale/crop (GD); max display width (Settings → Media)

**Install & ops**

- Web installer (`/install/`), CLI install (`php install/cli.php`), Docker Compose
- Config sample (`ap-config-sample.php`), table prefix `ap_`, multi-driver DB
- Release packaging (`bin/package-release.php`); one-click core update + version check (no site identity)
- `ap-cli` for options, plugins, themes, users, posts/pages, migrate, cache, cron, health
- Live-site install readiness: production hardening denies secrets, SQLite/DB downloads, and direct `ap-includes/` access

**CMS**

- Static Pages, Blog, Forum as independent modules
- Posts/pages, revisions, media, comments, taxonomies; shortcodes; content format
- Menus, widgets, feeds, sitemaps, Open Graph
- Default **Agora** theme (six schemes) + Classic WordPress Theme Compatibility Layer
- Hooks, plugins, Settings API, Options API (`AP_Options`), query (`AP_Query`)

**Forums**

- Hierarchy, topics/replies, attachments, groups & permissions
- Moderation (`AP_Forum_Moderation`), search, flood/spam guards, PMs, online/unread

**Admin & security**

- Responsive admin, roles/caps, users, Site Health
- Nonces, rate limits, privacy / personal data export & erase (`AP_Privacy`), i18n/RTL
- Object cache API; cron; transients; WXR + phpBB importers; REST (`/ap-json/`)
- Performance and accessibility basics (autoload priming, landmarks, contrast)
- GPLv2-or-later; no telemetry by default

**Tooling**

- PHPUnit (`phpunit.xml.dist`), PHPCS, PHPStan, pytest smokes under `tests/`
- Layout: `ap-admin/`, `ap-includes/`, `ap-content/`, `install/`, `docker-compose.yml`

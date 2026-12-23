# Changelog

Notable changes to AgoraPress. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Core version: `AP_VERSION` in `ap-includes/version.php` (currently **0.4.5-beta**).
The previous package line is (currently **0.4.4-beta**).

Older releases (**0.3.14-beta** through **0.3.9-beta**, and **0.3.8-beta** through **0.2.0-beta**) are in [CHANGELOG-archive.md](CHANGELOG-archive.md).

## [Unreleased]

### Added

### Changed

## [0.4.5-beta] - 2026-12-23

Unified Updates admin screen, Store theme previews, and 16 core fixes. Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.4.5-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).
- Exclude `.aider.*` scratch files from release zips.

### Added

- Unified **Updates** admin screen (`ap-admin/updates.php`) showing available core, theme, and plugin updates together with one-click **Update All**. The sidebar Updates entry stays hidden until at least one update is available.
- Admin **Add Themes** browser now renders safe HTTPS 4:3 theme preview thumbnails from the signed catalog with placeholder fallback and dark-mode styling.

### Fixed

- Post editor: honor Private, Draft, and Pending in the Status dropdown when clicking Update on live posts; reject empty and whitespace-only post passwords and invalid publish dates.
- Rewrite and sanitizer: resolve top-level pages properly under `/%postname%/` permalinks and preserve allowed hyphenated custom elements.
- Themes and admin polish: deduplicate symlinked theme aliases in the admin list, drop unsafe comment author URL schemes, fix duplicate Quick Draft and nonce IDs, improve login and archive headings, style admin 404, and apply dark-mode rules on installer pages.

## [0.4.4-beta] - 2026-12-19

Extension catalog fetch fix. Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.4.4-beta` (zip + SHA-256 + `version.json` under `dist/` via `bin/package-release.php`).

### Fixed

- Add Plugins and Add Themes could never load the catalog. The HTTPS transport for the
  extension catalog (`AP_Ext_Http::curlTransport`) returned an empty body, so every site showed
  "The catalog failed its signature check and was ignored" and no extension could be
  installed or updated from the catalog. Catalog and zip downloads now fetch correctly.

## [0.4.3-beta] - 2026-12-13

Alternate hosts. Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.4.3-beta` via `bin/package-release.php`.

### Added

- Settings > General **Alternate hosts** (option `alternate_hosts`): one install can
  answer on listed hosts such as a Tor onion or I2P name. Links, assets, logins,
  redirects and feeds follow the listed host; canonical, sitemaps and mail stay on the
  stored site URL. See `docs/install.md#alternate-hosts`.

### Security

- Only an exact plain `Host` match switches hosts; a spoofed Host gets the stored URL.

## [0.4.2-beta] - 2026-12-07

Extension catalog and REST permission fix. Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.4.2-beta` via `bin/package-release.php`.

### Added

- Add Plugins and Add Themes browse the official signed catalog and install an extension
  after its signature check. Installing never activates the extension.
- Official theme updates from the signed catalog keep a restorable backup
  and never switch the active theme.
- Search and tag filter, manual catalog refresh, and update-available links
  on the installed Plugins and Themes screens.

### Security

- REST routes with a missing or uncallable `permission_callback` are refused
  with 500 `rest_invalid_permission_callback` and logged.

## [0.4.1-beta] - 2026-11-30

Security patch. Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.4.1-beta` via `bin/package-release.php`.

### Security

- AP-095 (HIGH): logged-out visitors could read the body of a password-protected post, page
  or article on its single page. The single view now shows a password form; the right password
  sets the `ap_postpass` cookie (an HMAC, never the password). Comments,
  REST `/comments`, search and the page cache also respect the lock. No schema change.

## [0.4.0-beta] - 2026-11-23

Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.4.0-beta` via `bin/package-release.php`.

### Added

- Articles content type: a public `article` post type that reuses the post engine, with stable
  `/articles/{slug}/` permalinks (and `/articles/` plus `/articles/topic/{slug}/` listings) that
  stay non-dated even when blog permalinks use the date. Reading layout adds a table of contents
  with section anchors, a last-updated date, revision notes, series previous/next links, and
  topic assignment. ACP: Articles and Article Topics under Content.
- Articles is a core module (Settings > Modules), default on when the option is missing; new
  installs seed `ap_module_articles` to `1`. Articles counts toward the at-least-one-module
  rule. When off, article rewrite rules, public queries, Templates, ACP Articles / Article
  Topics / Article Settings, sitemap, and REST module exposure are hidden. Settings > Articles
  holds URL base slug, archive size, TOC, public display, and the default comment setting for
  new articles.

### Changed

## [0.3.16-beta] - 2026-11-20

Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.3.16-beta` via `bin/package-release.php`.

### Added

- Tools > Export (`ap-admin/export.php`): download the whole site as one JSON file. Needs `export` and `manage_options` plus a nonce. Password hashes, activation keys and secret-looking options and meta are left out; private messages are not exported. Word lists such as `moderation_keys` stay in.
- Member comment moderation (AP-J1): `comment_moderation_members` is `off`, `first_comment` (default), `all` or `links_heuristic`, with `comment_max_links` (default 2) and `moderation_keys`. Trusted roles skip the hold. Settings > Discussion has a new fieldset.
- Forum attachments in the new-topic and reply forms (AP-027). If a file is refused the post still saves and a warning says so; a post awaiting moderation keeps that message.

### Changed

- Default: a member's first comment is now held for moderation until one is approved (AP-J1).

### Security

- Redirects reject `//host`, `/\host`, encoded and control-character targets and fall back to the dashboard (AP-004).
- Topics in a hidden forum return 404 like the forum itself, except for forum managers (AP-006).
- `X-Frame-Options`, `nosniff` and `frame-ancestors 'self'` are sent on admin screens, before early front-end exits, and on 503 maintenance pages (AP-009).

## [0.3.15-beta] - 2026-11-20

Schema **14** (unchanged); no telemetry by default.

### Package

- Package `0.3.15-beta` via `bin/package-release.php`.

### Added

- Previews at `?p=ID&preview=true` for editors of the post; Preview button (AP-012).
- `comments_per_page` (default 50, 0 = all); Agora paginates with `?cpage=N` (AP-013).
- Plugin Delete runs `uninstall.php` with `AP_UNINSTALL_PLUGIN` defined, errors warn (AP-029).

### Fixed

- Scheduled posts publish when due (AP-010). Private posts show to their author and `read_private_posts` users (AP-011); never page-cached.
- Stricter media unlink path check (AP-028). Batched admin list lookups (AP-015).

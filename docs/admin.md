# Admin Control Panel (`/ap-admin/`)

This is the **operator map of `/ap-admin/`** for AgoraPress **`0.3.13-beta`**
(schema `AP_DB_VERSION` **13**). It describes the Control Panel **as built**:
screens grouped by task, the capability that gates each area, the voluntary
Hall of Fame handshake, and the unobtrusive donation link. It does **not**
invent screens, menus, or options.

The compact landing-page bullets are in
[`../README.md`](../README.md). This file is the operator depth guide. The
plugin zip **how-to** is [Plugin zip installer](#plugin-zip-installer). The
developer API (functions, options, error codes, hooks) and ACP
`ap_register_admin_page()` stay in [plugins.md](plugins.md). Roles and
meta-caps are in [roles.md](roles.md).

**Source (as built):** `ap-admin/` entry scripts, `ap-admin/admin-bootstrap.php`,
`ap-admin/includes/class-ap-admin.php` (`AP_Admin`),
`ap-admin/includes/class-ap-admin-post-edit.php` (`AP_Admin_Post_Edit`),
`ap-admin/includes/class-ap-posts-list-table.php`,
`ap-admin/includes/class-ap-admin-terms.php` (`AP_Admin_Terms`),
`ap-admin/includes/class-ap-admin-user-edit.php` (`AP_Admin_User_Edit`),
`ap-admin/edit-tags.php`, `ap-admin/options-writing.php`,
`ap-admin/options-forums.php`, `ap-admin/options-articles.php`, `ap-admin/forum-topics.php`,
`ap-admin/includes/class-ap-forum-topics-list-table.php`
(`AP_Forum_Topics_List_Table`),
`ap-includes/class-ap-forum-moderation.php` (`AP_Forum_Moderation`),
`ap-includes/class-ap-taxonomy.php` (`AP_Taxonomy`),
`ap-includes/class-ap-settings.php` (`AP_Settings`),
`ap-includes/class-ap-admin-menu.php` (`AP_Admin_Menu`),
`ap-includes/class-ap-plugin-installer.php` (`AP_Plugin_Installer`),
`ap-admin/includes/class-ap-admin-plugin-upload.php` (`AP_Admin_Plugin_Upload`),
`ap-admin/includes/class-ap-admin-plugin-restore.php` (`AP_Admin_Plugin_Restore`),
`ap-includes/class-ap-hall-of-fame.php` (`AP_Hall_Of_Fame`),
`ap-includes/class-ap-mail.php` (`AP_Mail`),
`ap-includes/class-ap-smtp.php` (`AP_SMTP`),
`ap-includes/class-ap-registration.php` (`AP_Registration`),
`ap-includes/class-ap-forum-notify.php` (`AP_Forum_Notify`),
`ap-admin/admin-header.php`, `ap-admin/admin-footer.php`.

There is **no** Gutenberg / block editor in the ACP, **no** paid marketplace,
and **no** paywall. Missing from this guide and from core
means **not in core**. Generic examples only (`example.com`). Do not document
private hosts, persona mailboxes, or live fleet inventory here.

---

## How the ACP works

The Control Panel lives at **`/ap-admin/`**. Pretty permalinks are not required
to reach it; the directory is a real folder of PHP entry scripts. After login,
the shell (`admin-header.php` / `admin-footer.php`) wraps every screen.

Every screen except `login.php` includes `admin-bootstrap.php`, which defines
`AP_ADMIN`, boots core, and (unless `$ap_admin_skip_auth`) calls
`AP_Admin::requireLogin()`. Logged-in ACP requests also:

1. Queue an **Update available** banner via
   `AP_Version_Check::maybeQueueAdminNotice()` (cached `version.json`; **no
   site identity** — [updates.md](updates.md)).
2. Fire `AP_Admin::fireAdminMenu()` **once** per request:
   `ap_admin_menu`, then the WordPress-compatible alias `admin_menu`. Plugins
   register pages here (`ap_register_admin_page()`).

ACP HTML sets `meta name="robots" content="noindex, nofollow"`.

| Rule | As built |
|------|----------|
| Login | Every screen except `login.php` requires a logged-in user with the `read` capability (`AP_Admin::requireLogin()`). Users with no role cannot enter. Failure **redirects** to `login.php` (not 403). |
| Screen cap | Each entry script then calls `AP_Admin::requireCapability(…)` (or a meta-cap on a row). Failure is HTTP **403**. |
| Unknown plugin page | `admin.php?page=` not in the `AP_Admin_Menu` allowlist → HTTP **404**. Body is the static string `The requested admin page was not found.` (never reflects the raw `?page=` value). The router never includes a filesystem path from query input. |
| Nonces | State-changing forms use HMAC tokens (`_ap_nonce` / `AP_Nonce`). The ACP does **not** use PHP `$_SESSION` CSRF for those forms — see [security.md](security.md). |
| Modules | Options `ap_module_static_pages`, `ap_module_blog`, `ap_module_forum`, and `ap_module_articles` hide related sidebar items and deny the matching screens (HTTP 403) when off. At least one module must stay on; Articles counts ([Settings → Modules](#settings)). |
| Menu | Sidebar items come from `AP_Admin::menuItems()`. Plugin pages registered with `ap_register_admin_page()` merge under Settings, Plugins, or Tools (empty `parent` → Plugins). Inactive plugins’ pages are omitted. |
| Session path | Login and the installer need a PHP `session.save_path` **writable by the php-fpm user**. A `770` directory the fpm user is not in fails CSRF / “security token” errors — [troubleshooting.md](troubleshooting.md). |
| Color mode | Header toggle cycles System / Light / Dark (`localStorage` key `ap_admin_color_mode`). Profile stores the same key as usermeta (`AP_Admin::COLOR_MODE_META`). The shell reads `data-ap-color-mode-pref` from that usermeta, then localStorage wins if set. Not a paywall. |

Not screens (chrome / loaders only): `admin-bootstrap.php`, `admin-header.php`,
`admin-footer.php`, `ap-admin/includes/`, `ap-admin/css/`.

### Router (`admin.php`)

**URL:** `/ap-admin/admin.php?page={id}` · **Cap:** the `capability` stored on
that `AP_Admin_Menu` row (default `manage_options`)

Pipeline as built (`AP_Admin::resolveRequestedAdminPage()`):

1. Login (bootstrap).
2. Sanitize `?page=` and look it up **only** in `AP_Admin_Menu`.
3. Unknown / empty / path-like slug → safe 404 (no callback, no include).
4. `AP_Admin::requireCapability()` on every render.
5. Header + registered callback + footer.

Canonical registration: [plugins.md](plugins.md#admin-pages-settings-screens-in-the-acp).
Operator pointer: [Plugin-registered ACP pages](#plugin-registered-acp-pages).

---

## Sign in

**URL:** `/ap-admin/login.php` (also `/ap-admin/` redirects here when logged
out). This screen skips the auth gate (`$ap_admin_skip_auth`).

`?action=` is an allowlist. Unknown values fall back to `login`. `resetpass` is
an alias of `rp`.

| `?action=` | What it does |
|------------|----------------|
| `login` (default) | Username or email (`log`) + password (`pwd`). Optional “remember me”. Nonce `admin-login`. Rate-limited (`AP_Rate_Limit`). Pending email verification is a distinct error: “Please verify your email address before logging in. If you did not receive the message, use Resend verification.” |
| `logout` | CSRF-protected (`log-out` nonce). |
| `register` | Shown only when option `users_can_register` is on (Settings → General). Nonce `admin-register`. Always-on hidden gate, optional visible CAPTCHA, reserved logins — [Public registration](#public-registration). If `require_email_verification` is on and `AP_Mail::send()` fails, the pending account is **kept** and the form does **not** print “check your email” as success. Copy: “Your account was created, but the verification email could not be sent.” The screen then switches to `resend` with the email prefilled. |
| `lostpassword` | Request a reset mail. Nonce `admin-lostpassword`. Unknown / pending accounts still show generic success so the form does not leak whether an address is registered. A real send failure is honest: “The password reset email could not be sent.” |
| `rp` / `resetpass` | Set a new password with the mailed key (24-hour HMAC; same expiry copy as verification mail). |
| `verifyemail` | Confirm a new account from the mailed link. Verification and reset messages include the absolute `{siteurl}/ap-admin/login.php?action=verifyemail|rp&…` address (not a path-only `/ap-admin/login.php`). |
| `resend` | Public **Resend verification** form (`login.php?action=resend`). Nonce `admin-resend`. Username or email. Always linked from the login and register screens when those screens render. Success copy is generic: “If a pending account exists for that username or email, you will receive a verification message shortly.” Unknown or already-active accounts use that same generic ok (no enumeration). A real `send()` failure is reported honestly and does **not** claim the mail went out. Public resend shares the `password_reset` IP rate-limit bucket and a 60-second per-account cooldown (`VERIFY_RESEND_COOLDOWN`). Logged-in visitors are sent to the dashboard (this action is not excepted). |

Already-logged-in visitors are sent to the dashboard except `verifyemail`
links. Registration, default role, reserved extras, CAPTCHA mode, and
“require email verification” live under [Settings → General](#settings), not
on a separate membership screen. Outbound From / SMTP is
[Settings → Mail](#mail).

There is **no** TOTP / 2FA in core.

### Public registration

Visible only when `users_can_register` is on. Options and the visible CAPTCHA
picker are Settings → General (`options-general.php`), Membership fieldset.

**Always-on** when the form is open (even if visible CAPTCHA is `off`):

| Check | As built |
|-------|----------|
| Honeypot | Field `ap_hp`, labeled Website, `aria-hidden`. Must stay empty. Also rejects a posted `website` field. |
| Minimum fill | ~3 seconds (`AP_Registration::MIN_FILL_SECONDS`) from the form ticket’s issue time. |
| Form ticket | Hidden `ap_form_ticket` issued on GET (30-minute TTL). A naked POST without a valid ticket fails closed. |

Those three failures share one generic error: “Could not complete registration. Please try again.” The form does not say which check failed.

**Visible modes** (`registration_captcha`; sanitizer allowlist `off` / `math` /
`guard`; unknown values collapse to `off`; existing sites stay on `off`):

| Mode | As built |
|------|----------|
| `off` | Default. No visible fieldset. Hidden gate still runs. |
| `math` | “Human check” fieldset. Arithmetic prompt; fields `captcha_answer` + `captcha_token`. |
| `guard` | Recommended-when-on. First-party checkbox card (`ap_guard_ack` = `1`) plus a signed token. Tiny JS proof-of-work (`ap-admin/js/register-guard.js`) is progressive enhancement. No-JS fallback: type a short code into `captcha_answer`. **No** Google, hCaptcha, or Turnstile widget in core. |

Hooks `ap_registration_captcha_mode`, `ap_registration_captcha_challenge`,
`ap_registration_verify_captcha`, and (for a plugin-supplied mode) action
`ap_registration_captcha_fields` stay as shipped — [hooks.md](hooks.md).

**Reserved logins** (public self-register only, case-insensitive). Locked
list in `AP_Registration::RESERVED_LOGINS` — the extras textarea cannot
remove these:

```
root, admin, administrator, administrators, adm, mod, moderator,
moderators, mods, webmaster, postmaster, hostmaster, support, security,
abuse, staff, superadmin, sysadmin, guest, nobody, noreply, no-reply,
www, mail, system, owner, ap-admin, agora, agorapress
```

Per-site extras: option `reserved_usernames` (textarea, one login per line).
Locked names typed there are dropped on save so the option stores extras
only. Plugins may **add** names with filter `ap_reserved_usernames`; locked
core names always remain after the filter. Public error for a reserved **or**
already-taken login: “That username is not available.” The form does **not**
say the name is reserved. Users → Add, Users → Edit, and
`php ap-cli user create` **may** create reserved names (`AP_User::create()`
does not enforce this list). New logins still collide case-insensitively
(`Silas` and `silas` are the same login); existing rows that already differ
only by case are not merged.

Verification and password-reset bodies are **text/plain**. The link expires
in 24 hours. If the message is missing, check the spam folder — the sending
server may be new. Configure transport on [Settings → Mail](#mail).
A pending account whose mail never arrived: public `resend`, or an
administrator **Resend verification** / **Activate account** on
[Users](#users).

---

## Dashboard

**Menu:** Dashboard · **URL:** `/ap-admin/index.php` · **Cap:** `read`

At a Glance (module-aware counts), Activity (recent posts/pages and comments),
and Quick Draft when the Blog module is on and the user can `edit_posts`
(POST `ap_dashboard_action=quick-draft`).

Administrators with `manage_options` who have not joined or dismissed Hall of
Fame see a voluntary join prompt here. Dismiss is POST
`ap_dashboard_action=hof-dismiss` (nonce `hall-of-fame-dismiss`); it stores
option `hall_of_fame_dismissed` and sends **no** data. The full join/leave UI
is [Settings → Hall of Fame](#hall-of-fame-handshake).

---

## Content

These items sit under the **Content** sidebar section. Blog/Pages items hide
when the matching module is off. Writing and Discussion **Settings** screens
also 403 with “The Blog module is disabled…” when Blog is off.

| Task | Menu | Cap | Notes |
|------|------|-----|-------|
| List / bulk-edit posts | Posts (`edit.php?post_type=post`) | `edit_posts` | Blog module. Status views, bulk trash/delete. Quick Edit can set Author when the actor has `edit_others_posts`. |
| Write / edit a post | Add New / Edit (`post-new.php`, `post.php`) | `edit_posts` / meta `edit_post` | Visual editor is classic WYSIWYG — [editor.md](editor.md). No blocks in core. Author `<select>` only with `edit_others_posts` — [Author](#author-posts-and-pages). |
| Revisions | `revision.php?post=` | meta `edit_post` / `edit_page` | List, restore, delete autosaves. Post type must support revisions. |
| List / bulk-edit pages | Pages (`edit.php?post_type=page`) | `edit_pages` | Static Pages module. Hierarchical. Quick Edit can set Author when the actor has `edit_others_pages`. |
| Write / edit a page | `post-new.php?post_type=page`, `post.php` | `edit_pages` / meta `edit_page` | Author `<select>` only with `edit_others_pages` — [Author](#author-posts-and-pages). |
| Categories | Categories (`edit-tags.php?taxonomy=category`) | `manage_categories` | Blog module. Default badge, **Set as default**, delete rules: [Default post category](#default-post-category). |
| Tags | Tags (`edit-tags.php?taxonomy=post_tag`) | `manage_categories` | Blog module. No default-category badge or **Set as default**. |
| Comments | Comments (`edit-comments.php`) | `moderate_comments` | Views: All / Pending / Approved / Spam / Trash. Bulk + row: approve, spam, trash, delete. |
| Edit one comment | `comment.php?c=` | meta `edit_comment` | Screen map lists `read`; the entry script then requires `edit_comment` on that row. Own comments with `edit_own_comments`, or any with `moderate_comments`. Only moderators may change approval status here. |
| Media library | Media (`upload.php`) | `upload_files` | List, upload (drag-and-drop), bulk delete. Files land under `ap-content/uploads/`. |
| Edit one attachment | `media.php` | `upload_files` | Title / caption / alt. |
| Add New Media | `media-new.php` | `upload_files` | Redirects to the library upload panel (`upload.php#ap-media-upload`). |

Site Icon is **not** a Media screen. It lives on Settings → General
([site-icon.md](site-icon.md)).

---

## Author (posts and pages)

**Screens:** Add New / Edit (`post-new.php`, `post.php`) for **posts** and
**pages**; Quick Edit on Posts / Pages (`edit.php`, POST `action=quick_edit`).
**Cap to see and set:** `edit_others_posts` (posts) or `edit_others_pages`
(pages). There is **no** new capability.

**Source:** `ap-admin/includes/class-ap-admin-post-edit.php`
(`AP_Admin_Post_Edit`), `ap-admin/includes/class-ap-posts-list-table.php`,
`AP_Admin::editOthersCapabilityForPostType()`.

The sidebar metabox is titled **Author** (`ap-metabox-author`). The control
is `<select name="post_author" id="post_author">`. Authors editing their
own post do **not** have `edit_others_posts` / `edit_others_pages` and do
**not** see the field. Contributors without those caps never see it either.

| Rule | As built |
|------|----------|
| Who sees it | Logged-in actors for whom `AP_Admin_Post_Edit::canAssignAuthor()` is true (`edit_others_posts` or `edit_others_pages`). |
| Options | Living, active users (`user_status` = 0) who can **own** that type: `edit_posts` for posts, `edit_pages` for pages (`authorCandidates()`). Label is display name, else login, else the numeric id. Ordered by display name. Pending verification and forum-banned accounts are omitted. Deleted users are not in the table and do not appear. |
| Current author | Stays in the `<select>` even if that account is inactive or lost the ownership cap, so Edit can keep the selection. |
| Add New | Insert persists the posted id when the actor may assign a living owner of that type. Otherwise the logged-in user. |
| Edit | Update persists the posted id when allowed. Otherwise the existing `post_author`. An empty author column is elevated to the logged-in user. The save path does **not** unset `post_author` when one already exists. |
| Crafted POST | A missing field, a non-digit string, an array, id `0`, an unknown id, a pending/banned account, or a user who cannot own that type is ignored. Create falls back to the logged-in user; update keeps the existing author. |
| Quick Edit | Same assignment rules. Row action **Quick Edit**; no-JS opens `?quick_edit={id}`. POST `action=quick_edit`, nonce `quick-edit-{id}`. Title and status always; Author only when the actor may assign. Does not rewrite content, taxonomies, or page attributes. |
| CLI | `php ap-cli post update --author=` — [cli.md](cli.md). Same living-owner rules; missing / ineligible ids leave the current author unchanged. |

Not this picker: forum **topic-starter** reassignment (Topics list Author
is a display column), comment author on `comment.php` (`comment_author` is
the commenter’s display name), or media owner.

Generic examples only (`example.com`). Do not name private hosts, persona
mailboxes, or live fleet inventory here.

---

## Default post category

**Screens:** Posts → Categories (`edit-tags.php?taxonomy=category`) and
Settings → Writing (`options-writing.php`). **Caps:** `manage_categories`
(Categories) · `manage_options` (Writing). Writing 403s when Blog is off
(“The Blog module is disabled…”). Categories is a Content menu item that
**hides** when Blog is off; `edit-tags.php` itself does not repeat that
module 403.

**Source:** `ap-includes/class-ap-taxonomy.php` (`AP_Taxonomy`),
`ap-admin/includes/class-ap-admin-terms.php` (`AP_Admin_Terms`),
`ap-admin/edit-tags.php`, `ap-admin/options-writing.php`,
`AP_Settings::sanitizeDefaultCategory()`.

The default is a **setting**, not a holy slug. Option `default_category`
stores a **living category term id**. There is **no** magic `0`.
Uncategorized (slug `uncategorized`) is a **seed** created when no living
default exists. It is **not** immortal: once another category is the
default, Uncategorized is a normal term and **can** be deleted. Rename in
place stays allowed.

`AP_Taxonomy::ensureDefaultCategory()` may create that seed and may set
`default_category` only when the stored value is `0`, empty, or a dead
term. It does **not** overwrite a valid `default_category` that already
points at a living category. Categories and Writing both call it on load,
so visiting Posts → Categories after changing Writing does **not** re-lock
Uncategorized.

| Rule | As built |
|------|----------|
| Current default | Cannot be deleted. List hides the row checkbox and **Delete** link. |
| Last remaining category | Cannot be deleted (even if `default_category` points at a missing id). Enforced in `AP_Taxonomy::deleteTerm()`. The list hides **Delete** only on the **current default**; a last-remaining row that is not that default may still show Delete and then fail with the generic `error` notice (“Something went wrong. Please try again.”). |
| Uncategorized | Deletable once it is not the stored default. |
| Orphan posts | Posts that would be left with no category are reassigned to the **new** default (`deleteTerm`). |
| Promote | `AP_Taxonomy::setDefaultCategory()` writes a living term id. The previous default stays in the list and becomes deletable. |

### Categories list (`edit-tags.php`)

GET actions: row **Delete** (`action=delete`) and **Set as default**
(`action=set-default`). Bulk delete is POST (`action=delete`, nonce
`bulk-tags`). Tags (`taxonomy=post_tag`) have none of this chrome.

| Piece | As built |
|-------|----------|
| **— Default** | Badge on the current default row only (`<span class="ap-muted">— Default</span>`). |
| **Set as default** | Row action on every **non-default** category. GET `action=set-default` + `tag_ID`. Nonce `set-default-tag-{id}`. Cap `manage_categories`. Success notice: “Default category updated.” (`message` `default_category_set`). |
| Hidden Delete | Copy on the default row: “This is the default category. Set another category as default first.” plus a link to [Settings → Writing](#settings) (`options-writing.php`). |
| Failed delete | Row URL or bulk of the current default uses that **same** copy (`message` `default_category_delete_blocked`) — not “Could not delete the term.” and not the generic “Something went wrong. Please try again.” |
| Confirm | Native `confirm()` (not a modal) when deleting a **non-default** category that has posts: “N posts will move to {default name}.” `N` is the term count. Empty when the count is 0. |

### Writing (`options-writing.php`)

Nonce group `writing`. Save: `AP_Options::updateWritingSettings()`.

| Field / option | As built |
|----------------|----------|
| Default Post Category (`default_category`) | `<select>` of **living** categories only (name order, up to 200). Each `<option value="{term_id}">`. **No** `<option value="0">` and **no** “— Uncategorized / site default —” sentinel. Saving persists a living term id (`AP_Settings::sanitizeDefaultCategory()`). Posted `0` or a dead id resolves through `ensureDefaultCategory()` and does **not** clobber a living default already stored. |
| On load | If the stored value is `0` / missing / dead, Writing calls `ensureDefaultCategory()` (creates the Uncategorized seed if needed) and **persists** that id so the `0` trap cannot reopen. |
| Convert emoticons (`use_smilies`) | Checkbox. Default on. |
| Allow comments on new posts (`default_comment_status`) | `open` / `closed`. |

A finished install runs `ensureDefaultCategory()` after seeding options, so
the stored id is already the Uncategorized term. Raw option writes, older
rows, or a dead id can still leave `0` / empty / missing; the next
Categories or Writing load (or a Writing save) resolves that to a living
id so the `0` trap cannot reopen.

---

## Forums

Visible only when the Forum module is on (`ap_module_forum`). Operator depth
for hierarchy, topic types, likes, ACL, PMs, and module-off behaviour:
[forums.md](forums.md). Module-off on these screens is HTTP 403:
“The Forum module is disabled. Enable it under Settings → Modules.”

| Task | Menu | Cap | Notes |
|------|------|-----|-------|
| Forum tree | Forums (`forums.php`) | `manage_forums` | Categories and forums; bulk delete. |
| Create / edit a forum | `forum-edit.php` | `manage_forums` | Per-forum visibility (`forum_access_level`): Public, Members only, Read only (members), Moderators only, Administrators only, **This group only** (`group_only`, named non-system groups + administrators), or Custom (Guest / Registered / Moderator / Administrator matrix). Depth: [forums.md](forums.md). Forum ACL is never applied to blog posts or pages. |
| Topics | Topics (`forum-topics.php`) | `moderate_forums` | Lock, sticky, approve, trash, restore, delete. Row **Move** / bulk **Move to…**, bulk **Merge into…**. **No** split on this screen. Topic types: `standard` / `sticky` / `announcement` / `rules`. Depth: [Topics (move and merge)](#topics-move-and-merge). |
| Moderation queue | Moderation (`forum-moderation.php`) | `moderate_forums` | Pending topics/posts and reports. |
| Groups | Groups (`forum-groups.php`) | `manage_forums` | Named groups and membership; used with per-forum ACL. |

Site-wide forum defaults (guests, attachments, flood, search, online/unread,
PMs, signatures, **Allow topic email notifications** (default off), spam) are
**Settings → Forums** (`options-forums.php`, cap `manage_options`), not the
Forums menu. Depth for that checkbox:
[Topic email notifications](#topic-email-notifications). Not on that screen
(CLI only — [cli.md](cli.md) / [forums.md](forums.md)):
`forum_attachment_max_per_post`, `forum_attachment_user_quota`,
`forum_online_window`, `forum_notify_max_per_minute` (default **4**).

---

## Topics (move and merge)

**Screen:** Topics (`forum-topics.php`) · **Cap:** `moderate_forums` ·
**Module:** Forum must be on (otherwise HTTP 403: “The Forum module is
disabled. Enable it under Settings → Modules.”).

**Source:** `ap-admin/forum-topics.php`,
`ap-admin/includes/class-ap-forum-topics-list-table.php`
(`AP_Forum_Topics_List_Table`). The screen calls
`AP_Forum_Moderation::moveTopic` and `AP_Forum_Moderation::mergeTopics`.
Front toolbar Move / Merge / Split: [forums.md](forums.md#moderation).
Last-post recount: [forums.md](forums.md#last-post).

Help copy on the screen: “Moderate topics across all forums: lock,
sticky, move, merge, soft-delete, approve.” Filters: `topic_status`
(`all` / `open` / `locked` / `pending` / `sticky` / `deleted`) and
`forum_id`. The UI **calls** `moveTopic` / `mergeTopics`; it does not
reimplement them. There is **no** split control here and **no** row
**Merge** (bulk **Merge into…** only). No shadow / “moved from” stub.

| Piece | As built |
|-------|----------|
| Screen cap | `moderate_forums` (`AP_Admin::requireCapability()`). |
| Row nonce | `topic-{action}-{id}` (`_ap_nonce` or `_wpnonce`). Move uses `topic-move-{id}`. |
| Bulk nonce | `bulk-forum-topics` (`_ap_nonce`). Top toolbar `action`; bottom `action2`. |
| Deleted view | Bulk **Restore** / **Delete permanently** only. **No** **Move to…** / **Merge into…**. |
| Pending view | **Approve**, **Move to…**, **Merge into…**, **Soft-delete**. |
| Other views | Lock / Unlock / Make sticky / Remove sticky, then Move / Merge when listed, then Approve / Unapprove / Soft-delete / Delete permanently. |

### Row Move

GET `action=move` + `topic` (alias `t`) without `dest_forum_id` runs
`prepareRowMovePicker()` and stays on the list with a destination
picker (`class="ap-topic-move-picker"`). POST of a **scalar** `topic`
id (not an array) with `action=move` runs `processRowAction()`.

| Rule | As built |
|------|----------|
| Row link | **Move** when `AP_Forum_Moderation::listMoveDestinations()` for that topic’s forum is non-empty. URL `forum-topics.php?action=move&topic={id}` plus nonce `topic-move-{id}`. |
| Picker | Title **Move topic**. `<select name="dest_forum_id" id="ap-topic-move-dest" class="ap-move-dest" required>` (placeholder “Select forum”). Submit **Move**; **Cancel** returns to the list. Hidden `action=move`, `topic`, `_ap_nonce`. |
| Destination list | `listMoveDestinations($actorId, $fromForumId)`. Forums the actor can **moderate**; omits categories, link boards, and the topic’s current forum. Hidden forums the actor can moderate stay listed. |
| Source cap | `userCanMoveTopic()`: `move_topics` or `moderate_forum` on the source. |
| Success | Stays on Topics. Notice `topic_moved`: “Topic moved.” Same `topic_id` and slug. `{prefix}topic_subscriptions` stay on that id. No shadow row. |
| Counters | `moveTopic` recounts last-post on source and destination (`AP_Forum::refreshForumLastPost`). |
| Refused | Deleted topic: “Deleted topics cannot be moved.” No dest forums: “No destination forums available.” Missing `dest_forum_id` on POST: “Please choose a destination forum.” Category, current forum, or dest the actor cannot moderate: the move fails (generic “Could not update the topic.”). |

### Bulk Move to…

`processBulkAction()`. Shown when `listMoveDestinations()` for the
current `forum_id` filter (or `0` on All) is non-empty. A forum filter
with no other moderateable forum hides **Move to…**.

| Rule | As built |
|------|----------|
| Action | Bulk value `move`, label **Move to…**. |
| Fields | Top: `dest_forum_id` (`class="ap-move-dest"`). Bottom: `dest_forum_id2`. Label **Destination**; placeholder “Select forum”. `action2=move` prefers `dest_forum_id2`. |
| Missing dest | “Please choose a destination forum.” |
| Per row | Same destination rule as row Move. A topic already in the dest, deleted, or lacking source/dest cap is skipped (`Could not apply “move” to topic #{id}.`). |
| Success | Stays on Topics. Notice `bulk_topic_moved`: “Selected topics moved.” Same `topic_id` and slug; subscriptions stay; no shadow row. |

### Bulk Merge into…

`processBulkAction()`. Shown when `listMergeTargets($actorId, 0)`
returns **at least two** topics. There is **no** row **Merge**.

| Rule | As built |
|------|----------|
| Action | Bulk value `merge`, label **Merge into…**. |
| Fields | Top: `target_topic_id` (`class="ap-merge-target"`). Bottom: `target_topic_id2`. Label **Merge into**; placeholder “Select topic”. Options `{title} — {forum_name}` (empty title `(no title)`). `action2=merge` prefers `target_topic_id2`. |
| Target list | `listMergeTargets($actorId, 0)`: topics in forums the actor can moderate; omits deleted topics and shadow `moved` rows. Newest last-post first, capped at **100**. Passing `0` lists every mergeable topic (ACP bulk target list). |
| Source / dest cap | `userCanMergeTopic()`: `moderate_forum` on the source forum and on the target’s forum. |
| Target also checked | Skipped (it is the survivor). Need at least one other selected topic. |
| Missing / dead target | “Please choose a topic to merge into.” (also when the target is deleted or `moved`). |
| Dest cap | “You cannot merge into that topic.” |
| Only the target | “Select at least one topic besides the merge target.” |
| Success | `mergeTopics` moves every post onto the target and **deletes** the source row (not a soft-delete). `{prefix}topic_subscriptions` source → target; duplicate `(user_id, target_id)` pairs are dropped. No shadow row. Last-post recounted on source and destination forums. Redirects to the target topic URL with front notice `topics_merged` (“Topics merged.”). Does **not** stay on Topics for a successful merge. |
| ACP notice map | `topics_merged` → “Topics merged.” (used if the front redirect URL cannot be built). `bulk_topic_merged` (“Selected topics merged.”) is registered on `AP_Admin` and is **not** the bulk-merge `message_key`. |

Not this screen: topic-view **Split** (`ap_forum_split_topic`),
topic-view **Report**, or an ACP “rebuild last post” button.

Generic examples only (`example.com`). Do not name private hosts,
persona mailboxes, or live fleet inventory here.

---

## Appearance

| Task | Menu | Cap | Notes |
|------|------|-----|-------|
| Themes | Themes (`themes.php`) | `switch_themes` | List, activate, zip upload (`install_themes`, nonce `theme-upload`, POST `ap_theme_action=upload`, file `themezip`), delete. Classic PHP themes with a `Theme Name` header in `style.css`. Block / FSE packages are rejected — [compatibility.md](compatibility.md). Zip max **40 MiB** (`AP_Theme_Installer::DEFAULT_MAX_BYTES`), also bounded by PHP upload limits. `ZipArchive` required. |
| Theme Options | Theme Options (`theme-options.php`) | `edit_theme_options` | Core always offers Additional CSS. The default Agora theme also exposes color schemes. Themes register extra fields on `ap_theme_options_register` — [themes.md](themes.md). |
| Menus | Menus (`nav-menus.php`) | `edit_theme_options` | Pages / posts / categories / forums / useful links / custom URLs; assign to theme locations. |
| Widgets | Widgets (`widgets.php`) | `edit_theme_options` | Assign built-in widgets (Text, Recent Posts, Categories, Search, Pages, Navigation Menu) to theme sidebars. If the theme registered none, the screen seeds `sidebar-1` (Primary Sidebar) and `footer-1` (Footer). |

There is **no** theme file editor (`theme-editor.php`) in core.

---

## Plugins

**Menu:** Installed Plugins · **URL:** `/ap-admin/plugins.php` · **Cap:**
`activate_plugins`

Lists plugins under `ap-content/plugins/` that have a **Plugin Name** header.
Activate / deactivate / delete use GET + nonce
(`activate-plugin_{basename}` / `deactivate-plugin_{basename}` /
`delete-plugin_{basename}`). Must-use plugins in
`ap-content/mu-plugins/` load always and **cannot** be deactivated here.

An active plugin that registered an ACP page with a `plugin` basename gets a
**Settings** link → `admin.php?page={id}`.

**Menu:** Add Plugins · **URL:** `/ap-admin/plugin-install.php` · **Cap:**
`install_plugins`

Browses official plugins from the signed catalog. Install goes through
`AP_Ext_Installer` (`ap-includes/class-ap-ext-installer.php`) only after the
download hash and signature verify. That install never activates the plugin.
Activate it on Installed Plugins (`plugins.php`). A download that fails those
checks installs nothing.

Zip upload, replace confirmation, restore, and delete:
[Plugin zip installer](#plugin-zip-installer). Developer API (functions,
options, error codes, hooks): [plugins.md](plugins.md#plugin-installer).
Integrator pages (`ap_register_admin_page`, headers, MU-plugins):
[plugins.md](plugins.md#admin-pages-settings-screens-in-the-acp).

There is **no** paid marketplace and **no** plugin file editor
(`plugin-editor.php`) in core.

---

## Add Plugins and Add Themes

**Menu:** Add Plugins · **URL:** `/ap-admin/plugin-install.php` · **Cap:** `install_plugins`
**Menu:** Add Themes · **URL:** `/ap-admin/theme-install.php` · **Cap:** `install_themes`

Both screens read the signed catalog published under
`ExtrovertedNerd/AgoraPress-Extensions`. `AP_Ext_Catalog_Store` checks
`catalog.json` with minisign (PHP sodium). Option `ext_catalog_high_water`
stores the newest `generated_at` and the catalog sha256. A saved catalog
older than 7 days is too old to install from. A failed refresh waits
10 minutes before the next try.

**Refresh catalog** posts nonce `ext-refresh-catalog`. It skips the 12-hour
cache. A manual refresh still waits those 10 minutes after a failed try, and
sends no new request while that backoff applies. The notice is: The catalog
was checked recently after a failed refresh. Try again in a few minutes. A
successful refresh says: The catalog was refreshed. When a fetch time is
known, the screen shows Last checked as `Y-m-d H:i` UTC. Otherwise it says:
The catalog has not been fetched yet.

Search is the query `s` (trimmed, at most 100 characters) against the name,
slug, description, and tag slugs. The tag filter is the query `tag` (one tag
slug). Both are GET parameters on these two screens. An empty query `s` or
an empty query `tag` leaves that filter off. A search or tag with no rows
keeps the toolbar and says `No plugins match that search.` or
`No themes match that search.`

Install posts nonce `ext-install_plugin_{slug}` or `ext-install_theme_{slug}`.
A newer official plugin posts nonce `ext-update_plugin_{slug}`.
A newer official theme posts nonce `ext-update_theme_{slug}`.
`AP_Ext_Installer` (`ap-includes/class-ap-ext-installer.php`) checks the
download hash and signature, then calls the existing plugin or theme
installer. That install never activates the extension. Activate a plugin on
Installed Plugins and a theme on Themes. A theme update never switches the
active theme. The previous theme is kept under `.ap-theme-backups`.

Installed Plugins and Themes show an Update available badge and a View update
link to the official catalog card (`plugin-install.php?s={slug}#ap-ext-{slug}`
or `theme-install.php?s={slug}#ap-ext-{slug}`) when a newer signed version is
listed, the catalog loaded and is not older than 7 days, and the user can
install that type. Must-use plugins and the `agora` theme are not badged.
Those screens do not post the update.

Private extensions are not in this catalog. Install those from the zip
upload on Installed Plugins or Themes.

---

## Users

Edit User loads the **selected** account (`user-edit.php?user_id=`). A missing
or unknown id redirects to Users (`message=not_found`). Opening your own id
without `edit_users` redirects to Profile.

| Task | Menu | Cap | Notes |
|------|------|-----|-------|
| All users | Users (`users.php`) | `list_users` | Filter by role; bulk / row delete (not the sole administrator). Pending email-verification accounts show a **Pending** label. **Activate** (row action, cap `edit_users`, nonce `activate-user-{id}`) sets `user_status` to 0 and clears the activation key without the emailed link. It does **not** lift a forum ban. There is **no** bulk activate and **no** list-row resend (resend is Users → Edit or the public `resend` form). |
| Add user | `user-new.php` | `create_users` | Login, email, password, role. Nonce `create-user`. Public-register reserved logins (locked list + `reserved_usernames` extras + filter `ap_reserved_usernames`) **are** allowed here. |
| Edit another user | `user-edit.php?user_id=` | `edit_users` | Profile fields, role, password. Cannot demote the last administrator. Role is **not** editable on Profile. Setting that other user’s password or email does not ask for their current password. A successful password or email change is appended to `{prefix}activity_log` (actor id, target id, field name `password` or `user_email`, UTC time, IP — never the password or the address). Changing that password revokes all of their sessions. Pending accounts: separate form (so it does not save other field changes) with **Resend verification** (`ap_resend_verification`) and **Activate account** (`ap_activate_account`). Admin resend skips the public 60-second cooldown and reports success as “Verification email sent.” (`message` `verification_resent`) or the honest send-failure copy. Activate uses `AP_Registration::activatePendingUser()` — same as the list row action. When the Forum module is on: **Email this member about topics they subscribe to** (`forum_notify_email`) plus a Subscriptions list — [Topic email notifications](#topic-email-notifications). |
| Own profile | Profile (`profile.php`) | `read` | Any logged-in ACP user. Display name, email, avatar upload, signature, admin color-mode preference (usermeta `ap_admin_color_mode`). Changing the password or the email requires **Current password** (`current_password`). Other fields save without it. Users → Edit of this same account uses that same rule (`edit_users` does not bypass it) and is not written to `activity_log`. A successful own password change revokes other sessions and rotates this session. Depth: [security.md](security.md#profile-re-authentication). When the Forum module is on: **Email me about topics I subscribe to** (usermeta `forum_notify_email`, default off) plus a Subscriptions list (title + Unsubscribe). Users → Add omits this fieldset. |

Default role for self-registration is Settings → General (`default_role`).
Core roles and comment-ownership caps: [roles.md](roles.md).

---

## Tools

| Task | Menu | Cap | Notes |
|------|------|-----|-------|
| Updates | Updates (`updates.php`) | `update_core` / `install_themes` / `install_plugins` | Unified screen listing available core, theme, and plugin updates with one-click Update All; sidebar link is hidden when 0 updates are available. |
| Update Core | Update Core (`update-core.php`) | `update_core` | One-click zip apply from public `version.json`. **No site identity** on the check. Full guide: [updates.md](updates.md). There is **no** `php ap-cli core update` apply verb. |
| Import | Import (`import.php`) | `import` | WordPress **WXR** (`.xml`, POST `ap_import_action=wxr`, nonce `import-wxr`) and **phpBB** portable JSON (`phpbb-json`, nonce `import-phpbb-json`) **or** live database (`phpbb-db`, nonce `import-phpbb-db`; default prefix `phpbb_`). `manage_options` is accepted as a fallback on the POST path. WXR can import authors / attachments / comments; newly created authors need a password reset before they can log in. |
| Site Health | Site Health (`site-health.php`) | `view_site_health` | Tabs: **Status** / **Info** (`?tab=`). Status checks (HTTPS, salts, debug, telemetry absence, outbound mail transport + last error) never send data off-site — the mail check does **not** send a test message. Info is copy-paste system information (mail section omits SMTP secrets). Clear caches (expired transients) POST nonce `site-health-clear-caches`. `manage_options` is accepted as a fallback. CLI: `php ap-cli site health` — [cli.md](cli.md). |
| Analytics | Analytics (`analytics.php`) | `manage_options` (`AP_Admin_Analytics::CAPABILITY`) | Local pageview reports. Option `analytics_enabled` default **off**. Retention `analytics_retention_days` (default **90**, range 1–3650). Report window `?days=` is **7 / 14 / 30 / 90** (default **30**) — that window is not the retention option. Collection skips ACP, feeds, REST, logged-in administrators, and `DNT: 1`. Data never leaves the site database. Not Hall of Fame and not version-check traffic. Settings nonce `ap_analytics_settings`. Links to Short links. |
| Short links | Short links (`analytics-links.php`) | `manage_options` | `/go/<slug>` links: slug, full short URL, destination, UTM tags, active flag, and hits in the last 30 days. Create, edit, activate, deactivate, and delete forms. Nonces `ap_analytics_link_save`, `ap_analytics_link_activate`, `ap_analytics_link_deactivate`, and `ap_analytics_link_delete`. Invalid slugs and unsafe destinations (for example `javascript:`) are rejected and the error is shown. Opened from Analytics. |
| Export | Export (`export.php`) | `export` | Full-site JSON download (`AP_Site_Export`, nonce `site-export`; also needs `manage_options`): options, users, usermeta, posts, postmeta, terms, comments, forums, topics, forum posts, attachments records, forum permissions, groups and ranks. User password hashes and activation keys are blanked; options and meta whose names look secret (pass, secret, token, salt, nonce, api key, session, 2FA) are dropped; private messages and analytics are not exported. Uploaded files are not included. |
| Export Personal Data | Export Personal Data (`export-personal-data.php`) | `export_others_personal_data` | Lookup by ID / login / email; JSON package (profile, posts, comments, forum activity, PMs). Preview or download. `manage_options` / `export` accepted as fallbacks. There is **no** user self-service portal. |
| Erase Personal Data | Erase Personal Data (`erase-personal-data.php`) | `erase_others_personal_data` | Anonymize identifiers and delete the account; content is retained (reassigned or “Deleted User”). Type `erase` to confirm. Cannot erase your own account from this screen. Cannot erase the sole administrator. `manage_options` / `delete_users` accepted as fallbacks. |

These options have **no** dedicated Settings screen — use
`php ap-cli option set …` ([cli.md](cli.md)):

- `version_check_enabled` (installer default `1`)
- `rest_api_enabled` (default on — [rest.md](rest.md))
- `blog_public`, `sitemap_enabled`, `open_graph_enabled` (default on)
- `forum_notify_max_per_minute` (default **4**; topic-notify send cap, not `rate_limit_mail`)

---

## Settings

All of these require `manage_options` except Privacy (`manage_privacy_options`,
with `manage_options` accepted as a fallback).

| Task | Menu | What it stores |
|------|------|----------------|
| General | General (`options-general.php`) | `blogname`, `blogdescription`, **Site Icon** (`site_icon` attachment ID), `siteurl`, `home`, `admin_email` (site notices **and** the address used by **Send test email to admin_email**), `users_can_register`, `require_email_verification` (default on), `registration_captcha` (`off` / `math` / `guard`), extra reserved usernames (`reserved_usernames`, textarea, one login per line; plugins may add more via filter `ap_reserved_usernames`), `default_role`, `WPLANG`, `timezone_string`, `date_format`, `time_format`, `start_of_week`. Membership fields: [Public registration](#public-registration). |
| Mail | Settings → Mail (`options-mail.php`) | Own group (not stuffed into General). From identity, `php` \| `smtp` transport, SMTP host/port/encryption/user, write-only password, **Send test email to admin_email**, last error. Depth: [Mail](#mail). |
| Modules | Modules (`options-modules.php`) | Independent toggles for Static Pages, Blog, Forum, and Articles. At least one must remain enabled (Articles counts). Related menus and front-end routes follow these switches. Nonce `ap_settings_modules`. |
| Writing | Writing (`options-writing.php`) | Blog module (403 when off). Default Post Category (living term ids only — no magic `0`), smilies, default comment status on new posts. Depth: [Default post category](#default-post-category). |
| Reading | Reading (`options-reading.php`) | `show_on_front` (`posts` / `page`), `page_on_front`, `page_for_posts`, `posts_per_page`, `posts_per_rss`, `rss_use_excerpt`. |
| Discussion | Discussion (`options-discussion.php`) | Blog module (403 when off). Comment defaults, moderation, registration-required comments, auto-close, threading, avatars. |
| Media | Media Settings (`options-media.php`) | Thumbnail / medium / large sizes, crop, `uploads_use_yearmonth_folders`. |
| Permalinks | Permalinks (`options-permalink.php`) | `permalink_structure` (Plain `''`, Day and name `/%year%/%monthnum%/%day%/%postname%/`, Month and name, Numeric `/archives/%post_id%`, Post name `/%postname%/`, or custom), `category_base`, `tag_base`. Saving regenerates rewrite rules. Server `try_files` / `mod_rewrite`: [rewrites.md](rewrites.md). |
| Privacy | Privacy (`options-privacy.php`) | Public Privacy Policy page (`wp_page_for_privacy_policy`). Links to Export / Erase Personal Data. |
| Forums | Forums (`options-forums.php`) | Forum module (403 when off). Topics/posts per page, guest view/post, PMs, attachments (max size / allowed types), flood interval, approval, search, online, unread, signatures, **Allow topic email notifications** (`forum_topic_notify_enabled`, default off — [section below](#topic-email-notifications)), spam blacklist / max links. Per-forum ACL is on **Forums → Edit**, not here. `forum_notify_max_per_minute` is **not** on this screen. |
| Articles | Articles (`options-articles.php`) | Articles module (403 when off: “The Articles module is disabled. Enable it under Settings → Modules.”). URL base slug (`article_base`, default `articles`), articles per archive page (`article_per_page`, `0` uses blog `posts_per_page`), table of contents on/off, minimum headings, max heading depth (default h3), public revision history, series navigation, author and last-updated date, default comment status for new articles (falls back to the blog discussion default). The Discussion “Default article settings” legend is the blog-post comment default, not this module. |
| Hall of Fame | Hall of Fame (`options-hall-of-fame.php`) | Voluntary domain handshake — [section below](#hall-of-fame-handshake). |

---

## Topic email notifications

**Screen:** Settings → Forums (`options-forums.php`) · **Cap:**
`manage_options` · **Module:** Forum must be on (otherwise HTTP 403:
“The Forum module is disabled. Enable it under Settings → Modules.”).

**Source:** `ap-admin/options-forums.php` (Features fieldset),
`AP_Options::updateForumSettings()`, `AP_Settings` group `forums`
(`forum_topic_notify_enabled` default `'0'`),
`ap-includes/class-ap-forum-notify.php` (`AP_Forum_Notify`).

Nonce group `forums` (`ap_settings_forums`). Save:
`AP_Options::updateForumSettings()`. Unchecked checkboxes are omitted from
POST and stored `'0'`.

The site master is a checkbox in **Features**:

| Field / option | As built |
|----------------|----------|
| Allow topic email notifications (`forum_topic_notify_enabled`) | Checkbox `name="forum_topic_notify_enabled"` value `1`. Default **off** (`'0'`). Sanitizer `AP_Settings::sanitizeCheckbox()`. Missing option = off. Description on the screen: “Off by default. When off, members do not see Subscribe controls, replies do not enqueue notify mail, and the site does not send topic-notify messages.” |

When the site switch is **off**: no Subscribe / Unsubscribe chrome, no
reply enqueue, no notify send. Turning it **on** does not send mail by
itself. Three gates, all default **off**:

1. This site option (`forum_topic_notify_enabled`).
2. Usermeta `forum_notify_email` — Profile **Email me about topics I subscribe to** (default off). Users → Edit: **Email this member about topics they subscribe to**. Shown when the Forum module is on (`AP_Admin_User_Edit::shouldShowForumNotifyFields()`), even if this site switch is off. Hidden when the Forum module is off; a Profile save in that state does **not** wipe stored meta. Users → Add omits the fieldset.
3. Per-topic Subscribe on the topic view (logged in, site on, can `view_forum`). Compose checkbox **Notify me of replies**, default off. Start or reply without that checkbox does **not** auto-watch.

Mail still uses [Settings → Mail](#mail) From / Reply-To (`AP_Mail::send()`,
**text/plain**). Notify has its own per-minute cap
(`forum_notify_max_per_minute`, default **4**) — **CLI only**, not on this
screen — and does **not** consume `rate_limit_mail` (verification / reset /
test). Front Subscribe / Unsubscribe, `{prefix}topic_subscriptions`, the
cron worker, and the signed one-click unsubscribe:
[forums.md](forums.md).

Not on Settings → Forums: guest watches, board-wide watches, blog
comment-subscription mail, HTML newsletters, push, auto-watch on visit, or
a control for `forum_notify_max_per_minute`.

Generic examples only (`example.com`). Do not name private hosts, persona
mailboxes, or live fleet inventory here.

---

## Mail

**Menu:** Settings → Mail · **URL:** `/ap-admin/options-mail.php` · **Cap:**
`manage_options`

Own settings group (not stuffed into General). Nonce `ap_settings_mail`.
Outbound API is `AP_Mail::send()` (`ap_mail()`). Native SMTP client
(`AP_SMTP`: AUTH PLAIN / AUTH LOGIN, STARTTLS `tls` usually port 587, SMTPS
`ssl` usually port 465). **No** PHPMailer and **no** Composer runtime mail
library. Bodies are **text/plain** — no HTML templates, no newsletters, no
comment-subscription mail. Topic-reply notify (when Settings → Forums
**Allow topic email notifications** is on) still uses this From / Reply-To
and does **not** consume the verification `rate_limit_mail` bucket —
[Topic email notifications](#topic-email-notifications).

**Source:** `ap-includes/class-ap-mail.php`, `ap-includes/class-ap-smtp.php`,
`ap-admin/options-mail.php`. Filter `ap_mail_send` (plugin transport swap):
[hooks.md](hooks.md). Classic-compat `wp_mail()` shim:
[compatibility.md](compatibility.md). Delivery failures:
[troubleshooting.md](troubleshooting.md#mail-not-arriving).

| Field / option | As built |
|----------------|----------|
| From name (`mail_from_name`) | Empty uses `blogname`. |
| From email (`mail_from_email`) | Dedicated sending address such as `noreply@example.com`. Separate from Settings → General `admin_email`. Empty uses `admin_email`. |
| Reply-To (`mail_reply_to`) | Optional. Empty uses `admin_email`. There is no Reply-To `ap-config.php` constant. |
| Transport (`mail_transport`) | `php` (PHP `mail()`, default, zero-config) or `smtp`. |
| SMTP host (`smtp_host`) | Example `smtp.example.com`. Required when transport is `smtp`. |
| SMTP port (`smtp_port`) | Default **587**. Typical: 587 (`tls`), 465 (`ssl`), 25 (`none`). |
| Encryption (`smtp_encryption`) | `none` / `tls` (STARTTLS) / `ssl` (SMTPS). Default `tls`. |
| Username (`smtp_user`) | Stored in the options table unless `AP_SMTP_USER` is defined. |
| Password (`smtp_pass`) | Write-only in the UI (blank keeps the stored secret). Prefer `AP_SMTP_PASS` in `ap-config.php` so the secret sits next to DB credentials. |
| Send test email to admin_email | Saves settings first, then sends a text/plain test to **General** `admin_email` (not From email). Success notice: “Test email sent to the administration email address.” (`message` `mail_test_sent`). Failure stays on the screen with “Could not send the test email.” plus last error. |
| Last error (`mail_last_error`) | Autoload `no`. Shown on this screen and on **Tools → Site Health**. Site Health does **not** send a test message and omits SMTP secrets. Info tab lists override-constant **names** (never values). |

When defined in `ap-config.php`, these constants **override** the matching
options (so a password can live next to DB creds). Names are comments in
`ap-config-sample.php` — never a real password:

`AP_MAIL_FROM_NAME`, `AP_MAIL_FROM_EMAIL`, `AP_MAIL_TRANSPORT`,
`AP_SMTP_HOST`, `AP_SMTP_PORT`, `AP_SMTP_ENCRYPTION`, `AP_SMTP_USER`,
`AP_SMTP_PASS`

The Mail screen still edits the options table. A defined constant wins at
send time even if the form shows a different stored value. Generic examples
only (`smtp.example.com`, `noreply@example.com`).

Outbound volume is rate-limited (`AP_Rate_Limit` action `mail`, default 20
per hour per IP **and** per recipient; **no ACP screen**). Either bucket can
block. Invalid recipients do not consume quota. A blocked send stores the
lockout text in `mail_last_error` and returns false. Override with
`rate_limit_mail_max` / `_window` / `_lockout` via `php ap-cli option set`
— [security.md](security.md).

If `require_email_verification` is on and `send()` fails, registration
**keeps** the pending user and does **not** claim the mail went out. Offer
resend on `login.php?action=resend` and on Users → Edit.

---

## Plugin zip installer

Developer contract (functions, options, error codes, hooks) stays in
[plugins.md](plugins.md#plugin-installer). This section is the **operator
how-to** for the Plugins screen (`ap-admin/plugins.php`).

| Piece | As built |
|-------|----------|
| Screen cap | `activate_plugins` (to see Plugins) |
| Upload / restore cap | `install_plugins` (administrators only). The form and the restore button are omitted without it. |
| Delete cap | `delete_plugins`, or `install_plugins` as a fallback |
| Class | `AP_Plugin_Installer` (`ap-includes/class-ap-plugin-installer.php`), screen gate `AP_Admin_Plugin_Upload` |
| PHP | `ZipArchive` is required |
| Screen max size | `AP_Plugin_Installer::maxValidateBytes()` — default `DEFAULT_VALIDATE_MAX_BYTES` = **20 MiB**, filter `ap_plugin_zip_max_bytes`. The form prints that size. |
| Legacy helper cap | `DEFAULT_MAX_BYTES` = **40 MiB** for `installFromZip()` / `handleUpload()` only. Also bounded by PHP `upload_max_filesize` / `post_max_size`. Override with `AP_MAX_PLUGIN_UPLOAD_BYTES` or `AP_MAX_UPLOAD_BYTES` in `ap-config.php`. The Plugins screen does not use this cap. |
| Upload nonce | `plugin-upload` |
| File field | `pluginzip` |
| Activate | checkbox `activate`, label **Activate after install** |

The zip must contain one plugin folder, or a single PHP file at the zip root,
with a **Plugin Name** and **Version** header. There is **no** CLI
`plugin install` — [cli.md](cli.md). Theme zip upload is a **separate** flow
on Appearance → Themes (`AP_Theme_Installer`, cap `install_themes`). Drop-in
without a zip still works: copy a file or folder into `ap-content/plugins/`,
then activate. Active plugins cannot be deleted.

### Upload a new plugin

1. Open **Plugins** (`/ap-admin/plugins.php`).
2. Under **Upload plugin (.zip)**, choose a `.zip`. The file input’s
   `accept` hint is not the check. The installer reads zip magic bytes and
   ignores the extension.
3. Leave **Activate after install** unchecked to install inactive. Check it
   to activate after the files are in place. The screen treats boolean true,
   integer `1`, or the string `1` as checked. The strings `on`, `yes`,
   `true`, and a padded `1` do not activate.
4. Click **Install plugin**.

The form is POST, `enctype="multipart/form-data"`, nonce `plugin-upload`,
hidden field `ap_plugin_action=upload`, file field `pluginzip`. GET does not
install. There is **no** overwrite checkbox. A posted `overwrite` field does
not replace an existing slug.

A user without `install_plugins` who forges the POST sees “You do not have permission to install plugins.” A missing or bad nonce shows “Security check failed. Please try again.” A body that is not multipart shows “Plugin upload must be sent as multipart form data.” PHP upload failures use their own
sentences: the file exceeds the maximum allowed size, the upload was partial,
no file was uploaded, a temporary folder is missing, the disk write failed,
a PHP extension stopped the upload, or “File upload failed.”

A new slug redirects with `message=plugin_installed`. The plugin stays
inactive unless the checkbox was checked.

### Replace an installed plugin

When the slug is already installed, the first POST does not replace it. The
zip is held under `{content}/.ap-plugin-overwrite/{token}/` (not web-served)
for 30 minutes (`AP_Admin_Plugin_Upload::PENDING_SECONDS` = `1800`). The
screen shows **Replace installed plugin?**:

| Row | What you see |
|-----|----------------|
| Uploaded plugin | Plugin Name from the zip |
| Installed plugin | Shown only when that name differs from the uploaded name |
| Current version | Installed version, or Unknown |
| New version | Version header from the zip |

The plugin basename is shown under the table. When the version numbers
match, the screen says the uploaded package uses the same version number as
the installed plugin. Nothing is replaced until you confirm.

**Replace plugin** is a second POST: `ap_plugin_action=confirm_overwrite`,
nonce `plugin-overwrite`, field `plugin_overwrite_token`. **Activate after
install** is shown again, checked when this upload requested it. That
checkbox decides activation, not a value stored with the held zip.
**Cancel** (`ap_plugin_action=cancel_overwrite`, same nonce) discards the
held zip. Notice: “Plugin overwrite cancelled. The installed plugin was left
unchanged.”

Confirming backs up the current folder or file, then swaps in the new files.
A plugin that was already active stays active. If activation fails, the new
files stay and the plugin is inactive. The previous version is not put back
for an activation failure. Use **Restore previous version** to return to the
backup.

These refusals leave the installed plugin unchanged:

| Notice | Why |
|--------|-----|
| Could not hold the plugin zip for confirmation. The installed plugin was left unchanged. | The pending directory could not be written. |
| That overwrite confirmation is no longer valid. The installed plugin was left unchanged. Upload the plugin zip again. | Token expired, unknown, or the nonce does not match. |
| The installed plugin changed after this confirmation was shown. It was left unchanged. Upload the zip again to compare versions. | The on-disk plugin no longer matches the comparison. |
| The uploaded package no longer matches this confirmation. The installed plugin was left unchanged. | The held zip no longer matches the token record. |

### Success notices

After the redirect, `AP_Admin_Plugin_Upload::successNotice()` /
`AP_Admin_Plugin_Restore::successNotice()` build the sentence. Name and
version query values are shown only when they are short and contain no
control characters.

| `message` | Notice |
|-----------|--------|
| `plugin_installed` | `Plugin installed: {basename}. You can activate it below.` With `activated=1`: `Plugin installed and activated: {basename}.` |
| `plugin_replaced` | `{name} updated from version {from} to version {to}.` With `activated=1` the sentence adds “and activated”. Without both versions: `Plugin replaced: {basename}.` or `Plugin replaced and activated: {basename}.` |
| `plugin_restored` | `{name} restored from version {from} to version {to}.` With `activated=1` the sentence adds “and is still active”. |

### Plugin zip error notices

Each `AP_Plugin_Install_Error` code has a sentence in
`AP_Admin_Plugin_Upload::ERROR_NOTICES`. That sentence is what the screen
shows, except `activation_failed`: when the installer `message()` is
non-empty, the screen shows that message (it names the plugin and says it
remains inactive). An unknown code shows “The plugin could not be
installed.” and does not echo the raw message.

| Code | Notice |
|------|--------|
| `missing_file` | The plugin zip could not be read. |
| `empty` | The plugin zip is empty. |
| `not_zip` | That file is not a zip archive. |
| `zip_open_failed` | The plugin zip could not be opened. |
| `zip_extension_missing` | The server cannot open zip files. The PHP ZipArchive extension is required. |
| `oversize` | The plugin zip is larger than the allowed size. |
| `sha256_mismatch` | The plugin zip checksum does not match. |
| `unsafe_path` | The plugin zip contains an unsafe path and was rejected. |
| `symlink` | The plugin zip contains a symbolic link and was rejected. |
| `special_file` | The plugin zip contains a file that is not a regular file or directory and was rejected. |
| `too_many_entries` | The plugin zip contains too many files. |
| `uncompressed_too_large` | The plugin zip expands to more than the allowed size. |
| `bad_structure` | The plugin zip must contain exactly one plugin folder, or a single plugin file at the archive root. |
| `invalid_slug` | The plugin folder name is not a valid slug. |
| `missing_header` | The plugin zip is missing a Plugin Name and Version header. |
| `theme_package` | That zip looks like a theme, not a plugin. |
| `core_package` | That zip looks like an AgoraPress or WordPress core package, not a plugin. |
| `already_installed` | That plugin is already installed. Confirm overwrite to replace it. |
| `staging_failed` | The plugin could not be prepared for install. Nothing was changed. |
| `install_failed` | The plugin could not be installed. Any previous version was left in place when a backup existed. |
| `activation_failed` | The plugin was installed but could not be activated and remains inactive. (Screen prefers the installer message when it is non-empty.) |
| `backup_failed` | The previous plugin could not be backed up, so it was left unchanged. |
| `no_backup` | No previous version is available to restore. |
| `restore_failed` | The previous version could not be restored. |

Codes and when the API returns them: [plugins.md](plugins.md#error-codes).

### Restore previous version

On a plugin row, **Restore previous version** is shown only when the actor
has `install_plugins` and `AP_Plugin_Installer::latestBackup()` finds a
restorable backup for that slug (`AP_Admin_Plugin_Restore`). The button is
POST to `plugins.php`, nonce `restore-plugin_{slug}` (a nonce for one slug
cannot restore another), hidden fields `ap_plugin_action=restore` and
`plugin_slug`. The browser confirm names the backup’s plugin name and
version and says the current version is backed up first. The button title
is “Restore version {version}” when a version was read.

A plugin that was active stays active. An inactive plugin stays inactive.
Restore does not run activation hooks. Success redirects with
`message=plugin_restored`.

`AP_Admin_Plugin_Restore::noticeForError()` uses the table above. For
`restore_failed` and `backup_failed` it shows the installer message when
that message is a short line without control characters. An unknown code
shows “The previous plugin version could not be restored.” Missing
permission: “You do not have permission to restore plugins.” Bad nonce:
“Security check failed. Please try again.” Installer class missing:
“Plugin installer is not available.”

Capability is checked before the nonce on both upload and restore.

---

## Hall of Fame handshake

Hall of Fame is the **only** optional way to count installs. Core never phones
home during install or ordinary browsing. Join is an explicit administrator
action. `AP_Hall_Of_Fame::usesInstallerPings()` is always **false**.

**Screen:** Settings → Hall of Fame (`options-hall-of-fame.php`) · **Cap:**
`manage_options`

**Source:** `ap-includes/class-ap-hall-of-fame.php`

| Constant / option | As built |
|-------------------|----------|
| Endpoint | `https://agorapress.extrovertednerd.com/api/hall-of-fame` (`AP_Hall_Of_Fame::DEFAULT_ENDPOINT`). Override with `AP_HALL_OF_FAME_ENDPOINT` in `ap-config.php`. |
| Public page | `https://agorapress.extrovertednerd.com/hall-of-fame` (`PUBLIC_PAGE_URL`) |
| Status option | `hall_of_fame_status` = `joined` or empty |
| Domain option | `hall_of_fame_domain` (hostname only, no path; `www.` stripped; IPs rejected) |
| Token option | `hall_of_fame_token` (opaque withdrawal token) |
| Joined at | `hall_of_fame_joined_at` (ISO-8601 UTC) |
| Dismissed | `hall_of_fame_dismissed` = `1` hides the dashboard prompt |

### Join flow (file-proof)

1. Administrator clicks **Join the Hall of Fame** (nonce `hall-of-fame-join`).
   Domain defaults from `siteurl` / `home`.
2. This site POSTs `{action: "challenge", domain}` to the endpoint.
3. The project API returns a hex `challenge` (32–64 chars) and a proof
   `filename` matching `agorapress-hof-{hex}.txt`
   (`PROOF_FILENAME_PATTERN` = `agorapress-hof-[a-f0-9]{8,32}.txt`).
4. This site writes that file at the **site root** (`AP_ABSPATH`) with the
   challenge plus a trailing newline as the body, mode `0644`.
5. This site POSTs `{action: "verify", domain, challenge, proof_url}`. The
   project fetches the public file to confirm control of the domain.
6. This site **deletes** the proof file immediately after the verify attempt
   (success or failure).
7. On success, local options are set to joined. Payload never includes email,
   user id, site title, version, or environment data.

Leave (nonce `hall-of-fame-leave`) POSTs `{action: "leave", domain, token}`
and **always** clears local membership, even if the remote call fails (so the
admin can re-join). Dismiss on the dashboard sends **nothing**.

This is **not** telemetry, **not** `analytics_enabled`, and **not** the
`version.json` check. Installers never contact the project site.

---

## Donation / tip (never a paywall)

A subtle **Donate** link always appears in the admin footer
(`ap-admin/admin-footer.php`, class `ap-footer-donate`). URL:

`https://agorapress.extrovertednerd.com/donate`

(`AP_Hall_Of_Fame::DONATION_URL`)

The footer also says “free forever, no telemetry by default.” The Donate link
is permanent and non-optional — the constitution’s “price” for a
free-forever CMS — and **never** blocks features, screens, updates, or
modules. There is no toggle to hide it, and there is no paywall.

Administrators also see a Hall of Fame footer link to
`options-hall-of-fame.php`. Settings → Hall of Fame repeats the donation URL
as a button; that screen is still voluntary membership, not a store.

---

## Plugin-registered ACP pages

Canonical registration (`ap_register_admin_page()`, field list, WP shims,
`ap_admin_menu` / `admin_menu`, security notes) stays in
[plugins.md](plugins.md#admin-pages-settings-screens-in-the-acp). This section
is the **operator pointer**.

Allowed `parent` values: `settings`, `plugins`, `tools`, or empty (empty →
Plugins section). Default capability `manage_options`. Default position `50`.
First registration of an id wins (later duplicates return false).

Plugins must **not** expose raw PHP under `ap-content/plugins/**` as admin
endpoints. Register a page so it loads through the admin shell:
`/ap-admin/admin.php?page={id}` — allowlist only (`AP_Admin_Menu`). Unknown /
empty / path-like `?page=` → safe 404. Capability is checked on every render
(default `manage_options`).

---

## Capability cheat sheet

Caps below are the **screen** gates (`AP_Admin::screenCapabilities()` plus
post-type / meta-cap exceptions). Administrators have all of them. See
[roles.md](roles.md) for who else does.

| Area | Capability |
|------|------------|
| Enter ACP / Dashboard / Profile | `read` |
| Posts | `edit_posts` (row: `edit_post` / `delete_post`; publish: `publish_posts`; Author picker: `edit_others_posts`) |
| Pages | `edit_pages` (row: `edit_page` / `delete_page`; publish: `publish_pages`; Author picker: `edit_others_pages`) |
| Categories / tags | `manage_categories` |
| Comments list | `moderate_comments` (row edit: `edit_comment`) |
| Media | `upload_files` |
| Forums tree / edit / groups | `manage_forums` |
| Forum topics / moderation | `moderate_forums` |
| Themes list / activate | `switch_themes` (zip: `install_themes`) |
| Theme Options / Menus / Widgets | `edit_theme_options` |
| Plugins list / activate | `activate_plugins` (zip on `plugins.php`: `install_plugins`; Add Plugins `plugin-install.php`: `install_plugins`; delete: `delete_plugins`) |
| Users list | `list_users` |
| Add / edit users | `create_users` / `edit_users` |
| Most Settings | `manage_options` |
| Privacy | `manage_privacy_options` |
| Update Core | `update_core` |
| Import | `import` |
| Site Health | `view_site_health` |
| Analytics | `manage_options` |
| Export / Erase Personal Data | `export_others_personal_data` / `erase_others_personal_data` |
| Registered plugin pages | The `capability` stored on that `AP_Admin_Menu` row |

---

## Not in core

Do not tell operators these exist in `/ap-admin/`:

- Gutenberg / block editor / FSE theme editor
- A paid plugin or theme marketplace
- Third-party or paid listings (the catalog is official and free)
- Auto-update of plugins or themes
- Plugin or theme **file** editors
- Two-factor authentication / TOTP
- A Settings screen for `rest_api_enabled`, `version_check_enabled`, `blog_public`, `sitemap_enabled`, or `open_graph_enabled` (use [cli.md](cli.md))
- `php ap-cli core update` (apply is Tools → Update Core or a manual file deploy)
- A user self-service privacy portal (export/erase are administrator Tools)
- Telemetry collectors, `AP_TELEMETRY`, installer pings, or `usesInstallerPings()`
- A paywall, license key screen, or optional-hide for the footer Donate link
- PHPMailer, a Composer mail library, HTML mail, newsletters, or comment-subscription mail
- Google reCAPTCHA, hCaptcha, or Turnstile widgets (registration `guard` is first-party)
- A second membership / CAPTCHA screen besides Settings → General
- Mail settings stuffed into Settings → General (they live on Settings → Mail)
- A magic `value="0"` Default Post Category option (“— Uncategorized / site default —”)
- An immortal Uncategorized slug (once another category is the default, Uncategorized can be deleted)
- Forum topic-starter reassignment from the Posts / Pages Author picker (not that screen)
- Comment-author user reassignment from that picker (`comment.php` Author is the display name)
- A Settings field for `forum_notify_max_per_minute` (CLI only)
- Guest topic watches, board-wide watches, or auto-watch on start / reply / visit
- ACP Topics **Split** (Topics has row **Move** / bulk **Move to…** and bulk **Merge into…**; split is the topic-view form only)
- ACP Topics row **Merge** (bulk **Merge into…** only)
- Shadow / “moved from” stub topics from Topics move or merge (`topic_status` includes `moved`; the actions do **not** insert those rows)

If a plugin registered an extra sidebar item via `ap_register_admin_page()`,
that page is **that plugin**, not core.

---

## Related docs

| Need | Doc |
|------|-----|
| Install, then first login | [install.md](install.md) |
| Pretty permalinks 404 | [rewrites.md](rewrites.md) · [troubleshooting.md](troubleshooting.md) |
| One-click core update | [updates.md](updates.md) |
| `php ap-cli …` | [cli.md](cli.md) |
| Forums in depth | [forums.md](forums.md) |
| Roles and caps | [roles.md](roles.md) |
| REST (`/ap-json/`, `rest_api_enabled`) | [rest.md](rest.md) |
| Nonces, deny rules, no telemetry, mail rate limit | [security.md](security.md) |
| Mail not arriving / SMTP test | [troubleshooting.md](troubleshooting.md#mail-not-arriving) |
| Classic `wp_mail()` shim | [compatibility.md](compatibility.md) |
| Plugin headers, Settings API | [plugins.md](plugins.md) |
| Plugin zip installer / `ap_register_admin_page` | [plugins.md](plugins.md#plugin-installer) · [plugins.md](plugins.md#admin-pages-settings-screens-in-the-acp) |
| Site Icon pack | [site-icon.md](site-icon.md) |
| Visual editor contract | [editor.md](editor.md) |
| Theme Options / Agora schemes | [themes.md](themes.md) |
| Tables / `AP_DB_VERSION` | [schema.md](schema.md) |
| Selected hooks (`ap_admin_menu`) | [hooks.md](hooks.md) |
| Trusted-agent rules | [bot_handbook.md](bot_handbook.md) |
| “Does this screen exist?” | [features_and_functions.md](features_and_functions.md) |

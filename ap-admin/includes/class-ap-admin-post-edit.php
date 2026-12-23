<?php

/**
 * Admin create / edit screen logic for posts and pages.
 *
 * Handles form field collection, validation, insert/update, autosave,
 * revision restore, and HTML form rendering. Content uses the lightweight
 * classic editor toolbar (Markdown formatting buttons via {@see AP_Editor}).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * Post/page edit form save + render.
 */
class AP_Admin_Post_Edit
{
    /**
     * Save a post from a form submission bag.
     *
     * Supports save_action=autosave (updates autosave revision only; parent
     * unchanged) in addition to draft/publish updates that create revisions.
     *
     * @param array<string, mixed> $input Typically $_POST.
     *
     * @return array{
     *   ok: bool,
     *   id: int,
     *   message_key: string,
     *   errors: list<string>,
     *   post: ?AP_Post,
     *   revision_id?: int
     * }
     */
    public static function save(array $input, int $userId, ?AP_DB $db = null): array
    {
        AP_Post::ensureBuiltins();
        $db = $db ?? ap_db();

        $id = (int) ($input['post_ID'] ?? $input['ID'] ?? 0);
        $isNew = $id < 1;
        $postType = AP_Admin::resolvePostType(
            (string) ($input['post_type'] ?? 'post'),
            'post'
        );

        $nonceAction = $isNew ? 'new-post' : 'update-post-' . $id;
        $nonce = (string) ($input['_ap_nonce'] ?? '');
        if (!ap_check_nonce($nonce, $nonceAction, $userId > 0 ? $userId : null)) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'nonce',
                'errors' => ['Security check failed. Please reload and try again.'],
                'post' => $id > 0 ? AP_Post::get($id, $db) : null,
            ];
        }

        // Capability: create needs edit_posts/pages; update needs edit_post/page meta.
        if ($isNew) {
            $listCap = AP_Admin::editCapabilityForPostType($postType);
            if (!AP_Admin::userCan($userId, $listCap, null, $db)) {
                return [
                    'ok' => false,
                    'id' => 0,
                    'message_key' => 'error',
                    'errors' => ['You do not have permission to create this content.'],
                    'post' => null,
                ];
            }
        } else {
            $metaCap = AP_Admin::editMetaCapForPostType($postType);
            if (!AP_Admin::userCan($userId, $metaCap, $id, $db)) {
                return [
                    'ok' => false,
                    'id' => $id,
                    'message_key' => 'error',
                    'errors' => ['You do not have permission to edit this item.'],
                    'post' => AP_Post::get($id, $db),
                ];
            }
        }

        $title = ap_sanitize_text_field((string) ($input['post_title'] ?? ''));
        $content = (string) ($input['post_content'] ?? '');
        // Content allows limited HTML later; store as-is for now (escaped on output).
        $content = str_replace("\0", '', $content);
        $excerpt = ap_sanitize_textarea_field((string) ($input['post_excerpt'] ?? ''));
        $slug = ap_sanitize_text_field((string) ($input['post_name'] ?? ''));
        $status = self::normalizeStatus((string) ($input['post_status'] ?? 'draft'));
        // Status as chosen in the dropdown, before the Publish/Update button override.
        $dropdownStatus = $status;
        $password = (string) ($input['post_password'] ?? '');
        // A whitespace-only password is no password: treat it as empty so it is
        // rejected (or the stored password kept) like an empty field.
        if ($password !== '' && trim($password) === '') {
            $password = '';
        }
        $commentStatus = !empty($input['comment_status']) ? 'open' : 'closed';
        $parent = (int) ($input['post_parent'] ?? 0);
        $menuOrder = (int) ($input['menu_order'] ?? 0);
        $pageTemplate = ap_sanitize_text_field((string) ($input['page_template'] ?? 'default'));
        $sticky = !empty($input['sticky']);
        // Pages: “Show in navigation” (form always posts the field via hidden+checkbox).
        $showInNav = null;
        if ($postType === 'page' && array_key_exists('show_in_nav', $input)) {
            $raw = $input['show_in_nav'];
            // Support last-wins checkbox (scalar) or accidental multi-value arrays.
            if (is_array($raw)) {
                $raw = end($raw);
            }
            $showInNav = $raw === true || $raw === 1 || $raw === '1' || $raw === 'on';
        }

        // Publish box button overrides.
        $submit = (string) ($input['save_action'] ?? $input['original_publish'] ?? '');
        if ($submit === 'draft' || $submit === 'save-draft') {
            $status = 'draft';
        } elseif ($submit === 'publish') {
            $status = 'publish';
        } elseif ($submit === 'pending') {
            $status = 'pending';
        }

        // Autosave: snapshot only — never creates a new parent, never publishes.
        if ($submit === 'autosave') {
            return self::saveAutosave($input, $userId, $title, $content, $excerpt, $db);
        }

        // Visibility radios.
        $visibility = (string) ($input['visibility'] ?? '');
        $visibilityErrors = [];
        $previousStatus = '';
        if (!$isNew) {
            $previousPost = AP_Post::get($id, $db);
            $previousStatus = $previousPost !== null ? (string) $previousPost->post_status : '';
        }
        // An explicit Draft or Pending choice (Status dropdown or Save Draft) wins
        // over a Private visibility, so a private post can go back to draft.
        // The Update button sends save_action=publish. On a post that is already
        // live (published, private, or scheduled), an explicit Draft or Pending
        // choice in the Status dropdown must win, so a private or published post
        // can be moved back to draft or pending review. New posts, drafts, and
        // pending posts keep the Publish button behavior (dropdown default Draft).
        if (
            $submit === 'publish'
            && in_array($dropdownStatus, ['draft', 'pending'], true)
            && in_array($previousStatus, ['publish', 'private', 'future'], true)
        ) {
            $status = $dropdownStatus;
        }
        $wantsUnpublished = in_array($status, ['draft', 'pending'], true);
        if ($visibility === 'private') {
            if (!$wantsUnpublished) {
                $status = 'private';
            }
            $password = '';
        } elseif ($visibility === 'password') {
            if ($status === 'private') {
                $status = 'publish';
            }
            if ($password === '' && $id > 0) {
                $existingForPw = AP_Post::get($id, $db);
                if ($existingForPw !== null) {
                    $password = $existingForPw->post_password;
                }
            }
            if ($password === '' && !$wantsUnpublished) {
                // Never publish a password protected post with no password.
                $visibilityErrors[] = 'Enter a password for a password protected post, or choose another visibility.';
            }
        } elseif ($visibility === 'public') {
            // The Update button forces status publish, so also read the dropdown value.
            if ($status === 'private' || ($dropdownStatus === 'private' && $status === 'publish')) {
                // Private picked in the Status dropdown while Visibility stayed
                // at its default Public: honor it, unless the post was already
                // private and the user switched Visibility to Public.
                $status = ($previousStatus === 'private' && $dropdownStatus === 'private')
                    ? 'publish'
                    : 'private';
            }
            $password = '';
        }

        // Scheduled date: reject an invalid value instead of silently ignoring it.
        $dateError = '';
        if (!empty($input['post_date']) && is_string($input['post_date'])) {
            $postedDate = trim($input['post_date']);
            if ($postedDate !== '' && !self::isValidPostDate($postedDate)) {
                $dateError = 'Enter the publish date as YYYY-MM-DD HH:MM:SS.';
            }
        }

        $validationErrors = $visibilityErrors;
        if ($dateError !== '') {
            $validationErrors[] = $dateError;
        }
        if ($validationErrors !== []) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'error',
                'errors' => $validationErrors,
                'post' => $id > 0 ? AP_Post::get($id, $db) : null,
            ];
        }

        $errors = [];
        // Title may be empty (WP allows it); soft warning only.

        // Publishing (or private/future) requires publish_* unless already that status.
        $publicish = in_array($status, ['publish', 'private', 'future'], true);
        if ($publicish) {
            $needsPublishCheck = $isNew;
            if (!$isNew) {
                $existingForStatus = AP_Post::get($id, $db);
                $prev = $existingForStatus !== null ? (string) $existingForStatus->post_status : '';
                $needsPublishCheck = !in_array($prev, ['publish', 'private', 'future'], true)
                    || $prev !== $status;
            }
            if ($needsPublishCheck) {
                $pubCap = AP_Admin::publishCapabilityForPostType($postType);
                if (!AP_Admin::userCan($userId, $pubCap, null, $db)) {
                    // Contributors: fall back to pending rather than hard-fail.
                    $status = 'pending';
                }
            }
        }

        $data = [
            'post_title' => $title,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
            'post_status' => $status,
            'post_type' => $postType,
            'post_password' => $password,
            'comment_status' => $commentStatus,
            'post_author' => $userId > 0 ? $userId : 0,
        ];

        if ($slug !== '') {
            $data['post_name'] = $slug;
        }

        if (AP_Post::typeIsHierarchical($postType)) {
            $data['post_parent'] = max(0, $parent);
            $data['menu_order'] = $menuOrder;
            $data['page_template'] = $pageTemplate !== '' ? $pageTemplate : 'default';
        }

        if ($postType === 'post') {
            $data['sticky'] = $sticky;
        }

        if ($postType === 'page' && $showInNav !== null) {
            $data['show_in_nav'] = $showInNav;
        }

        // Scheduled date.
        if (!empty($input['post_date']) && is_string($input['post_date'])) {
            $date = trim($input['post_date']);
            if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $date) === 1) {
                if (strlen($date) === 10) {
                    $date .= ' 00:00:00';
                } elseif (strlen($date) === 16) {
                    $date .= ':00';
                }
                $data['post_date'] = str_replace('T', ' ', $date);
            }
        }

        if ($isNew) {
            $data['post_author'] = self::authorForInsert($userId, $postType, $input, $db);
            $newId = AP_Post::insert($data, $db);
            if ($newId < 1) {
                return [
                    'ok' => false,
                    'id' => 0,
                    'message_key' => 'error',
                    'errors' => ['Could not create the post. Check parent/status and try again.'],
                    'post' => null,
                ];
            }

            self::savePostTaxonomies($newId, $postType, $input, $db);
            self::saveArticleExtras($newId, $postType, $input, $db);

            return [
                'ok' => true,
                'id' => $newId,
                'message_key' => 'created',
                'errors' => $errors,
                'post' => AP_Post::get($newId, $db),
            ];
        }

        $existing = AP_Post::get($id, $db);
        if ($existing === null || $existing->post_type !== $postType) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'not_found',
                'errors' => ['That item could not be found.'],
                'post' => null,
            ];
        }

        $data['post_author'] = self::authorForUpdate($userId, $postType, $input, $existing, $db);

        $ok = AP_Post::update($id, $data, $db);
        if (!$ok) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'error',
                'errors' => ['Could not update the post. Invalid parent or status?'],
                'post' => $existing,
            ];
        }

        self::savePostTaxonomies($id, $postType, $input, $db);
        self::saveArticleExtras($id, $postType, $input, $db);

        // Clear this author's autosave after a successful real save (content is now live).
        if (AP_Post::typeSupports($postType, 'revisions')) {
            $autosave = AP_Post::getAutosave($id, $userId > 0 ? $userId : 0, $db);
            if ($autosave !== null) {
                AP_Post::deleteRevision($autosave->ID, $db);
            }
        }

        return [
            'ok' => true,
            'id' => $id,
            'message_key' => 'updated',
            'errors' => $errors,
            'post' => AP_Post::get($id, $db),
        ];
    }

    /**
     * Whether a posted publish date is YYYY-MM-DD, optionally followed by HH:MM or HH:MM:SS,
     * and names a real calendar date and time.
     */
    private static function isValidPostDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $date, $m) !== 1) {
            return false;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        if (isset($m[4]) && $m[4] !== '') {
            $hour = (int) $m[4];
            $minute = (int) $m[5];
            $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
            if ($hour > 23 || $minute > 59 || $second > 59) {
                return false;
            }
        }

        return true;
    }

    /**
     * Persist categories / tags (and other object taxonomies) from edit form input.
     *
     * @param array<string, mixed> $input
     */
    private static function savePostTaxonomies(
        int $postId,
        string $postType,
        array $input,
        AP_DB $db
    ): void {
        if ($postId < 1 || !class_exists('AP_Taxonomy', false)) {
            return;
        }

        AP_Taxonomy::ensureBuiltins();
        $objectTaxonomies = AP_Taxonomy::getObjectTaxonomies($postType);

        if (in_array('category', $objectTaxonomies, true)) {
            $cats = $input['post_category'] ?? [];
            if (!is_array($cats)) {
                $cats = $cats !== '' && $cats !== null ? [(int) $cats] : [];
            }
            $catIds = array_values(array_filter(array_map('intval', $cats), static fn (int $id): bool => $id > 0));
            AP_Taxonomy::ensureDefaultCategory($db);
            AP_Taxonomy::setObjectTerms($postId, $catIds, 'category', false, $db);
        }

        if (in_array('post_tag', $objectTaxonomies, true)) {
            $taxInput = $input['tax_input'] ?? [];
            $raw = '';
            if (is_array($taxInput) && isset($taxInput['post_tag'])) {
                $raw = (string) $taxInput['post_tag'];
            } elseif (isset($input['tags_input'])) {
                $raw = (string) $input['tags_input'];
            }
            $names = array_values(array_filter(array_map(
                static fn (string $s): string => trim($s),
                preg_split('/\s*,\s*/', $raw) ?: []
            )));
            AP_Taxonomy::setObjectTerms($postId, $names, 'post_tag', false, $db);
        }

        if (in_array('article_topic', $objectTaxonomies, true) && class_exists('AP_Article_Topics', false)) {
            $raw = $input['article_topic'] ?? [];
            if (isset($input['tax_input']) && is_array($input['tax_input']) && isset($input['tax_input']['article_topic'])) {
                $raw = $input['tax_input']['article_topic'];
            }
            if (!is_array($raw)) {
                $raw = $raw !== '' && $raw !== null ? [$raw] : [];
            }
            $extra = trim((string) ($input['article_topic_new'] ?? ''));
            if ($extra !== '') {
                foreach (preg_split('/\s*,\s*/', $extra) ?: [] as $name) {
                    $name = trim((string) $name);
                    if ($name !== '') {
                        $raw[] = $name;
                    }
                }
            }
            AP_Article_Topics::set($postId, $raw, $db);
        }
    }

    /**
     * Persist article series membership and an optional revision note.
     *
     * @param array<string, mixed> $input
     */
    private static function saveArticleExtras(int $postId, string $postType, array $input, ?AP_DB $db): void
    {
        if ($postType !== 'article' || $postId < 1) {
            return;
        }

        if (class_exists('AP_Article_Series', false)) {
            $slug = is_string($input['article_series'] ?? null) ? (string) $input['article_series'] : '';
            $order = (int) ($input['article_series_order'] ?? 0);
            AP_Article_Series::set($postId, $slug, $order, $db);
        }

        if (!class_exists('AP_Article_History', false)) {
            return;
        }
        $note = is_string($input['article_revision_note'] ?? null)
            ? trim((string) $input['article_revision_note'])
            : '';
        if ($note === '') {
            return;
        }
        $revs = class_exists('AP_Post', false) ? AP_Post::getRevisions($postId, [], $db) : [];
        $revId = $revs !== [] ? (int) $revs[0]->ID : 0;
        if ($revId < 1 && class_exists('AP_Post', false)) {
            $revId = AP_Post::saveRevision($postId, $db);
        }
        if ($revId > 0) {
            AP_Article_History::setNote($revId, $note, $db);
        }
    }

    /**
     * Autosave path: write title/content/excerpt into the author's autosave revision.
     *
     * @param array<string, mixed> $input
     *
     * @return array{
     *   ok: bool,
     *   id: int,
     *   message_key: string,
     *   errors: list<string>,
     *   post: ?AP_Post,
     *   revision_id?: int
     * }
     */
    private static function saveAutosave(
        array $input,
        int $userId,
        string $title,
        string $content,
        string $excerpt,
        AP_DB $db
    ): array {
        $id = (int) ($input['post_ID'] ?? $input['ID'] ?? 0);
        if ($id < 1) {
            return [
                'ok' => false,
                'id' => 0,
                'message_key' => 'error',
                'errors' => ['Save the post once before autosave can run.'],
                'post' => null,
            ];
        }

        $existing = AP_Post::get($id, $db);
        if ($existing === null) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'not_found',
                'errors' => ['That item could not be found.'],
                'post' => null,
            ];
        }

        $metaCap = AP_Admin::editMetaCapForPostType($existing->post_type);
        if (!AP_Admin::userCan($userId, $metaCap, $id, $db)) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'error',
                'errors' => ['You do not have permission to edit this item.'],
                'post' => $existing,
            ];
        }

        if (!AP_Post::typeSupports($existing->post_type, 'revisions')) {
            return [
                'ok' => false,
                'id' => $id,
                'message_key' => 'error',
                'errors' => ['This content type does not support autosave.'],
                'post' => $existing,
            ];
        }

        $revisionId = AP_Post::autosave($id, [
            'post_title' => $title,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
        ], $userId > 0 ? $userId : $existing->post_author, $db);

        if ($revisionId < 1) {
            // Unchanged content is not an error — report as success with no-op.
            return [
                'ok' => true,
                'id' => $id,
                'message_key' => 'autosaved',
                'errors' => [],
                'post' => $existing,
                'revision_id' => 0,
            ];
        }

        return [
            'ok' => true,
            'id' => $id,
            'message_key' => 'autosaved',
            'errors' => [],
            'post' => $existing,
            'revision_id' => $revisionId,
        ];
    }

    /**
     * Restore a revision onto its parent (nonce: restore-revision-{id}).
     *
     * @param array<string, mixed> $request
     *
     * @return array{ok: bool, message_key: string, errors: list<string>, parent_id: int}
     */
    public static function processRestoreRevision(array $request, ?AP_DB $db = null, int $actorId = 0): array
    {
        $revisionId = (int) ($request['revision'] ?? $request['revision_id'] ?? 0);
        if ($revisionId < 1) {
            return ['ok' => false, 'message_key' => '', 'errors' => [], 'parent_id' => 0];
        }

        $db = $db ?? ap_db();
        if ($actorId < 1 && function_exists('ap_get_current_user_id')) {
            $actorId = ap_get_current_user_id($db);
        }

        $nonce = (string) ($request['_ap_nonce'] ?? '');
        if (!ap_check_nonce($nonce, 'restore-revision-' . $revisionId, $actorId > 0 ? $actorId : null)) {
            return [
                'ok' => false,
                'message_key' => 'nonce',
                'errors' => ['Security check failed.'],
                'parent_id' => 0,
            ];
        }

        $revision = AP_Post::get($revisionId, $db);
        if ($revision === null || $revision->post_type !== 'revision') {
            return [
                'ok' => false,
                'message_key' => 'not_found',
                'errors' => ['Revision not found.'],
                'parent_id' => 0,
            ];
        }

        $parentId = $revision->post_parent;
        $parent = $parentId > 0 ? AP_Post::get($parentId, $db) : null;
        if ($parent !== null) {
            $metaCap = AP_Admin::editMetaCapForPostType($parent->post_type);
            if (!AP_Admin::userCan($actorId, $metaCap, $parentId, $db)) {
                return [
                    'ok' => false,
                    'message_key' => 'error',
                    'errors' => ['You do not have permission to restore revisions for this item.'],
                    'parent_id' => $parentId,
                ];
            }
        }

        $ok = AP_Post::restoreRevision($revisionId, $db);
        if (!$ok) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'errors' => ['Could not restore that revision.'],
                'parent_id' => $parentId,
            ];
        }

        return [
            'ok' => true,
            'message_key' => 'revision_restored',
            'errors' => [],
            'parent_id' => $parentId,
        ];
    }

    /**
     * Delete a single revision (nonce: delete-revision-{id}).
     *
     * @param array<string, mixed> $request
     *
     * @return array{ok: bool, message_key: string, errors: list<string>, parent_id: int}
     */
    public static function processDeleteRevision(array $request, ?AP_DB $db = null, int $actorId = 0): array
    {
        $revisionId = (int) ($request['revision'] ?? $request['revision_id'] ?? 0);
        if ($revisionId < 1) {
            return ['ok' => false, 'message_key' => '', 'errors' => [], 'parent_id' => 0];
        }

        $db = $db ?? ap_db();
        if ($actorId < 1 && function_exists('ap_get_current_user_id')) {
            $actorId = ap_get_current_user_id($db);
        }

        $nonce = (string) ($request['_ap_nonce'] ?? '');
        if (!ap_check_nonce($nonce, 'delete-revision-' . $revisionId, $actorId > 0 ? $actorId : null)) {
            return [
                'ok' => false,
                'message_key' => 'nonce',
                'errors' => ['Security check failed.'],
                'parent_id' => 0,
            ];
        }

        $revision = AP_Post::get($revisionId, $db);
        if ($revision === null || $revision->post_type !== 'revision') {
            return [
                'ok' => false,
                'message_key' => 'not_found',
                'errors' => ['Revision not found.'],
                'parent_id' => 0,
            ];
        }

        $parentId = $revision->post_parent;
        $parent = $parentId > 0 ? AP_Post::get($parentId, $db) : null;
        if ($parent !== null) {
            $metaCap = AP_Admin::editMetaCapForPostType($parent->post_type);
            if (!AP_Admin::userCan($actorId, $metaCap, $parentId, $db)) {
                return [
                    'ok' => false,
                    'message_key' => 'error',
                    'errors' => ['You do not have permission to delete revisions for this item.'],
                    'parent_id' => $parentId,
                ];
            }
        }

        $ok = AP_Post::deleteRevision($revisionId, $db);
        if (!$ok) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'errors' => ['Could not delete that revision.'],
                'parent_id' => $parentId,
            ];
        }

        return [
            'ok' => true,
            'message_key' => 'revision_deleted',
            'errors' => [],
            'parent_id' => $parentId,
        ];
    }

    /**
     * Single-item trash / untrash / delete via GET row action.
     *
     * @param array<string, mixed> $request
     *
     * @return array{ok: bool, message_key: string, errors: list<string>}
     */
    public static function processRowAction(array $request, ?AP_DB $db = null, int $actorId = 0): array
    {
        $action = (string) ($request['action'] ?? '');
        $id = (int) ($request['post'] ?? 0);
        $allowed = ['trash', 'untrash', 'delete'];
        if (!in_array($action, $allowed, true) || $id < 1) {
            return ['ok' => false, 'message_key' => '', 'errors' => []];
        }

        $db = $db ?? ap_db();
        if ($actorId < 1 && function_exists('ap_get_current_user_id')) {
            $actorId = ap_get_current_user_id($db);
        }

        $nonce = (string) ($request['_ap_nonce'] ?? '');
        if (!ap_check_nonce($nonce, 'post-row-' . $id, $actorId > 0 ? $actorId : null)) {
            return ['ok' => false, 'message_key' => 'nonce', 'errors' => ['Security check failed.']];
        }

        $post = AP_Post::get($id, $db);
        if ($post === null) {
            return ['ok' => false, 'message_key' => 'not_found', 'errors' => ['Not found.']];
        }

        $deleteCap = AP_Admin::deleteMetaCapForPostType($post->post_type);
        $editCap = AP_Admin::editMetaCapForPostType($post->post_type);
        $needed = $action === 'delete' || $action === 'trash' ? $deleteCap : $editCap;
        if (!AP_Admin::userCan($actorId, $needed, $id, $db)) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'errors' => ['You do not have permission to modify this item.'],
            ];
        }

        $ok = match ($action) {
            'trash' => AP_Post::trash($id, $db),
            'untrash' => AP_Post::untrash($id, $db),
            'delete' => AP_Post::delete($id, true, $db),
            default => false,
        };

        if (!$ok) {
            return ['ok' => false, 'message_key' => 'error', 'errors' => ['Action failed.']];
        }

        $key = match ($action) {
            'trash' => 'trashed',
            'untrash' => 'untrashed',
            'delete' => 'deleted',
            default => 'updated',
        };

        return ['ok' => true, 'message_key' => $key, 'errors' => []];
    }

    /**
     * Save title / status / author from the posts-list Quick Edit form.
     *
     * Does not rewrite content, taxonomies, or page attributes. Author
     * assignment uses the same rules as the full edit screen.
     *
     * @param array<string, mixed> $input Typically $_POST.
     *
     * @return array{ok: bool, message_key: string, errors: list<string>, id: int}
     */
    public static function processQuickEdit(array $input, ?AP_DB $db = null, int $actorId = 0): array
    {
        $id = (int) ($input['post_ID'] ?? $input['post'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'message_key' => '', 'errors' => [], 'id' => 0];
        }

        $db = $db ?? ap_db();
        if ($actorId < 1 && function_exists('ap_get_current_user_id')) {
            $actorId = ap_get_current_user_id($db);
        }

        $nonce = (string) ($input['_ap_nonce'] ?? '');
        if (!ap_check_nonce($nonce, 'quick-edit-' . $id, $actorId > 0 ? $actorId : null)) {
            return [
                'ok' => false,
                'message_key' => 'nonce',
                'errors' => ['Security check failed.'],
                'id' => $id,
            ];
        }

        $existing = AP_Post::get($id, $db);
        if ($existing === null) {
            return [
                'ok' => false,
                'message_key' => 'not_found',
                'errors' => ['That item could not be found.'],
                'id' => $id,
            ];
        }

        $postedType = AP_Admin::resolvePostType((string) ($input['post_type'] ?? ''), $existing->post_type);
        if ($postedType !== $existing->post_type) {
            return [
                'ok' => false,
                'message_key' => 'not_found',
                'errors' => ['That item could not be found.'],
                'id' => $id,
            ];
        }

        $metaCap = AP_Admin::editMetaCapForPostType($existing->post_type);
        if (!AP_Admin::userCan($actorId, $metaCap, $id, $db)) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'errors' => ['You do not have permission to edit this item.'],
                'id' => $id,
            ];
        }

        $data = [];
        if (array_key_exists('post_title', $input)) {
            $data['post_title'] = ap_sanitize_text_field((string) $input['post_title']);
        }

        if (array_key_exists('post_status', $input) && is_string($input['post_status'])) {
            $status = self::normalizeStatus($input['post_status']);
            $publicish = in_array($status, ['publish', 'private', 'future'], true);
            if ($publicish) {
                $prev = (string) $existing->post_status;
                $needsPublishCheck = !in_array($prev, ['publish', 'private', 'future'], true)
                    || $prev !== $status;
                if ($needsPublishCheck) {
                    $pubCap = AP_Admin::publishCapabilityForPostType($existing->post_type);
                    if (!AP_Admin::userCan($actorId, $pubCap, null, $db)) {
                        $status = 'pending';
                    }
                }
            }
            $data['post_status'] = $status;
        }

        $data['post_author'] = self::authorForUpdate($actorId, $existing->post_type, $input, $existing, $db);

        $ok = AP_Post::update($id, $data, $db);
        if (!$ok) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'errors' => ['Could not update the post.'],
                'id' => $id,
            ];
        }

        return [
            'ok' => true,
            'message_key' => 'updated',
            'errors' => [],
            'id' => $id,
        ];
    }

    /**
     * Owner <form> for a Quick Edit row (HTML form="" association).
     *
     * The posts list is already a bulk-actions form, so Quick Edit fields
     * live in a table row and submit through this sibling form. The CSRF
     * token lives here so the POST form itself carries `_ap_nonce`; the
     * row repeats the same token via the form attribute.
     */
    public static function renderQuickEditOwnerForm(
        int $postId,
        string $actionUrl,
        int $actorId = 0
    ): string {
        if ($postId < 1) {
            return '';
        }

        $formId = 'ap-quick-edit-form-' . $postId;
        $nonce = ap_create_nonce('quick-edit-' . $postId, $actorId > 0 ? $actorId : null);

        return '<form id="' . ap_esc_attr($formId) . '" method="post" action="'
            . ap_esc_url($actionUrl) . '" class="ap-quick-edit-owner" hidden>'
            . '<input type="hidden" id="ap-qe-owner-nonce-' . $postId
            . '" name="_ap_nonce" value="' . ap_esc_attr($nonce) . '" />'
            . '</form>';
    }

    /**
     * Inline Quick Edit row: title, status, and Author when allowed.
     *
     * Fields use the HTML `form` attribute so they do not nest inside the
     * bulk-actions form. $args['form_id'] must match the owner form id.
     *
     * @param array{
     *   colspan: int,
     *   open?: bool,
     *   form_id: string,
     *   cancel_url: string,
     *   list_status?: string,
     *   search?: string,
     *   cat?: int,
     *   author_users?: list<AP_User>
     * } $args
     */
    public static function renderQuickEditRow(
        AP_Post $post,
        int $actorId,
        array $args,
        ?AP_DB $db = null
    ): string {
        $id = (int) $post->ID;
        if ($id < 1 || $post->post_status === 'trash') {
            return '';
        }

        $colspan = max(1, (int) ($args['colspan'] ?? 1));
        $open = !empty($args['open']);
        $formId = (string) ($args['form_id'] ?? ('ap-quick-edit-form-' . $id));
        $cancelUrl = (string) ($args['cancel_url'] ?? '');
        $listStatus = (string) ($args['list_status'] ?? '');
        $search = (string) ($args['search'] ?? '');
        $cat = (int) ($args['cat'] ?? 0);
        /** @var list<AP_User> $authorUsers */
        $authorUsers = is_array($args['author_users'] ?? null) ? $args['author_users'] : [];

        $formAttr = ap_esc_attr($formId);
        $rowClass = 'ap-quick-edit-row' . ($open ? ' is-open' : '');
        $html = '<tr id="edit-' . $id . '" class="' . $rowClass . '"';
        if (!$open) {
            $html .= ' hidden';
        }
        $html .= '>';
        $html .= '<td colspan="' . $colspan . '">';
        $html .= '<fieldset class="ap-quick-edit">';
        $html .= '<legend>Quick Edit</legend>';

        $html .= '<input type="hidden" form="' . $formAttr . '" name="action" value="quick_edit" />';
        $html .= '<input type="hidden" form="' . $formAttr . '" name="post_ID" value="' . $id . '" />';
        $html .= '<input type="hidden" form="' . $formAttr . '" name="post_type" value="'
            . ap_esc_attr($post->post_type) . '" />';
        if ($listStatus !== '' && $listStatus !== 'all') {
            $html .= '<input type="hidden" form="' . $formAttr . '" name="list_status" value="'
                . ap_esc_attr($listStatus) . '" />';
        }
        if ($search !== '') {
            $html .= '<input type="hidden" form="' . $formAttr . '" name="s" value="'
                . ap_esc_attr($search) . '" />';
        }
        if ($cat > 0) {
            $html .= '<input type="hidden" form="' . $formAttr . '" name="cat" value="' . $cat . '" />';
        }

        $nonce = ap_create_nonce('quick-edit-' . $id, $actorId > 0 ? $actorId : null);
        $html .= '<input type="hidden" form="' . $formAttr . '" id="ap-qe-nonce-' . $id
            . '" name="_ap_nonce" value="' . ap_esc_attr($nonce) . '" />';

        $html .= '<p class="ap-quick-edit-field"><label for="ap-qe-title-' . $id . '">Title</label> ';
        $html .= '<input type="text" form="' . $formAttr . '" name="post_title" id="ap-qe-title-'
            . $id . '" value="' . ap_esc_attr($post->post_title) . '" class="regular-text" /></p>';

        $html .= '<p class="ap-quick-edit-field"><label for="ap-qe-status-' . $id . '">Status</label> ';
        $html .= self::renderStatusSelect($post->post_status, [
            'id' => 'ap-qe-status-' . $id,
            'form' => $formId,
        ]);
        $html .= '</p>';

        if (self::canAssignAuthor($actorId, $post->post_type, $db)) {
            $html .= '<p class="ap-quick-edit-field ap-quick-edit-author">';
            $html .= '<label for="ap-qe-author-' . $id . '">Author</label> ';
            $html .= self::renderAuthorSelect((int) $post->post_author, $post->post_type, $db, [
                'id' => 'ap-qe-author-' . $id,
                'form' => $formId,
                'users' => $authorUsers,
            ]);
            $html .= '</p>';
        }

        $html .= '<p class="ap-quick-edit-actions">';
        $html .= '<button type="submit" form="' . $formAttr . '" class="button button-primary">Update</button> ';
        $html .= '<a class="ap-quick-edit-cancel" href="' . ap_esc_url($cancelUrl) . '">Cancel</a>';
        $html .= '</p>';
        $html .= '</fieldset></td></tr>';

        return $html;
    }

    /**
     * Front-end preview link for a draft, pending, scheduled or private post (AP-012).
     */
    public static function previewUrl(AP_Post $post, ?AP_DB $db = null): string
    {
        $home = rtrim(ap_home_url('/', $db), '/');

        return $home . '/?p=' . (int) $post->ID . '&preview=true';
    }

    /**
     * Render the edit form HTML.
     */
    public static function renderForm(
        ?AP_Post $post,
        string $postType,
        int $userId = 0,
        ?AP_DB $db = null
    ): string {
        AP_Post::ensureBuiltins();
        $db = $db ?? ($post !== null ? null : null);
        $db = $db ?? (function_exists('ap_db') ? ap_db() : null);

        $isNew = $post === null || $post->ID < 1;
        $id = $isNew ? 0 : (int) $post->ID;
        $typeLabel = AP_Admin::postTypeLabel($postType, true);
        $title = $isNew ? '' : $post->post_title;
        $content = $isNew ? '' : $post->post_content;
        $excerpt = $isNew ? '' : $post->post_excerpt;
        $slug = $isNew ? '' : $post->post_name;
        $status = $isNew ? 'draft' : $post->post_status;
        $password = $isNew ? '' : $post->post_password;
        $commentStatus = $isNew
            ? ($postType === 'page'
                ? 'closed'
                : ($postType === 'article' && class_exists('AP_Article_Settings', false)
                    ? AP_Article_Settings::defaultCommentStatus($db)
                    : 'open'))
            : $post->comment_status;
        $parent = $isNew ? 0 : $post->post_parent;
        $menuOrder = $isNew ? 0 : $post->menu_order;
        $currentAuthor = $userId;
        if (!$isNew && $post instanceof AP_Post && $post->post_author > 0) {
            $currentAuthor = (int) $post->post_author;
        }
        $pageTemplate = 'default';
        $sticky = false;
        $showInNav = true;
        if (!$isNew && $db instanceof AP_DB) {
            $pageTemplate = AP_Post::getPageTemplate($id, $db);
            $sticky = AP_Post::getMeta($id, AP_Post::STICKY_META, true, $db) === '1';
            $showInNav = AP_Post::showsInNav($id, $db);
        } elseif (!$isNew) {
            $pageTemplate = AP_Post::getPageTemplate($id);
            $sticky = $post->isSticky();
            $showInNav = AP_Post::showsInNav($id);
        }

        $visibility = 'public';
        if ($status === 'private') {
            $visibility = 'private';
        } elseif ($password !== '') {
            $visibility = 'password';
        }

        $nonceAction = $isNew ? 'new-post' : 'update-post-' . $id;
        $formAction = $isNew
            ? AP_Admin::url('post-new.php', ['post_type' => $postType])
            : AP_Admin::url('post.php', ['post' => $id, 'action' => 'edit']);

        $html = '<form method="post" action="' . ap_esc_url($formAction)
            . '" id="ap-post-edit-form" class="ap-post-edit-form">';
        $html .= ap_nonce_field($nonceAction, '_ap_nonce', true, $userId > 0 ? $userId : null);
        $html .= '<input type="hidden" name="post_ID" value="' . $id . '" />';
        $html .= '<input type="hidden" name="post_type" value="' . ap_esc_attr($postType) . '" />';

        $html .= '<div class="ap-edit-layout">';
        $html .= '<div class="ap-edit-main">';

        // Title
        $html .= '<div class="ap-field ap-field-title">';
        $html .= '<label for="title" class="screen-reader-text">Title</label>';
        $html .= '<input type="text" name="post_title" id="title" size="30" value="'
            . ap_esc_attr($title) . '" placeholder="Add title" autofocus />';
        $html .= '</div>';

        // Slug
        $html .= '<div class="ap-field ap-field-slug">';
        $html .= '<label for="post_name">Slug</label> ';
        $html .= '<input type="text" name="post_name" id="post_name" value="'
            . ap_esc_attr($slug) . '" class="regular-text" />';
        if (
            !$isNew
            && $post instanceof AP_Post
            && function_exists('ap_get_permalink')
            && class_exists('AP_Rewrite', false)
        ) {
            $permalink = ap_get_permalink($post);
            if ($permalink !== '') {
                $html .= ' <span class="ap-permalink-hint">Permalink: <a href="'
                    . ap_esc_url($permalink) . '"><code>'
                    . ap_esc_html($permalink) . '</code></a></span>';
            } elseif ($slug !== '') {
                $html .= ' <span class="ap-permalink-hint">Permalink slug: <code>'
                    . ap_esc_html($slug) . '</code></span>';
            }
        } elseif (!$isNew && $slug !== '') {
            $html .= ' <span class="ap-permalink-hint">Permalink slug: <code>'
                . ap_esc_html($slug) . '</code></span>';
        }
        $html .= '</div>';

        // Content — visual WYSIWYG editor (formatted preview while editing).
        $html .= '<div class="ap-field ap-field-content">';
        $editorMode = class_exists('AP_Editor', false)
            ? AP_Editor::modeForContext($postType === 'page' ? 'page' : 'post')
            : 'visual';
        if (class_exists('AP_Editor', false)) {
            $html .= AP_Editor::render([
                'id' => 'content',
                'name' => 'post_content',
                'value' => $content,
                'mode' => $editorMode,
                'rows' => 16,
                'class' => 'large-text',
                'label' => 'Content',
                'description' => 'Visual editor: formatting appears as you type, matching the '
                    . 'published look. Toolbar buttons apply bold, lists, headings, links, and more.',
                'wrap_class' => 'ap-editor--admin',
            ]);
        } else {
            $html .= '<label for="content">Content</label>';
            $html .= '<textarea name="post_content" id="content" rows="16" class="large-text">'
                . ap_esc_textarea($content) . '</textarea>';
        }
        $html .= '</div>';

        // Excerpt (posts primarily; optional for pages)
        if (AP_Post::typeSupports($postType, 'excerpt') || $postType === 'post') {
            $html .= '<div class="ap-field ap-field-excerpt ap-metabox">';
            $html .= '<h3 class="ap-metabox-title">Excerpt</h3>';
            $html .= '<textarea name="post_excerpt" id="excerpt" rows="3" class="large-text">'
                . ap_esc_textarea($excerpt) . '</textarea>';
            $html .= '</div>';
        }

        $html .= '</div>'; // main

        // Sidebar
        $html .= '<div class="ap-edit-sidebar">';

        // Publish box
        $html .= '<div class="ap-metabox ap-metabox-publish">';
        $html .= '<h3 class="ap-metabox-title">Publish</h3>';
        $html .= '<div class="ap-metabox-body">';
        $html .= '<p><label for="post_status">Status</label><br />';
        $html .= self::renderStatusSelect($status);
        $html .= '</p>';

        $html .= '<p><strong>Visibility</strong><br />';
        $html .= '<label><input type="radio" name="visibility" value="public"'
            . ($visibility === 'public' ? ' checked' : '') . ' /> Public</label><br />';
        $html .= '<label><input type="radio" name="visibility" value="password"'
            . ($visibility === 'password' ? ' checked' : '') . ' /> Password protected</label><br />';
        $html .= '<label><input type="radio" name="visibility" value="private"'
            . ($visibility === 'private' ? ' checked' : '') . ' /> Private</label>';
        $html .= '</p>';
        $html .= '<p><label for="post_password">Password</label><br />';
        $html .= '<input type="text" name="post_password" id="post_password" value="'
            . ap_esc_attr($password) . '" class="regular-text" autocomplete="off" />';
        $html .= '</p>';

        $html .= '<p><label for="post_date">Publish date</label><br />';
        $dateVal = $isNew ? '' : ($post->post_date ?? '');
        $html .= '<input type="text" name="post_date" id="post_date" value="'
            . ap_esc_attr($dateVal) . '" placeholder="YYYY-MM-DD HH:MM:SS" class="regular-text" />';
        $html .= '</p>';

        $html .= '<div class="ap-publish-actions">';
        if (!$isNew && $status !== 'trash') {
            $trashUrl = AP_Admin::url('edit.php', [
                'post_type' => $postType,
                'action' => 'trash',
                'post' => $id,
                '_ap_nonce' => ap_create_nonce('post-row-' . $id, $userId > 0 ? $userId : null),
            ]);
            $html .= '<a class="submitdelete" href="' . ap_esc_url($trashUrl) . '">Move to Trash</a> ';
        }
        $html .= '<button type="submit" name="save_action" value="draft" class="button">'
            . 'Save Draft</button> ';
        if (!$isNew && AP_Post::typeSupports($postType, 'revisions')) {
            $html .= '<button type="submit" name="save_action" value="autosave" class="button">'
                . 'Autosave</button> ';
        }
        if (!$isNew && $post !== null && !in_array($status, ['publish', 'trash'], true)) {
            $html .= '<a class="button ap-preview-button" target="_blank" rel="noopener" href="'
                . ap_esc_url(self::previewUrl($post, $db)) . '">Preview</a> ';
        }
        $primaryLabel = ($status === 'publish' && !$isNew) ? 'Update' : 'Publish';
        $html .= '<button type="submit" name="save_action" value="publish" '
            . 'class="button button-primary">' . $primaryLabel . '</button>';
        $html .= '</div>';
        $html .= '</div></div>';

        // Author picker: only for actors who may edit others' posts/pages.
        if (self::canAssignAuthor($userId, $postType, $db)) {
            $html .= self::renderAuthorMetabox($currentAuthor, $postType, $db);
        }

        // Revisions metabox
        if (!$isNew && AP_Post::typeSupports($postType, 'revisions') && $db instanceof AP_DB) {
            $html .= self::renderRevisionsMetabox($id, $postType, $userId, $db);
        }

        // Page attributes
        if (AP_Post::typeIsHierarchical($postType)) {
            $html .= '<div class="ap-metabox">';
            $html .= '<h3 class="ap-metabox-title">Page Attributes</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= '<p><label for="post_parent">Parent</label><br />';
            $html .= self::renderParentSelect($postType, $parent, $id, $db);
            $html .= '</p>';
            $html .= '<p><label for="menu_order">Order</label><br />';
            $html .= '<input type="number" name="menu_order" id="menu_order" value="'
                . (int) $menuOrder . '" class="small-text" />';
            $html .= '</p>';
            $html .= '<p><label for="page_template">Template</label><br />';
            $html .= '<select name="page_template" id="page_template">';
            $html .= '<option value="default"' . ($pageTemplate === 'default' ? ' selected' : '')
                . '>Default template</option>';
            // Theme templates land later; free-form slug allowed for now.
            if ($pageTemplate !== 'default' && $pageTemplate !== '') {
                $html .= '<option value="' . ap_esc_attr($pageTemplate) . '" selected>'
                    . ap_esc_html($pageTemplate) . '</option>';
            }
            $html .= '</select></p>';
            if ($postType === 'page') {
                // Hidden + checkbox so an unchecked state still posts a value.
                $html .= '<p class="ap-field-show-in-nav">';
                $html .= '<input type="hidden" name="show_in_nav" value="0" />';
                $html .= '<label for="show_in_nav">'
                    . '<input type="checkbox" name="show_in_nav" id="show_in_nav" value="1"'
                    . ($showInNav ? ' checked' : '') . ' /> '
                    . 'Show in navigation</label>';
                $html .= '<br /><span class="description">Include this page in the automatic '
                    . 'primary navigation (when no custom menu is assigned), the Pages widget, '
                    . 'and the Pages list under Appearance → Menus. Uncheck to keep the page '
                    . 'published but out of those lists.</span>';
                $html .= '</p>';
            }
            $html .= '</div></div>';
        }

        // Discussion
        if (AP_Post::typeSupports($postType, 'comments') || $postType === 'post') {
            $html .= '<div class="ap-metabox">';
            $html .= '<h3 class="ap-metabox-title">Discussion</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= '<label><input type="checkbox" name="comment_status" value="open"'
                . ($commentStatus === 'open' ? ' checked' : '') . ' /> Allow comments</label>';
            $html .= '</div></div>';
        }

        // Categories (posts + other types that register category)
        if (
            class_exists('AP_Taxonomy', false)
            && class_exists('AP_Admin_Terms', false)
            && in_array('category', AP_Taxonomy::getObjectTaxonomies($postType), true)
        ) {
            $selectedCats = [];
            if (!$isNew && $db instanceof AP_DB) {
                $selectedCats = AP_Taxonomy::getObjectTerms($id, 'category', ['fields' => 'ids'], $db);
                /** @var list<int> $selectedCats */
            }
            $html .= '<div class="ap-metabox ap-metabox-categories">';
            $html .= '<h3 class="ap-metabox-title">Categories</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= AP_Admin_Terms::renderCategoryChecklist($selectedCats, $db instanceof AP_DB ? $db : null);
            $html .= '<p class="description"><a href="'
                . ap_esc_url(AP_Admin::url('edit-tags.php', ['taxonomy' => 'category']))
                . '">Manage categories</a></p>';
            $html .= '</div></div>';
        }

        // Tags
        if (
            class_exists('AP_Taxonomy', false)
            && class_exists('AP_Admin_Terms', false)
            && in_array('post_tag', AP_Taxonomy::getObjectTaxonomies($postType), true)
        ) {
            $tagObjs = [];
            if (!$isNew && $db instanceof AP_DB) {
                $tagObjs = AP_Taxonomy::getObjectTerms($id, 'post_tag', ['fields' => 'all'], $db);
            }
            $html .= '<div class="ap-metabox ap-metabox-tags">';
            $html .= '<h3 class="ap-metabox-title">Tags</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= AP_Admin_Terms::renderTagsInput(is_array($tagObjs) ? $tagObjs : []);
            $html .= '<p class="description"><a href="'
                . ap_esc_url(AP_Admin::url('edit-tags.php', ['taxonomy' => 'post_tag']))
                . '">Manage tags</a></p>';
            $html .= '</div></div>';
        }

        if ($postType === 'article') {
            $selectedTopics = [];
            $seriesSlug = '';
            $seriesOrder = 0;
            if (!$isNew && $db instanceof AP_DB) {
                if (class_exists('AP_Article_Topics', false)) {
                    $selectedTopics = AP_Article_Topics::get($id, $db);
                }
                if (class_exists('AP_Article_Series', false)) {
                    $seriesSlug = AP_Article_Series::slug($id, $db);
                    $seriesOrder = AP_Article_Series::order($id, $db);
                }
            }
            $selectedIds = [];
            foreach ($selectedTopics as $term) {
                $selectedIds[] = (int) ($term->term_id ?? 0);
            }
            $html .= '<div class="ap-metabox ap-metabox-article-topics">';
            $html .= '<h3 class="ap-metabox-title">Topics</h3>';
            $html .= '<div class="ap-metabox-body">';
            if (class_exists('AP_Taxonomy', false) && $db instanceof AP_DB) {
                $allTopics = AP_Taxonomy::getTerms('article_topic', ['hide_empty' => false], $db);
                foreach ($allTopics as $term) {
                    $tid = (int) ($term->term_id ?? 0);
                    $tname = (string) ($term->name ?? '');
                    $html .= '<label><input type="checkbox" name="article_topic[]" value="'
                        . (string) $tid . '"'
                        . (in_array($tid, $selectedIds, true) ? ' checked' : '')
                        . ' /> ' . ap_esc_html($tname) . '</label><br />';
                }
            }
            $html .= '<p><label for="article_topic_new">Add topics</label><br />'
                . '<input type="text" name="article_topic_new" id="article_topic_new" class="widefat" '
                . 'placeholder="comma-separated names" /></p>';
            $html .= '<p class="description"><a href="'
                . ap_esc_url(AP_Admin::url('edit-tags.php', ['taxonomy' => 'article_topic']))
                . '">Manage topics</a></p>';
            $html .= '</div></div>';

            $html .= '<div class="ap-metabox ap-metabox-article-series">';
            $html .= '<h3 class="ap-metabox-title">Series</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= '<p><label for="article_series">Series slug</label><br />'
                . '<input type="text" name="article_series" id="article_series" class="widefat" value="'
                . ap_esc_attr($seriesSlug) . '" /></p>';
            $html .= '<p><label for="article_series_order">Order in series</label><br />'
                . '<input type="number" name="article_series_order" id="article_series_order" min="0" value="'
                . (string) $seriesOrder . '" /></p>';
            $html .= '</div></div>';

            $html .= '<div class="ap-metabox ap-metabox-article-note">';
            $html .= '<h3 class="ap-metabox-title">Revision note</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= '<p><label for="article_revision_note">Note for this update</label><br />'
                . '<textarea name="article_revision_note" id="article_revision_note" rows="3" class="widefat"></textarea></p>';
            $html .= '</div></div>';
        }

        // Sticky (posts)
        if ($postType === 'post') {
            $html .= '<div class="ap-metabox">';
            $html .= '<h3 class="ap-metabox-title">Sticky</h3>';
            $html .= '<div class="ap-metabox-body">';
            $html .= '<label><input type="checkbox" name="sticky" value="1"'
                . ($sticky ? ' checked' : '') . ' /> Stick this post to the front page</label>';
            $html .= '</div></div>';
        }

        $html .= '</div>'; // sidebar
        $html .= '</div>'; // layout
        $html .= '</form>';

        // Unused var silence for future screen title.
        unset($typeLabel);

        return $html;
    }

    /**
     * Sidebar revisions summary + link to full history.
     */
    public static function renderRevisionsMetabox(
        int $postId,
        string $postType,
        int $userId,
        AP_DB $db
    ): string {
        $count = AP_Post::countRevisions($postId, false, $db);
        $autosave = AP_Post::getAutosave($postId, $userId > 0 ? $userId : 0, $db);
        $historyUrl = AP_Admin::url('revision.php', [
            'post' => $postId,
            'post_type' => $postType,
        ]);

        $html = '<div class="ap-metabox ap-metabox-revisions">';
        $html .= '<h3 class="ap-metabox-title">Revisions</h3>';
        $html .= '<div class="ap-metabox-body">';
        if ($count < 1 && $autosave === null) {
            $html .= '<p class="description">No revisions yet. Revisions are saved '
                . 'when you update title, content, or excerpt.</p>';
        } else {
            $html .= '<p>';
            $html .= $count === 1
                ? '1 revision'
                : (string) $count . ' revisions';
            if ($autosave !== null) {
                $html .= ' · autosave available';
            }
            $html .= '</p>';
            $html .= '<p><a href="' . ap_esc_url($historyUrl) . '">Browse history</a></p>';
        }
        $html .= '</div></div>';

        return $html;
    }

    /**
     * Full revision history list HTML for revision.php.
     */
    public static function renderRevisionsList(
        AP_Post $parent,
        int $userId = 0,
        ?AP_DB $db = null
    ): string {
        $db = $db ?? ap_db();
        $revisions = AP_Post::getRevisions($parent->ID, [
            'include_autosaves' => true,
            'limit' => 0,
        ], $db);

        $html = '<div class="ap-revisions-list">';
        if ($revisions === []) {
            $html .= '<p>No revisions have been saved for this item yet.</p>';
            $html .= '</div>';

            return $html;
        }

        $html .= '<table class="ap-list-table widefat striped">';
        $html .= '<thead><tr>';
        $html .= '<th scope="col">Date</th>';
        $html .= '<th scope="col">Title</th>';
        $html .= '<th scope="col">Type</th>';
        $html .= '<th scope="col">Actions</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($revisions as $rev) {
            $isAutosave = AP_Post::isAutosave($rev);
            $date = $rev->post_modified !== '' ? $rev->post_modified : $rev->post_date;
            $title = $rev->post_title !== '' ? $rev->post_title : '(no title)';
            $typeLabel = $isAutosave ? 'Autosave' : 'Revision';

            $restoreUrl = AP_Admin::url('revision.php', [
                'post' => $parent->ID,
                'action' => 'restore',
                'revision' => $rev->ID,
                '_ap_nonce' => ap_create_nonce(
                    'restore-revision-' . $rev->ID,
                    $userId > 0 ? $userId : null
                ),
            ]);
            $deleteUrl = AP_Admin::url('revision.php', [
                'post' => $parent->ID,
                'action' => 'delete',
                'revision' => $rev->ID,
                '_ap_nonce' => ap_create_nonce(
                    'delete-revision-' . $rev->ID,
                    $userId > 0 ? $userId : null
                ),
            ]);

            $html .= '<tr>';
            $html .= '<td>' . ap_esc_html($date) . '</td>';
            $html .= '<td>' . ap_esc_html($title) . '</td>';
            $html .= '<td>' . ap_esc_html($typeLabel) . '</td>';
            $html .= '<td class="ap-row-actions">';
            $html .= '<a href="' . ap_esc_url($restoreUrl) . '">Restore</a>';
            $html .= ' | <a class="submitdelete" href="' . ap_esc_url($deleteUrl) . '">Delete</a>';
            $html .= '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Whether the actor may set the author of a post or page in the ACP.
     *
     * Gated by edit_others_posts / edit_others_pages. Authors editing their
     * own content do not have those caps and do not see the Author field.
     */
    public static function canAssignAuthor(int $userId, string $postType, ?AP_DB $db = null): bool
    {
        if ($userId < 1) {
            return false;
        }

        $cap = AP_Admin::editOthersCapabilityForPostType($postType);

        return AP_Admin::userCan($userId, $cap, null, $db);
    }

    /**
     * Author id to stamp on insert.
     *
     * When the actor may assign authors, persist a posted living owner of
     * this type. Otherwise (no cap, missing field, or a crafted id they
     * may not assign) use the logged-in user.
     *
     * @param array<string, mixed> $input
     */
    private static function authorForInsert(
        int $actorId,
        string $postType,
        array $input,
        AP_DB $db
    ): int {
        return self::resolvePostedAuthor($actorId, $postType, $input, $db, max(0, $actorId));
    }

    /**
     * Author id to stamp on update.
     *
     * When the actor may assign authors, persist a posted living owner of
     * this type. Otherwise keep the existing author. An empty author
     * column is elevated to the logged-in user.
     *
     * @param array<string, mixed> $input
     */
    private static function authorForUpdate(
        int $actorId,
        string $postType,
        array $input,
        AP_Post $existing,
        AP_DB $db
    ): int {
        $fallback = (int) $existing->post_author;
        if ($fallback < 1) {
            $fallback = max(0, $actorId);
        }

        return self::resolvePostedAuthor($actorId, $postType, $input, $db, $fallback);
    }

    /**
     * Posted author when the actor may assign a living owner of this type.
     *
     * @param array<string, mixed> $input
     */
    private static function resolvePostedAuthor(
        int $actorId,
        string $postType,
        array $input,
        AP_DB $db,
        int $fallback
    ): int {
        if (!self::canAssignAuthor($actorId, $postType, $db)) {
            return $fallback;
        }

        $posted = self::postedAuthorId($input);
        if ($posted > 0 && self::userCanOwnPostType($posted, $postType, $db)) {
            return $posted;
        }

        return $fallback;
    }

    /**
     * Positive author id from a form bag, or 0 when missing or crafted.
     *
     * Only a positive integer or digit string is accepted. Arrays and
     * other non-scalar values are ignored so a crafted POST cannot
     * coerce to user 1 via `(int) array`.
     *
     * @param array<string, mixed> $input
     */
    private static function postedAuthorId(array $input): int
    {
        if (!array_key_exists('post_author', $input)) {
            return 0;
        }

        $raw = $input['post_author'];
        if (is_int($raw)) {
            return $raw > 0 ? $raw : 0;
        }
        if (is_string($raw) && $raw !== '' && ctype_digit($raw)) {
            $id = (int) $raw;

            return $id > 0 ? $id : 0;
        }

        return 0;
    }

    /**
     * Whether a living, active user may own this post type.
     *
     * Posts require edit_posts; pages require edit_pages. Missing users,
     * pending verification, and forum-banned accounts (user_status !== 0)
     * cannot own content.
     */
    public static function userCanOwnPostType(int $userId, string $postType, ?AP_DB $db = null): bool
    {
        if ($userId < 1 || !class_exists('AP_User', false)) {
            return false;
        }

        $user = AP_User::getById($userId, $db);
        if ($user === null || $user->user_status !== 0) {
            return false;
        }

        return self::userHasOwnCap($userId, $postType, $db);
    }

    /**
     * Sidebar Author metabox with a <select> of assignable users.
     */
    private static function renderAuthorMetabox(int $selected, string $postType, ?AP_DB $db): string
    {
        $html = '<div class="ap-metabox ap-metabox-author">';
        $html .= '<h3 class="ap-metabox-title">Author</h3>';
        $html .= '<div class="ap-metabox-body">';
        $html .= '<p><label for="post_author" class="screen-reader-text">Author</label>';
        $html .= self::renderAuthorSelect($selected, $postType, $db);
        $html .= '</p>';
        $html .= '</div></div>';

        return $html;
    }

    /**
     * Author <select> of living, active users who can own this type.
     *
     * @param array{
     *   name?: string,
     *   id?: string,
     *   form?: string,
     *   users?: list<AP_User>
     * } $args
     */
    private static function renderAuthorSelect(
        int $selected,
        string $postType,
        ?AP_DB $db,
        array $args = []
    ): string {
        $name = (string) ($args['name'] ?? 'post_author');
        $idAttr = (string) ($args['id'] ?? 'post_author');
        $form = (string) ($args['form'] ?? '');
        $html = '<select name="' . ap_esc_attr($name) . '" id="' . ap_esc_attr($idAttr) . '"';
        if ($form !== '') {
            $html .= ' form="' . ap_esc_attr($form) . '"';
        }
        $html .= '>';
        /** @var list<AP_User>|null $preset */
        $preset = isset($args['users']) && is_array($args['users']) ? $args['users'] : null;
        $users = $preset !== null && $preset !== []
            ? $preset
            : self::authorCandidates($postType, $selected, $db);
        $selectedFound = false;
        foreach ($users as $user) {
            $label = $user->display_name !== '' ? $user->display_name : $user->user_login;
            if ($label === '') {
                $label = (string) $user->ID;
            }
            $isSelected = $selected === $user->ID;
            if ($isSelected) {
                $selectedFound = true;
            }
            $html .= '<option value="' . (int) $user->ID . '"'
                . ($isSelected ? ' selected' : '') . '>'
                . ap_esc_html($label) . '</option>';
        }
        if (!$selectedFound) {
            $html .= '<option value="' . max(0, $selected) . '" selected>'
                . ap_esc_html($selected > 0 ? (string) $selected : '(none)')
                . '</option>';
        }
        $html .= '</select>';

        return $html;
    }

    /**
     * Living, active users who may own this post type.
     *
     * Ownership is edit_posts (posts) or edit_pages (pages). Pending or
     * banned accounts (user_status !== 0) are omitted. Deleted users are
     * not in the table and do not appear.
     *
     * $includeId, when greater than 0, stays in the list even if that
     * account is inactive or lost the ownership cap, so an edit screen
     * can keep the current author selected.
     *
     * @return list<AP_User>
     */
    public static function authorCandidates(
        string $postType,
        int $includeId = 0,
        ?AP_DB $db = null
    ): array {
        $db = $db ?? (function_exists('ap_db') ? ap_db() : null);
        if (!$db instanceof AP_DB || !class_exists('AP_User', false)) {
            return [];
        }

        $users = AP_User::query([
            'orderby' => 'display_name',
            'order' => 'ASC',
            'number' => 0,
        ], $db);

        $out = [];
        $seen = [];
        foreach ($users as $user) {
            $id = $user->ID;
            if ($id < 1 || isset($seen[$id])) {
                continue;
            }
            $eligible = $user->user_status === 0
                && self::userHasOwnCap($id, $postType, $db);
            if (!$eligible && $id !== $includeId) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $user;
        }

        if ($includeId > 0 && !isset($seen[$includeId])) {
            $extra = AP_User::getById($includeId, $db);
            if ($extra !== null) {
                $out[] = $extra;
            }
        }

        return $out;
    }

    /**
     * Primitive ownership cap for this type (edit_posts / edit_pages).
     */
    private static function userHasOwnCap(int $userId, string $postType, ?AP_DB $db): bool
    {
        if ($userId < 1 || !class_exists('AP_Roles', false)) {
            return false;
        }

        $ownCap = AP_Admin::editCapabilityForPostType($postType);

        return AP_Roles::userCan($userId, $ownCap, null, $db);
    }

    /**
     * @param array{name?: string, id?: string, form?: string} $args
     */
    private static function renderStatusSelect(string $current, array $args = []): string
    {
        $options = [
            'draft' => 'Draft',
            'pending' => 'Pending Review',
            'publish' => 'Published',
            'private' => 'Private',
            'future' => 'Scheduled',
        ];
        $name = (string) ($args['name'] ?? 'post_status');
        $idAttr = (string) ($args['id'] ?? 'post_status');
        $form = (string) ($args['form'] ?? '');
        $html = '<select name="' . ap_esc_attr($name) . '" id="' . ap_esc_attr($idAttr) . '"';
        if ($form !== '') {
            $html .= ' form="' . ap_esc_attr($form) . '"';
        }
        $html .= '>';
        foreach ($options as $value => $label) {
            $sel = $current === $value ? ' selected' : '';
            $html .= '<option value="' . ap_esc_attr($value) . '"' . $sel . '>'
                . ap_esc_html($label) . '</option>';
        }
        // If current is trash / auto-draft, still show it disabled-ish.
        if (!isset($options[$current]) && $current !== '') {
            $html .= '<option value="' . ap_esc_attr($current) . '" selected>'
                . ap_esc_html($current) . '</option>';
        }
        $html .= '</select>';

        return $html;
    }

    private static function renderParentSelect(
        string $postType,
        int $selected,
        int $excludeId,
        ?AP_DB $db
    ): string {
        $html = '<select name="post_parent" id="post_parent">';
        $html .= '<option value="0">(no parent)</option>';

        if ($db instanceof AP_DB) {
            $pages = AP_Post::query([
                'post_type' => $postType,
                'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
                'orderby' => 'menu_order',
                'order' => 'ASC',
                'limit' => 0,
                'exclude' => $excludeId > 0 ? [$excludeId] : [],
            ], $db);

            // Exclude self and descendants to prevent cycles in the UI.
            $exclude = [];
            if ($excludeId > 0) {
                $exclude[$excludeId] = true;
                // Cheap: skip posts that would cycle (ancestors of exclude are OK; children not).
                foreach ($pages as $p) {
                    if (AP_Post::wouldCreateCycle($excludeId, $p->ID, $db)) {
                        // wouldCreateCycle(id, newParent): true if id is ancestor of newParent
                        // — meaning selecting $p as parent of $excludeId creates a cycle
                        // when $excludeId is ancestor of $p. So exclude descendants of self.
                        $exclude[$p->ID] = true;
                    }
                }
            }

            foreach ($pages as $p) {
                if (isset($exclude[$p->ID])) {
                    continue;
                }
                $depth = count(AP_Post::getAncestorIds($p->ID, $db));
                $pad = str_repeat('— ', $depth);
                $label = $p->post_title !== '' ? $p->post_title : '(no title)';
                $sel = $selected === $p->ID ? ' selected' : '';
                $html .= '<option value="' . (int) $p->ID . '"' . $sel . '>'
                    . ap_esc_html($pad . $label) . '</option>';
            }
        }

        $html .= '</select>';

        return $html;
    }

    private static function normalizeStatus(string $status): string
    {
        $status = strtolower(trim($status));
        $status = preg_replace('/[^a-z0-9_\-]/', '', $status) ?? '';
        if ($status === '' || !AP_Post::statusExists($status)) {
            return 'draft';
        }
        if (in_array($status, ['trash', 'auto-draft', 'inherit'], true)) {
            return 'draft';
        }

        return $status;
    }
}

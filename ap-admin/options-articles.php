<?php

/**
 * Settings — Articles (module-gated).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

require_once __DIR__ . '/admin-bootstrap.php';

AP_Admin::requireCapability('manage_options');

if (!AP_Options::isModuleEnabled('articles')) {
    AP_Admin::denyAccess('The Articles module is disabled. Enable it under Settings → Modules.');
}

AP_Admin::consumeQueryNotice();

$userId = ap_get_current_user_id();
$db = ap_db();

if (AP_Settings::isSaveRequest('articles')) {
    if (!AP_Settings::verifyNonce('articles', $userId > 0 ? $userId : null)) {
        AP_Admin::addNotice('Security check failed. Please try again.', 'error');
    } else {
        $ok = AP_Article_Settings::update($_POST, $db);
        if ($ok) {
            AP_Admin::redirect(AP_Admin::url('options-articles.php', ['message' => 'articles_saved']));
        }
        AP_Admin::addNotice('Could not save article settings.', 'error');
        AP_Settings::flushErrorsToAdmin();
    }
}

$base = AP_Article_Settings::base($db);
$perPage = (int) AP_Options::get(AP_Article_Settings::OPTION_PER_PAGE, 0, $db);
$tocOn = AP_Article_Settings::tocEnabled($db);
$tocMin = AP_Article_Settings::tocMinHeadings($db);
$tocDepth = AP_Article_Settings::tocMaxDepth($db);
$historyOn = AP_Article_Settings::showHistory($db);
$seriesOn = AP_Article_Settings::showSeries($db);
$bylineOn = AP_Article_Settings::showByline($db);
$commentDefault = AP_Article_Settings::defaultCommentStatus($db);
$blogPerPage = AP_Options::postsPerPage($db);

$ap_admin_title = 'Article Settings';
$ap_admin_screen = 'options-articles';
require __DIR__ . '/admin-header.php';
?>
<div class="ap-page-header">
    <h1>Article Settings</h1>
</div>

<p>URL, archive size, table of contents, and what a public article shows. These
    apply to the Articles module, not to blog posts. The Discussion screen still
    holds the default comment setting for new blog posts (its "Default article
    settings" legend refers to posts, not this module).</p>

<form method="post" action="" class="ap-form ap-form--settings">
    <?php AP_Settings::settingsFields('articles'); ?>

    <fieldset class="ap-fieldset">
        <legend>URLs and archives</legend>
        <p class="ap-field">
            <label for="article_base">URL base slug</label><br>
            <input type="text" class="regular-text" id="article_base" name="article_base"
                value="<?php echo ap_esc_attr($base); ?>" maxlength="64">
            <span class="description" style="display:block;margin-top:0.25rem;">
                Public paths are <?php echo ap_esc_html('/' . $base . '/{slug}/ and /' . $base . '/topic/{slug}/'); ?>.
                Default: articles.
            </span>
        </p>
        <p class="ap-field">
            <label for="article_per_page">Articles per archive page</label><br>
            <input type="number" class="small-text" id="article_per_page" name="article_per_page"
                min="0" max="100" value="<?php echo (int) $perPage; ?>">
            <span class="description" style="display:block;margin-top:0.25rem;">
                0 uses the blog "posts per page" value (currently <?php echo (int) $blogPerPage; ?>).
            </span>
        </p>
    </fieldset>

    <fieldset class="ap-fieldset">
        <legend>Table of contents</legend>
        <p>
            <label>
                <input type="checkbox" name="article_toc" value="1"
                    <?php echo $tocOn ? 'checked' : ''; ?>>
                Show a table of contents
            </label>
        </p>
        <p class="ap-field">
            <label for="article_toc_min_headings">Minimum headings before the TOC shows</label><br>
            <input type="number" class="small-text" id="article_toc_min_headings"
                name="article_toc_min_headings" min="1" max="50"
                value="<?php echo (int) $tocMin; ?>">
        </p>
        <p class="ap-field">
            <label for="article_toc_max_depth">Maximum heading depth</label><br>
            <select id="article_toc_max_depth" name="article_toc_max_depth">
                <option value="2"<?php echo $tocDepth === 2 ? ' selected' : ''; ?>>h2</option>
                <option value="3"<?php echo $tocDepth === 3 ? ' selected' : ''; ?>>h3</option>
                <option value="4"<?php echo $tocDepth === 4 ? ' selected' : ''; ?>>h4</option>
            </select>
        </p>
    </fieldset>

    <fieldset class="ap-fieldset">
        <legend>Public display</legend>
        <p>
            <label>
                <input type="checkbox" name="article_show_history" value="1"
                    <?php echo $historyOn ? 'checked' : ''; ?>>
                Show revision history publicly
            </label>
        </p>
        <p>
            <label>
                <input type="checkbox" name="article_show_series" value="1"
                    <?php echo $seriesOn ? 'checked' : ''; ?>>
                Show series navigation
            </label>
        </p>
        <p>
            <label>
                <input type="checkbox" name="article_show_byline" value="1"
                    <?php echo $bylineOn ? 'checked' : ''; ?>>
                Show author and last-updated date
            </label>
        </p>
    </fieldset>

    <fieldset class="ap-fieldset">
        <legend>Comments on new articles</legend>
        <p>
            <label>
                <input type="checkbox" name="article_default_comment_status" value="open"
                    <?php echo $commentDefault === 'open' ? 'checked' : ''; ?>>
                Allow comments on new articles
            </label>
            <span class="description" style="display:block;margin-top:0.25rem;">
                Default follows the blog Discussion setting when this has never been saved.
            </span>
        </p>
    </fieldset>

    <?php AP_Settings::submitButton('Save Article Settings'); ?>
</form>

<?php
require __DIR__ . '/admin-footer.php';

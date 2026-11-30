<?php

/**
 * AP-095: password-protected posts must not show their body to visitors
 * who have not entered the password, on any public output path.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Security;

use AP_Article;
use AP_Comment;
use AP_DB;
use AP_Migrator;
use AP_Nav_Menu;
use AP_Options;
use AP_Page_Cache;
use AP_Post;
use AP_Query;
use AP_Rewrite;
use AP_Session;
use AP_Taxonomy;
use AP_Theme;
use PDO;
use PHPUnit\Framework\TestCase;

final class PostPasswordTest extends TestCase
{
    private const BODY = 'ap095-body-leak-token';

    private const EXCERPT = 'ap095-excerpt-leak-token';

    private const PASSWORD = 'Op3n-Sesame';

    private string $root;

    private AP_DB $db;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        foreach (
            [
                'version.php', 'class-ap-db.php', 'class-ap-migrator.php', 'class-ap-options.php',
                'class-ap-user.php', 'class-ap-session.php', 'class-ap-registration.php', 'class-ap-post.php',
                'class-ap-taxonomy.php', 'class-ap-query.php', 'class-ap-rewrite.php', 'class-ap-nav-menu.php',
                'hooks.php', 'class-ap-theme.php', 'class-ap-assets.php', 'class-ap-comment.php',
                'class-ap-page-cache.php', 'class-ap-nonce.php', 'class-ap-article.php', 'class-ap-article-topics.php',
                'functions.php', 'template-tags.php',
            ] as $file
        ) {
            require_once $this->root . '/ap-includes/' . $file;
        }
        foreach (['AP_NONCE_KEY', 'AP_NONCE_SALT', 'AP_AUTH_KEY', 'AP_AUTH_SALT'] as $const) {
            if (!defined($const)) {
                define($const, 'ap095-' . strtolower($const) . '-' . str_repeat('c', 32));
            }
        }
        if (!defined('AP_LOGGED_IN_KEY')) {
            define('AP_LOGGED_IN_KEY', 'ap095-logged-in-key-' . str_repeat('a', 32));
        }
        if (!defined('AP_LOGGED_IN_SALT')) {
            define('AP_LOGGED_IN_SALT', 'ap095-logged-in-salt-' . str_repeat('b', 32));
        }

        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
        AP_Theme::reset();
        if (class_exists('AP_Assets', false)) {
            \AP_Assets::reset();
        }
        AP_Nav_Menu::reset();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Session::enableTestMode();
        AP_Session::resetCurrentUser();
        unset($GLOBALS['ap_query'], $GLOBALS['ap_post'], $_COOKIE[AP_Post::PASSWORD_COOKIE]);

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Post::ensureBuiltins();
        AP_Taxonomy::ensureBuiltins();
        AP_Article::register();

        foreach (
            [
                'home' => 'https://example.test',
                'siteurl' => 'https://example.test',
                'stylesheet' => 'agora',
                'template' => 'agora',
                'blogname' => 'AP-095 Site',
                'permalink_structure' => '',
            ] as $name => $value
        ) {
            $this->db->insert('options', ['option_name' => $name, 'option_value' => $value, 'autoload' => 'yes']);
        }

        AP_Theme::setThemesRootOverride($this->root . '/ap-content/themes');
        AP_Theme::setActiveOverride('agora', 'agora');
        $GLOBALS['apdb'] = $this->db;
        AP_Theme::setup($this->db);
    }

    protected function tearDown(): void
    {
        AP_Session::disableTestMode();
        AP_Session::resetCurrentUser();
        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
        AP_Theme::reset();
        AP_Nav_Menu::reset();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        unset(
            $GLOBALS['ap_query'],
            $GLOBALS['ap_post'],
            $GLOBALS['apdb'],
            $_COOKIE[AP_Post::PASSWORD_COOKIE],
            $_POST['ap_postpass_action'],
            $_POST['post_id'],
            $_POST['post_password'],
            $_POST['_ap_nonce'],
            $_POST['ap_comment_action'],
            $_POST['comment_post_ID'],
            $_POST['comment'],
            $_SERVER['REQUEST_METHOD']
        );
    }

    private function lockedPost(string $type = 'post', string $status = 'publish'): int
    {
        $id = AP_Post::insert([
            'post_title' => 'Locked ' . $type,
            'post_content' => '<p>' . self::BODY . '</p>',
            'post_excerpt' => $type === 'page' ? '' : self::EXCERPT,
            'post_status' => $status,
            'post_type' => $type,
            'post_password' => self::PASSWORD,
            'comment_status' => 'open',
        ], $this->db);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function renderQuery(AP_Query $query): string
    {
        ap_set_query($query);
        ob_start();
        AP_Theme::render($query, $this->db);

        return (string) ob_get_clean();
    }

    private function unlock(): void
    {
        $_COOKIE[AP_Post::PASSWORD_COOKIE] = AP_Post::passwordCookieValue(self::PASSWORD);
    }

    public function testSinglePostShowsFormNotBodyUntilUnlocked(): void
    {
        $id = $this->lockedPost();
        $html = $this->renderQuery(new AP_Query(['p' => $id], $this->db));
        $this->assertStringContainsString('Locked post', $html);
        $this->assertStringNotContainsString(self::BODY, $html);
        $this->assertStringNotContainsString(self::EXCERPT, $html);
        $this->assertStringContainsString('name="post_password"', $html);
        $this->assertStringContainsString('name="ap_postpass_action"', $html);
        $this->assertStringNotContainsString(self::PASSWORD, $html);

        $_COOKIE[AP_Post::PASSWORD_COOKIE] = AP_Post::passwordCookieValue('wrong-password');
        $wrong = $this->renderQuery(new AP_Query(['p' => $id], $this->db));
        $this->assertStringNotContainsString(self::BODY, $wrong);

        $this->unlock();
        $open = $this->renderQuery(new AP_Query(['p' => $id], $this->db));
        $this->assertStringContainsString(self::BODY, $open);
        $this->assertStringNotContainsString('name="post_password"', $open);
    }

    public function testPageTemplateHidesBody(): void
    {
        $id = $this->lockedPost('page');
        $html = $this->renderQuery(new AP_Query(['page_id' => $id], $this->db));
        $this->assertStringNotContainsString(self::BODY, $html);
        $this->assertStringContainsString('name="post_password"', $html);
    }

    public function testArticleTemplateHidesBody(): void
    {
        $id = $this->lockedPost(AP_Article::TYPE);
        $html = $this->renderQuery(new AP_Query(['p' => $id, 'post_type' => AP_Article::TYPE], $this->db));
        $this->assertStringNotContainsString(self::BODY, $html);
        $this->assertStringNotContainsString(self::EXCERPT, $html);
        $this->assertStringContainsString('name="post_password"', $html);
    }

    public function testBlogListShowsLabelNotBody(): void
    {
        $this->lockedPost();
        $html = $this->renderQuery(new AP_Query(['post_type' => 'post', 'posts_per_page' => 5], $this->db));
        $this->assertStringNotContainsString(self::BODY, $html);
        $this->assertStringNotContainsString(self::EXCERPT, $html);
        $this->assertStringContainsString(AP_Post::PASSWORD_PROTECTED_LABEL, $html);
    }

    public function testEmergencyFallbackHidesBody(): void
    {
        $id = $this->lockedPost();
        $empty = sys_get_temp_dir() . '/ap095-no-themes-' . getmypid();
        if (!is_dir($empty)) {
            mkdir($empty);
        }
        AP_Theme::reset();
        AP_Theme::setThemesRootOverride($empty);
        AP_Theme::setActiveOverride('missing', 'missing');
        try {
            $html = $this->renderQuery(new AP_Query(['p' => $id], $this->db));
            $this->assertStringNotContainsString(self::BODY, $html);
            $this->assertStringContainsString(AP_Post::PASSWORD_PROTECTED_LABEL, $html);
        } finally {
            @rmdir($empty);
        }
    }

    public function testTemplateTagsAndCompatShims(): void
    {
        $id = $this->lockedPost();
        $post = AP_Post::get($id, $this->db);
        $this->assertInstanceOf(AP_Post::class, $post);
        $GLOBALS['ap_post'] = $post;

        $this->assertSame('', ap_get_the_content());
        ob_start();
        ap_the_content();
        $out = (string) ob_get_clean();
        $this->assertStringNotContainsString(self::BODY, $out);
        $this->assertStringContainsString('name="post_password"', $out);
        $this->assertTrue(ap_post_password_required());

        require_once $this->root . '/ap-includes/compatibility/template-tags.php';
        $this->assertSame('', get_the_content());
        $this->assertTrue(post_password_required());
        ob_start();
        the_content();
        $this->assertStringNotContainsString(self::BODY, (string) ob_get_clean());

        $this->unlock();
        $this->assertStringContainsString(self::BODY, ap_get_the_content());
        $this->assertFalse(ap_post_password_required());
        $this->assertFalse(post_password_required());
    }

    public function testCookieValueIsNotThePasswordOrAPlainHash(): void
    {
        $value = AP_Post::passwordCookieValue(self::PASSWORD);
        $this->assertStringNotContainsString(self::PASSWORD, $value);
        $this->assertNotSame(hash('sha256', self::PASSWORD), $value);
        $this->assertNotSame(hash('sha256', 'ap-postpass:' . self::PASSWORD), $value);
        $this->assertNotSame($value, AP_Post::passwordCookieValue(self::PASSWORD . 'x'));
    }

    public function testPasswordAttemptUnlocksOnlyWithRightPassword(): void
    {
        $id = $this->lockedPost();
        $permalink = ap_get_permalink(AP_Post::get($id, $this->db), $this->db);

        $ok = ap_post_password_attempt($id, self::PASSWORD, $this->db);
        $this->assertTrue($ok['ok']);
        $this->assertSame(AP_Post::passwordCookieValue(self::PASSWORD), $ok['cookie']);
        $this->assertSame($permalink, $ok['redirect']);

        $bad = ap_post_password_attempt($id, 'nope', $this->db);
        $this->assertFalse($bad['ok']);
        $this->assertSame('', $bad['cookie']);
        $this->assertStringStartsWith($permalink, $bad['redirect']);
        $this->assertStringContainsString('postpass_error=1', $bad['redirect']);

        $empty = ap_post_password_attempt($id, '', $this->db);
        $this->assertFalse($empty['ok']);
        $this->assertSame('', $empty['cookie']);

        // Unknown, draft and unprotected posts never set a cookie or reveal anything.
        $draft = $this->lockedPost('post', 'draft');
        foreach ([999999, $draft] as $badId) {
            $res = ap_post_password_attempt($badId, self::PASSWORD, $this->db);
            $this->assertFalse($res['ok']);
            $this->assertSame('', $res['cookie']);
            $this->assertStringStartsWith('https://example.test', $res['redirect']);
        }
        $open = AP_Post::insert([
            'post_title' => 'Open',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], $this->db);
        $this->assertFalse(ap_post_password_attempt($open, '', $this->db)['ok']);
    }

    public function testFormPostHandlerIgnoresOtherRequests(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->assertSame('', ap_handle_post_password_form_post($this->db));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertSame('', ap_handle_post_password_form_post($this->db));

        $id = $this->lockedPost();
        $_POST['ap_postpass_action'] = 'ap_postpass';
        $_POST['post_id'] = (string) $id;
        $_POST['post_password'] = 'nope';
        $_POST['_ap_nonce'] = ap_create_nonce('ap-postpass-' . $id);
        $this->assertStringContainsString('postpass_error=1', ap_handle_post_password_form_post($this->db));

        // Right password but no or wrong nonce: stays locked.
        $_POST['post_password'] = self::PASSWORD;
        unset($_POST['_ap_nonce']);
        $this->assertStringContainsString('postpass_error=1', ap_handle_post_password_form_post($this->db));
        $_POST['_ap_nonce'] = ap_create_nonce('ap-postpass-' . ($id + 1));
        $this->assertStringContainsString('postpass_error=1', ap_handle_post_password_form_post($this->db));

        // Right password and nonce: redirect to the post with no error.
        $_POST['_ap_nonce'] = ap_create_nonce('ap-postpass-' . $id);
        $ok = ap_handle_post_password_form_post($this->db);
        $this->assertSame(ap_get_permalink($id, $this->db), $ok);

        // The rendered form carries that nonce field.
        $post = AP_Post::get($id, $this->db);
        $this->assertInstanceOf(AP_Post::class, $post);
        $this->assertStringContainsString('name="_ap_nonce"', AP_Post::passwordForm($post));
    }

    public function testCommentsHiddenAndBlockedWhileLocked(): void
    {
        $id = $this->lockedPost();
        AP_Comment::insert([
            'comment_post_ID' => $id,
            'comment_author' => 'Guest',
            'comment_author_email' => 'g@example.test',
            'comment_content' => 'ap095-comment-leak-token',
            'comment_approved' => '1',
        ], $this->db, ['check_open' => false, 'run_spam' => false]);

        $query = new AP_Query(['p' => $id], $this->db);
        ap_set_query($query);
        $this->assertFalse(ap_comments_template_is_applicable($this->db));
        $html = $this->renderQuery(new AP_Query(['p' => $id], $this->db));
        $this->assertStringNotContainsString('ap095-comment-leak-token', $html);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['ap_comment_action'] = 'ap_comment_post';
        $_POST['comment_post_ID'] = (string) $id;
        $_POST['comment'] = 'hello';
        $redirect = ap_handle_comment_form_post($this->db);
        $this->assertStringContainsString('comment_error=password', $redirect);

        $this->unlock();
        ap_set_query(new AP_Query(['p' => $id], $this->db));
        $this->assertTrue(ap_comments_template_is_applicable($this->db));
    }

    public function testSearchDoesNotMatchLockedBody(): void
    {
        $this->lockedPost();
        $byBody = new AP_Query(['s' => self::BODY], $this->db);
        $this->assertSame(0, $byBody->post_count);
        $byExcerpt = new AP_Query(['s' => self::EXCERPT], $this->db);
        $this->assertSame(0, $byExcerpt->post_count);
        $byTitle = new AP_Query(['s' => 'Locked post'], $this->db);
        $this->assertSame(1, $byTitle->post_count);
        $html = $this->renderQuery($byTitle);
        $this->assertStringNotContainsString(self::BODY, $html);
    }

    public function testPageCacheSkipsProtectedPosts(): void
    {
        $locked = AP_Post::get($this->lockedPost(), $this->db);
        $this->assertTrue(AP_Page_Cache::mainPostIsUncacheable($locked, false));
        $open = AP_Post::get(AP_Post::insert([
            'post_title' => 'Open',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], $this->db), $this->db);
        $this->assertFalse(AP_Page_Cache::mainPostIsUncacheable($open, false));
        $this->assertTrue(AP_Page_Cache::mainPostIsUncacheable($open, true));
        $this->assertFalse(AP_Page_Cache::mainPostIsUncacheable(null, false));
    }
}

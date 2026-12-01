<?php

/**
 * Theme zip installer — upload classic WordPress / AgoraPress themes.
 *
 * Accepts a .zip containing a classic theme (style.css with Theme Name, and
 * index.php for parent themes or a Template parent for children). Extracts
 * safely into ap-content/themes/{slug}/. Block / FSE packages are rejected by
 * default (out of scope for the Classic WP Theme Compatibility Layer).
 *
 * Overwrite moves the installed theme into
 * `{content}/.ap-theme-backups/{slug}/{YmdHis}{sequence}-{hex}/` before the
 * new tree is placed. The stamp is UTC time, a per-process sequence, and 4
 * random bytes in hex. A failed placement moves that backup back, so the
 * previous theme is not deleted until the new tree is in place. The last
 * {@see AP_Theme_Installer::DEFAULT_MAX_BACKUPS} stamps are kept per slug.
 * {@see AP_Theme_Installer::restorePrevious()} puts the newest stamp back.
 * {@see AP_Theme_Installer::latestBackup()} reads it and does not move files.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * Install themes from zip archives (admin upload + programmatic).
 */
class AP_Theme_Installer
{
    /** Default max theme zip size (40 MiB) when not overridden. */
    public const DEFAULT_MAX_BYTES = 41943040;

    /** Unix file-type mask in the high 16 bits of a zip external attribute. */
    private const UNIX_S_IFMT = 0170000;

    /** Unix symbolic-link type. A zero type (typical of DOS zips) is not this. */
    private const UNIX_S_IFLNK = 0120000;

    /** Protected shipped theme slug — cannot be deleted or overwritten. */
    public const PROTECTED_SLUGS = ['agora'];

    /** Number of timestamped backups kept for one theme slug. */
    public const DEFAULT_MAX_BACKUPS = 5;

    /**
     * Hidden content-directory parent for timestamped theme backups.
     *
     * Each overwrite writes `{slug}/{YmdHis}{sequence}-{hex}/{slug}/` here.
     * The sequence keeps two backups taken in the same second in creation order.
     */
    private const BACKUP_PARENT_NAME = '.ap-theme-backups';

    /**
     * Stamp directory names created by {@see self::createBackupStamp()}.
     *
     * 14-digit UTC time, a 6-digit per-process sequence, then 8 hex characters.
     */
    private const BACKUP_STAMP_PATTERN = '/\A[0-9]{20}-[a-f0-9]{8}\z/';

    private const BACKUP_HTACCESS = <<<'HTACCESS'
# Private theme backups. Do not serve these files.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
HTACCESS;

    /**
     * Increments for every stamp so same-second backups stay in creation order.
     */
    private static int $backupSequence = 0;

    /**
     * Install a theme from a filesystem path to a zip archive.
     *
     * `content_dir` is the directory that owns `.ap-theme-backups`. When it is
     * omitted, `AP_CONTENT_DIR` is used if that constant is defined and
     * non-empty. Otherwise the parent of the resolved `themes_root` is used.
     * `after_backup` is a test seam: boolean true fails after the previous
     * theme is in its backup and puts that theme back.
     *
     * @param array{
     *   overwrite?: bool,
     *   allow_block?: bool,
     *   themes_root?: string,
     *   content_dir?: string,
     *   slug?: string,
     *   after_backup?: bool
     * } $args
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   path: string,
     *   headers: array<string, string>,
     *   is_block: bool,
     *   is_classic: bool,
     *   is_child: bool,
     *   overwritten: bool,
     *   previous_version: string,
     *   backup_path: string,
     *   errors: list<string>,
     *   warnings: list<string>
     * }
     */
    public static function installFromZip(string $zipPath, array $args = []): array
    {
        $result = self::emptyResult();

        if (!class_exists('ZipArchive', false)) {
            $result['errors'][] = 'The PHP ZipArchive extension is required to install themes from zip files.';

            return $result;
        }

        $zipPath = (string) realpath($zipPath);
        if ($zipPath === '' || !is_readable($zipPath)) {
            $result['errors'][] = 'Theme zip file is missing or not readable.';

            return $result;
        }

        $size = @filesize($zipPath);
        if (!is_int($size) || $size < 1) {
            $result['errors'][] = 'Theme zip file is empty.';

            return $result;
        }

        $max = self::maxUploadBytes();
        if ($size > $max) {
            $result['errors'][] = 'Theme zip exceeds the maximum size of ' . self::formatBytes($max) . '.';

            return $result;
        }

        // Quick magic-byte check (PK\x03\x04 or empty zip PK\x05\x06).
        $fh = @fopen($zipPath, 'rb');
        if ($fh === false) {
            $result['errors'][] = 'Could not open the theme zip file.';

            return $result;
        }
        $magic = (string) fread($fh, 4);
        fclose($fh);
        if ($magic === '' || ($magic[0] !== 'P' || $magic[1] !== 'K')) {
            $result['errors'][] = 'File is not a valid zip archive.';

            return $result;
        }

        $zip = new ZipArchive();
        $open = $zip->open($zipPath, ZipArchive::RDONLY);
        if ($open !== true) {
            // Some PHP builds lack RDONLY; fall back.
            $open = $zip->open($zipPath);
        }
        if ($open !== true) {
            $result['errors'][] = 'Could not open the zip archive (corrupt or unsupported).';

            return $result;
        }

        try {
            $layout = self::detectThemeRootInZip($zip);
            if ($layout['error'] !== '') {
                $result['errors'][] = $layout['error'];

                return $result;
            }

            $zipRoot = $layout['zip_root']; // '' or 'folder/'
            $suggestedSlug = $layout['slug'];

            $requestedSlug = '';
            if (!empty($args['slug']) && is_string($args['slug'])) {
                $requestedSlug = $args['slug'];
                $slug = self::sanitizeSlug($requestedSlug);
            } else {
                $slug = self::sanitizeSlug($suggestedSlug);
            }
            if ($slug === '') {
                $result['errors'][] = 'Could not determine a valid theme directory name from the zip.';

                return $result;
            }

            // Pre-read style.css from the archive for headers + block signals.
            $styleRel = $zipRoot . 'style.css';
            $styleContents = self::zipReadFile($zip, $styleRel);
            if ($styleContents === null || trim($styleContents) === '') {
                $result['errors'][] = 'The zip does not contain a readable style.css in the theme root.';

                return $result;
            }

            $headers = self::parseStyleCssContents($styleContents);
            if ($headers === [] || trim((string) ($headers['Theme Name'] ?? '')) === '') {
                $result['errors'][] = 'style.css is missing a Theme Name header (classic WordPress theme required).';

                return $result;
            }

            $isBlock = self::zipLooksLikeBlockTheme($zip, $zipRoot);
            $result['is_block'] = $isBlock;
            $allowBlock = !empty($args['allow_block']);
            if ($isBlock && !$allowBlock) {
                $result['errors'][] = 'This package looks like a block / Full Site Editing theme '
                    . '(theme.json or HTML templates). Block themes are out of scope for the '
                    . 'Classic WordPress Theme Compatibility Layer. Upload a classic PHP theme instead.';
                $result['headers'] = $headers;

                return $result;
            }

            $parentHeader = self::sanitizeSlug((string) ($headers['Template'] ?? ''));
            $isChild = $parentHeader !== '';
            $result['is_child'] = $isChild;
            $result['is_classic'] = !$isBlock;

            $hasIndex = self::zipHasFile($zip, $zipRoot . 'index.php');
            if (!$isChild && !$hasIndex) {
                $result['errors'][] = 'Classic parent themes must include index.php in the theme root.';
                $result['headers'] = $headers;

                return $result;
            }

            if ($isChild && $parentHeader === $slug) {
                $result['errors'][] = 'A child theme cannot declare itself as its own Template parent.';
                $result['headers'] = $headers;

                return $result;
            }

            // Reject zip bombs / path traversal before extract.
            $scan = self::validateZipEntries($zip, $zipRoot);
            if ($scan['error'] !== '') {
                $result['errors'][] = $scan['error'];
                $result['headers'] = $headers;

                return $result;
            }

            $themesRoot = self::resolveThemesRoot(
                isset($args['themes_root']) && is_string($args['themes_root'])
                    ? $args['themes_root']
                    : null
            );
            if ($themesRoot === '' || !self::ensureDir($themesRoot)) {
                $result['errors'][] = 'Themes directory is missing or not writable.';

                return $result;
            }

            $overwrite = !empty($args['overwrite']);
            // Keep a mixed-case folder such as Test-Theme. A sanitized slug would
            // otherwise install a second directory beside the one being updated.
            $destName = $overwrite
                ? self::installedDirName($themesRoot, $slug, $requestedSlug)
                : $slug;
            $dest = $themesRoot . '/' . $destName;
            $exists = is_dir($dest);

            if ($exists && in_array($slug, self::PROTECTED_SLUGS, true)) {
                $result['errors'][] = 'The default Agora theme cannot be overwritten via upload.';
                $result['headers'] = $headers;
                $result['slug'] = $slug;

                return $result;
            }

            if ($exists && !$overwrite) {
                $result['errors'][] = 'A theme with the slug “' . $slug . '” is already installed. '
                    . 'Enable overwrite to replace it, or delete it first.';
                $result['headers'] = $headers;
                $result['slug'] = $slug;

                return $result;
            }

            // Extract to a temporary directory, then swap into place.
            $tmpBase = self::tempDir('ap-theme-install-');
            if ($tmpBase === null) {
                $result['errors'][] = 'Could not create a temporary directory for extraction.';

                return $result;
            }

            $tmpTheme = $tmpBase . '/theme';
            if (!self::ensureDir($tmpTheme)) {
                self::removeDir($tmpBase);
                $result['errors'][] = 'Could not prepare temporary theme directory.';

                return $result;
            }

            $extractError = self::extractThemeFiles($zip, $zipRoot, $tmpTheme);
            if ($extractError !== '') {
                self::removeDir($tmpBase);
                $result['errors'][] = $extractError;
                $result['headers'] = $headers;

                return $result;
            }

            // Validate extracted tree.
            $stylePath = $tmpTheme . '/style.css';
            if (!is_readable($stylePath)) {
                self::removeDir($tmpBase);
                $result['errors'][] = 'Extraction failed: style.css missing after unpack.';

                return $result;
            }

            if (!$isChild && !is_file($tmpTheme . '/index.php')) {
                self::removeDir($tmpBase);
                $result['errors'][] = 'Extraction failed: index.php missing after unpack.';

                return $result;
            }

            // Back up the installed theme before the new tree touches its directory.
            $previousVersion = '';
            $backupPath = '';
            if ($exists && $overwrite) {
                $contentDir = isset($args['content_dir']) && is_string($args['content_dir'])
                    ? $args['content_dir']
                    : null;
                $backedUp = self::backupInstalledTheme($themesRoot, $dest, $slug, $contentDir);
                if ($backedUp['error'] !== '') {
                    self::removeDir($tmpBase);
                    $result['errors'][] = $backedUp['error'];
                    $result['headers'] = $headers;
                    $result['slug'] = $slug;

                    return $result;
                }
                $previousVersion = $backedUp['previous_version'];
                $backupPath = $backedUp['backup_path'];

                if (($args['after_backup'] ?? null) === true) {
                    return self::failOverwriteAndRestore(
                        $result,
                        $tmpBase,
                        $backupPath,
                        $dest,
                        $slug,
                        $headers,
                        $previousVersion
                    );
                }
            }

            if (!self::movePath($tmpTheme, $dest)) {
                if ($backupPath !== '') {
                    return self::failOverwriteAndRestore(
                        $result,
                        $tmpBase,
                        $backupPath,
                        $dest,
                        $slug,
                        $headers,
                        $previousVersion
                    );
                }
                self::removeDir($tmpBase);
                $result['errors'][] = 'Could not install the theme into the themes directory.';
                $result['slug'] = $slug;

                return $result;
            }

            self::removeDir($tmpBase);

            if ($exists && $overwrite) {
                $result['overwritten'] = true;
                $result['previous_version'] = $previousVersion;
                $result['backup_path'] = $backupPath;
                self::pruneSlugBackups(dirname($backupPath), self::DEFAULT_MAX_BACKUPS);
            }

            // Re-parse from installed path (works even when themes_root was overridden).
            $installedHeaders = $headers;
            $installedStyle = $dest . '/style.css';
            if (is_readable($installedStyle)) {
                if (class_exists('AP_Theme', false)) {
                    $fromDisk = AP_Theme::parseStyleCss($installedStyle);
                } else {
                    $fromDisk = self::parseStyleCssContents((string) file_get_contents($installedStyle));
                }
                if (is_array($fromDisk) && $fromDisk !== []) {
                    $installedHeaders = $fromDisk;
                    $installedHeaders['Slug'] = $slug;
                }
            }

            // Child with missing parent: still install, but warn.
            if ($isChild && $parentHeader !== '' && !is_dir($themesRoot . '/' . $parentHeader)) {
                $result['warnings'][] = 'Parent theme “' . $parentHeader
                    . '” is not installed. Activate this child only after installing the parent.';
            }

            $result['ok'] = true;
            $result['slug'] = $slug;
            $result['path'] = $dest;
            $result['headers'] = is_array($installedHeaders) ? $installedHeaders : $headers;
            $result['is_classic'] = !$isBlock;

            if (function_exists('ap_do_action')) {
                ap_do_action('ap_theme_installed', $slug, $result);
            }

            return $result;
        } finally {
            $zip->close();
        }
    }

    /**
     * Handle a single $_FILES-style zip upload and install the theme.
     *
     * $file keys: name, type, tmp_name, error, size (PHP upload array shape).
     *
     * @param array<string, mixed> $file
     * @param array{
     *   overwrite?: bool,
     *   allow_block?: bool,
     *   themes_root?: string,
     *   content_dir?: string,
     *   slug?: string,
     *   test_mode?: bool,
     *   after_backup?: bool
     * } $args
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   path: string,
     *   headers: array<string, string>,
     *   is_block: bool,
     *   is_classic: bool,
     *   is_child: bool,
     *   overwritten: bool,
     *   previous_version: string,
     *   backup_path: string,
     *   errors: list<string>,
     *   warnings: list<string>
     * }
     */
    public static function handleUpload(array $file, array $args = []): array
    {
        $result = self::emptyResult();

        $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errorCode !== UPLOAD_ERR_OK) {
            $result['errors'][] = self::uploadErrorMessage($errorCode);

            return $result;
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');
        $origName = (string) ($file['name'] ?? '');
        $size = (int) ($file['size'] ?? 0);

        if ($tmpName === '' || $origName === '') {
            $result['errors'][] = 'No theme file was uploaded.';

            return $result;
        }

        $testMode = !empty($args['test_mode']);
        if (!$testMode && !is_uploaded_file($tmpName)) {
            $result['errors'][] = 'Invalid upload source.';

            return $result;
        }
        if ($testMode && !is_readable($tmpName)) {
            $result['errors'][] = 'Upload temporary file is not readable.';

            return $result;
        }

        if ($size < 1) {
            $detected = @filesize($tmpName);
            $size = is_int($detected) ? $detected : 0;
        }
        if ($size < 1) {
            $result['errors'][] = 'Uploaded file is empty.';

            return $result;
        }

        $max = self::maxUploadBytes();
        if ($size > $max) {
            $result['errors'][] = 'Theme zip exceeds the maximum size of ' . self::formatBytes($max) . '.';

            return $result;
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext !== 'zip') {
            $result['errors'][] = 'Theme packages must be a .zip file.';

            return $result;
        }

        // Optional MIME sniff.
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = (string) finfo_file($finfo, $tmpName);
                finfo_close($finfo);
                $allowed = [
                    'application/zip',
                    'application/x-zip-compressed',
                    'application/octet-stream',
                    'multipart/x-zip',
                ];
                if ($mime !== '' && !in_array($mime, $allowed, true)) {
                    $result['errors'][] = 'Uploaded file does not look like a zip archive (detected ' . $mime . ').';

                    return $result;
                }
            }
        }

        return self::installFromZip($tmpName, $args);
    }

    /**
     * Delete an installed theme directory (not the active or protected theme).
     *
     * @return array{ok: bool, slug: string, errors: list<string>}
     */
    public static function deleteTheme(string $slug, ?AP_DB $db = null): array
    {
        $slug = self::sanitizeSlug($slug);
        $errors = [];

        if ($slug === '') {
            return ['ok' => false, 'slug' => '', 'errors' => ['No theme specified.']];
        }

        if (in_array($slug, self::PROTECTED_SLUGS, true)) {
            return [
                'ok' => false,
                'slug' => $slug,
                'errors' => ['The default Agora theme cannot be deleted.'],
            ];
        }

        if (class_exists('AP_Theme', false)) {
            $active = AP_Theme::getStylesheet($db);
            $parent = AP_Theme::getTemplate($db);
            if ($slug === $active || $slug === $parent) {
                return [
                    'ok' => false,
                    'slug' => $slug,
                    'errors' => ['Cannot delete the active theme. Switch to another theme first.'],
                ];
            }
        }

        $root = self::resolveThemesRoot(null);
        $dir = $root . '/' . $slug;
        if (!is_dir($dir)) {
            return ['ok' => false, 'slug' => $slug, 'errors' => ['That theme is not installed.']];
        }

        // Refuse to delete outside themes root (path hardening).
        $realDir = realpath($dir);
        $realRoot = realpath($root);
        if (
            $realDir === false
            || $realRoot === false
            || ($realDir !== $realRoot && !str_starts_with($realDir, $realRoot . DIRECTORY_SEPARATOR))
        ) {
            return ['ok' => false, 'slug' => $slug, 'errors' => ['Invalid theme path.']];
        }

        if (!self::removeDir($dir)) {
            return ['ok' => false, 'slug' => $slug, 'errors' => ['Could not remove the theme directory.']];
        }

        if (function_exists('ap_do_action')) {
            ap_do_action('ap_theme_deleted', $slug);
        }

        return ['ok' => true, 'slug' => $slug, 'errors' => []];
    }

    /**
     * Put the newest restorable backup of one slug back into the themes directory.
     *
     * When that slug is already installed, those files move into a new stamp
     * first and are put back if the restore fails. When it is not installed,
     * the backup moves into place and no new backup is written. `themes_root`
     * and `content_dir` match {@see self::installFromZip()}. `after_backup`
     * boolean true fails after the installed theme is backed up and puts it back.
     *
     * @param array{
     *   themes_root?: string,
     *   content_dir?: string,
     *   after_backup?: bool
     * } $args
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   version: string,
     *   backup_path: string,
     *   errors: list<string>
     * }
     */
    public static function restorePrevious(string $slug, array $args = []): array
    {
        $result = self::emptyRestoreResult();
        $slug = self::sanitizeSlug($slug);
        if ($slug === '' || !self::isBackupSlug($slug)) {
            $result['errors'][] = 'Could not determine a valid theme directory name.';

            return $result;
        }
        $result['slug'] = $slug;

        $themesRoot = self::resolveThemesRoot(
            isset($args['themes_root']) && is_string($args['themes_root']) ? $args['themes_root'] : null
        );
        if ($themesRoot === '' || is_link($themesRoot) || !self::ensureDir($themesRoot)) {
            $result['errors'][] = 'Themes directory is missing or not writable.';

            return $result;
        }

        $found = self::findRestorableBackup($slug, $themesRoot, $args);
        if ($found === null) {
            $result['errors'][] = 'No restorable backup was found for this theme.';

            return $result;
        }

        $dest = $themesRoot . '/' . $slug;
        if (is_link($dest)) {
            $result['errors'][] = 'Cannot restore over a symlinked theme path. Nothing was changed.';

            return $result;
        }

        $displaced = '';
        if (is_dir($dest)) {
            $contentDir = isset($args['content_dir']) && is_string($args['content_dir'])
                ? $args['content_dir']
                : null;
            $backedUp = self::backupInstalledTheme($themesRoot, $dest, $slug, $contentDir);
            if ($backedUp['error'] !== '') {
                $result['errors'][] = $backedUp['error'];

                return $result;
            }
            $displaced = $backedUp['backup_path'];
            if (($args['after_backup'] ?? null) === true) {
                return self::abortRestore($result, $dest, $slug, $displaced, $found['payload']);
            }
        }

        return self::finishRestore($result, $found, $dest, $slug, $displaced);
    }

    /**
     * Newest restorable backup for one theme slug, or null when none exists.
     *
     * This reads `{content}/.ap-theme-backups/{slug}/` and does not move files.
     * The newest stamp name is the one that sorts last. A stamp that is not a
     * single safe theme directory hides older stamps. `themes_root` and
     * `content_dir` match {@see self::restorePrevious()}.
     *
     * @param array{
     *   themes_root?: string,
     *   content_dir?: string
     * } $args
     *
     * @return array{slug: string, name: string, version: string, path: string}|null
     */
    public static function latestBackup(string $slug, array $args = []): ?array
    {
        $slug = self::sanitizeSlug($slug);
        if ($slug === '' || !self::isBackupSlug($slug)) {
            return null;
        }

        $themesRoot = self::resolveThemesRoot(
            isset($args['themes_root']) && is_string($args['themes_root']) ? $args['themes_root'] : null
        );
        if ($themesRoot === '' || is_link($themesRoot) || !is_dir($themesRoot)) {
            return null;
        }

        $found = self::findRestorableBackup($slug, $themesRoot, $args);
        if ($found === null) {
            return null;
        }

        return [
            'slug' => $slug,
            'name' => $found['name'],
            'version' => $found['version'],
            'path' => $found['stamp'],
        ];
    }

    /**
     * Maximum allowed theme zip size in bytes.
     */
    public static function maxUploadBytes(): int
    {
        $cap = self::DEFAULT_MAX_BYTES;
        if (defined('AP_MAX_THEME_UPLOAD_BYTES') && is_int(AP_MAX_THEME_UPLOAD_BYTES) && AP_MAX_THEME_UPLOAD_BYTES > 0) {
            $cap = (int) AP_MAX_THEME_UPLOAD_BYTES;
        } elseif (defined('AP_MAX_UPLOAD_BYTES') && is_int(AP_MAX_UPLOAD_BYTES) && AP_MAX_UPLOAD_BYTES > 0) {
            // Prefer at least the media default, but allow larger theme packages.
            $cap = max($cap, (int) AP_MAX_UPLOAD_BYTES);
        }

        $phpLimits = [
            self::iniBytes((string) ini_get('upload_max_filesize')),
            self::iniBytes((string) ini_get('post_max_size')),
        ];
        foreach ($phpLimits as $limit) {
            if ($limit > 0 && $limit < $cap) {
                $cap = $limit;
            }
        }

        return max(1, $cap);
    }

    /**
     * Human-readable byte size.
     */
    public static function formatBytes(int $bytes): string
    {
        $bytes = max(0, $bytes);
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $value : number_format($value, $value >= 10 ? 0 : 1))
            . ' ' . $units[$i];
    }

    // -------------------------------------------------------------------------
    // Zip helpers
    // -------------------------------------------------------------------------

    /**
     * Find the single theme root inside a zip (style.css location).
     *
     * Supports:
     * - style.css at archive root
     * - one top-level folder containing style.css (classic WP packaging)
     *
     * @return array{zip_root: string, slug: string, error: string}
     */
    private static function detectThemeRootInZip(ZipArchive $zip): array
    {
        $empty = ['zip_root' => '', 'slug' => '', 'error' => ''];
        $styleCandidates = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:/#', $name) === 1) {
                return [
                    'zip_root' => '',
                    'slug' => '',
                    'error' => 'Zip contains unsafe paths and was rejected.',
                ];
            }
            // Ignore macOS metadata / junk.
            if (str_starts_with($name, '__MACOSX/') || str_contains($name, '/.DS_Store')) {
                continue;
            }
            if (strtolower(basename($name)) === 'style.css') {
                $styleCandidates[] = $name;
            }
        }

        if ($styleCandidates === []) {
            return [
                'zip_root' => '',
                'slug' => '',
                'error' => 'No style.css found in the zip. Classic themes must ship a style.css with a Theme Name header.',
            ];
        }

        // Prefer shallowest style.css (fewest directory components).
        usort(
            $styleCandidates,
            static function (string $a, string $b): int {
                $da = substr_count($a, '/');
                $db = substr_count($b, '/');
                if ($da !== $db) {
                    return $da <=> $db;
                }

                return strcmp($a, $b);
            }
        );

        $chosen = $styleCandidates[0];
        $depth = substr_count($chosen, '/');

        if ($depth === 0) {
            // style.css at zip root → theme files live at root; slug from Theme Name later.
            $headers = self::parseStyleCssContents((string) self::zipReadFile($zip, $chosen));
            $slug = self::slugFromHeaders($headers, 'theme');

            return ['zip_root' => '', 'slug' => $slug, 'error' => ''];
        }

        if ($depth === 1) {
            // folder/style.css
            $folder = dirname($chosen);
            if ($folder === '.' || $folder === '' || $folder === '/') {
                return [
                    'zip_root' => '',
                    'slug' => '',
                    'error' => 'Could not determine theme folder in the zip.',
                ];
            }
            $slug = self::sanitizeSlug(basename($folder));
            if ($slug === '') {
                $headers = self::parseStyleCssContents((string) self::zipReadFile($zip, $chosen));
                $slug = self::slugFromHeaders($headers, 'theme');
            }

            return [
                'zip_root' => rtrim(str_replace('\\', '/', $folder), '/') . '/',
                'slug' => $slug,
                'error' => '',
            ];
        }

        // Deeper nesting is unusual for WP themes and risky; reject.
        return [
            'zip_root' => '',
            'slug' => '',
            'error' => 'style.css is nested too deeply in the zip. Package the theme as '
                . 'theme-name/style.css (or style.css at the zip root).',
        ];
    }

    /**
     * @return array{error: string, file_count: int}
     */
    private static function validateZipEntries(ZipArchive $zip, string $zipRoot): array
    {
        $prefix = $zipRoot;
        $fileCount = 0;
        $totalUncompressed = 0;
        $maxFiles = 5000;
        $maxUncompressed = self::maxUploadBytes() * 20; // soft zip-bomb guard

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (self::zipEntryIsSymlink($zip, $i)) {
                return [
                    'error' => 'Theme zip contains a symbolic link and was rejected.',
                    'file_count' => $fileCount,
                ];
            }
            if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:/#', $name) === 1) {
                return ['error' => 'Zip contains unsafe paths and was rejected.', 'file_count' => $fileCount];
            }
            if (str_starts_with($name, '__MACOSX/') || str_contains($name, '/.DS_Store')) {
                continue;
            }
            // Only entries under the theme root (or all if root is zip root).
            if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                continue;
            }
            if (str_ends_with($name, '/')) {
                continue;
            }

            $rel = $prefix !== '' ? substr($name, strlen($prefix)) : $name;
            if ($rel === false || $rel === '' || str_contains($rel, '..')) {
                return ['error' => 'Zip contains unsafe relative paths.', 'file_count' => $fileCount];
            }

            // Block executable-like extensions in theme packages.
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $blocked = ['php3', 'php4', 'php5', 'phtml', 'phar', 'cgi', 'pl', 'py', 'exe', 'sh', 'bat', 'cmd'];
            // PHP is allowed (theme templates); block other script-ish types.
            if (in_array($ext, $blocked, true)) {
                return [
                    'error' => 'Zip contains disallowed file type “.' . $ext . '”.',
                    'file_count' => $fileCount,
                ];
            }

            $fileCount++;
            $totalUncompressed += (int) ($stat['size'] ?? 0);
            if ($fileCount > $maxFiles) {
                return ['error' => 'Theme zip contains too many files.', 'file_count' => $fileCount];
            }
            if ($totalUncompressed > $maxUncompressed) {
                return ['error' => 'Theme zip uncompressed size is too large.', 'file_count' => $fileCount];
            }
        }

        if ($fileCount < 1) {
            return ['error' => 'Theme zip has no extractable files under the theme root.', 'file_count' => 0];
        }

        return ['error' => '', 'file_count' => $fileCount];
    }

    /**
     * True when the central-directory Unix mode says this entry is a symbolic link.
     *
     * A missing or zero type is a regular DOS/Windows entry and is allowed.
     */
    private static function zipEntryIsSymlink(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($index, $opsys, $attr) !== true || !is_int($attr)) {
            return false;
        }

        return (($attr >> 16) & self::UNIX_S_IFMT) === self::UNIX_S_IFLNK;
    }

    private static function extractThemeFiles(ZipArchive $zip, string $zipRoot, string $destDir): string
    {
        $prefix = $zipRoot;
        $destDir = rtrim($destDir, '/\\');

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (str_starts_with($name, '__MACOSX/') || str_contains($name, '/.DS_Store')) {
                continue;
            }
            if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                continue;
            }

            $rel = $prefix !== '' ? substr($name, strlen($prefix)) : $name;
            if ($rel === false || $rel === '' || str_contains($rel, '..')) {
                return 'Zip contains unsafe relative paths.';
            }

            $target = $destDir . '/' . $rel;
            $targetDir = dirname($target);
            if (!self::ensureDir($targetDir)) {
                return 'Could not create directory during extraction.';
            }

            // Stream extract without extractTo (safer path control).
            $stream = $zip->getStream($name);
            if ($stream === false) {
                return 'Could not read “' . $rel . '” from the zip.';
            }
            $out = @fopen($target, 'wb');
            if ($out === false) {
                fclose($stream);

                return 'Could not write extracted file “' . $rel . '”.';
            }
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    fclose($stream);
                    fclose($out);

                    return 'Failed while reading zip entry “' . $rel . '”.';
                }
                if ($chunk !== '' && fwrite($out, $chunk) === false) {
                    fclose($stream);
                    fclose($out);

                    return 'Failed while writing “' . $rel . '”.';
                }
            }
            fclose($stream);
            fclose($out);
            @chmod($target, 0644);
        }

        return '';
    }

    private static function zipLooksLikeBlockTheme(ZipArchive $zip, string $zipRoot): bool
    {
        if (self::zipHasFile($zip, $zipRoot . 'theme.json')) {
            return true;
        }
        $prefix = $zipRoot . 'templates/';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (str_starts_with($name, $prefix) && str_ends_with(strtolower($name), '.html')) {
                return true;
            }
        }

        return false;
    }

    private static function zipHasFile(ZipArchive $zip, string $path): bool
    {
        return $zip->locateName($path) !== false
            || $zip->locateName($path, ZipArchive::FL_NOCASE) !== false;
    }

    private static function zipReadFile(ZipArchive $zip, string $path): ?string
    {
        $index = $zip->locateName($path);
        if ($index === false) {
            $index = $zip->locateName($path, ZipArchive::FL_NOCASE);
        }
        if ($index === false) {
            return null;
        }
        $data = $zip->getFromIndex($index);
        if ($data === false) {
            return null;
        }

        return (string) $data;
    }

    /**
     * @return array<string, string>
     */
    public static function parseStyleCssContents(string $chunk): array
    {
        // Match AP_Theme::parseStyleCss field set.
        $known = [
            'Theme Name',
            'Theme URI',
            'Description',
            'Author',
            'Author URI',
            'Version',
            'Template',
            'Status',
            'Tags',
            'Text Domain',
            'Domain Path',
            'Requires at least',
            'Requires PHP',
            'License',
            'License URI',
        ];

        // Only need the header block.
        if (strlen($chunk) > 8192) {
            $chunk = substr($chunk, 0, 8192);
        }

        $headers = [];
        foreach ($known as $field) {
            $pattern = '/^[ \\t\\/*#@]*' . preg_quote($field, '/') . ':[ \\t]*(.*)$/mi';
            if (preg_match($pattern, $chunk, $m) === 1) {
                $headers[$field] = trim((string) $m[1]);
            }
        }

        return $headers;
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   path: string,
     *   headers: array<string, string>,
     *   is_block: bool,
     *   is_classic: bool,
     *   is_child: bool,
     *   overwritten: bool,
     *   previous_version: string,
     *   backup_path: string,
     *   errors: list<string>,
     *   warnings: list<string>
     * }
     */
    private static function emptyResult(): array
    {
        return [
            'ok' => false,
            'slug' => '',
            'path' => '',
            'headers' => [],
            'is_block' => false,
            'is_classic' => false,
            'is_child' => false,
            'overwritten' => false,
            'previous_version' => '',
            'backup_path' => '',
            'errors' => [],
            'warnings' => [],
        ];
    }

    private static function resolveThemesRoot(?string $override): string
    {
        if ($override !== null && $override !== '') {
            return rtrim($override, '/\\');
        }
        if (class_exists('AP_Theme', false)) {
            return AP_Theme::themesRoot();
        }
        if (defined('AP_THEME_DIR')) {
            return (string) AP_THEME_DIR;
        }
        if (defined('AP_CONTENT_DIR')) {
            return AP_CONTENT_DIR . '/themes';
        }
        if (defined('AP_ABSPATH')) {
            return rtrim((string) AP_ABSPATH, '/\\') . '/ap-content/themes';
        }

        return dirname(__DIR__) . '/ap-content/themes';
    }

    private static function sanitizeSlug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_\\-]+/', '-', $value) ?? $value;
        $value = preg_replace('/\\-+/', '-', $value) ?? $value;

        return trim($value, '-');
    }

    /**
     * Directory name to overwrite. Prefers the requested on-disk name, then a
     * case-insensitive match. The backup slug stays the sanitized lowercase form.
     */
    private static function installedDirName(string $themesRoot, string $slug, string $requested): string
    {
        $exact = self::plainDirName($requested);
        if ($exact !== null && strtolower($exact) === $slug && self::isRealThemeDir($themesRoot . '/' . $exact)) {
            return $exact;
        }

        $entries = @scandir($themesRoot);
        if (!is_array($entries)) {
            return $slug;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || strtolower($entry) !== $slug) {
                continue;
            }
            if (self::isRealThemeDir($themesRoot . '/' . $entry)) {
                return $entry;
            }
        }

        return $slug;
    }

    /**
     * A single path segment safe to use as a theme directory name, case preserved.
     */
    private static function plainDirName(string $name): ?string
    {
        if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
            return null;
        }
        if (preg_match('/\A[A-Za-z0-9]+(?:[_-][A-Za-z0-9]+)*\z/', $name) !== 1) {
            return null;
        }

        return $name;
    }

    private static function isRealThemeDir(string $path): bool
    {
        return !is_link($path) && is_dir($path);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function slugFromHeaders(array $headers, string $fallback): string
    {
        $name = (string) ($headers['Theme Name'] ?? '');
        $slug = self::sanitizeSlug($name);
        if ($slug === '') {
            $slug = self::sanitizeSlug($fallback);
        }

        return $slug !== '' ? $slug : 'theme';
    }

    private static function ensureDir(string $path): bool
    {
        if (is_dir($path)) {
            return is_writable($path);
        }

        return @mkdir($path, 0755, true) || is_dir($path);
    }

    private static function tempDir(string $prefix): ?string
    {
        $base = rtrim(sys_get_temp_dir(), '/\\');
        $path = $base . '/' . $prefix . bin2hex(random_bytes(8));
        if (!@mkdir($path, 0700, true) && !is_dir($path)) {
            return null;
        }

        return $path;
    }

    private static function removeDir(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                if (!self::removeDir($path)) {
                    return false;
                }
            } else {
                if (!@unlink($path)) {
                    return false;
                }
            }
        }

        return @rmdir($dir);
    }

    private static function copyDir(string $src, string $dest): bool
    {
        if (!self::ensureDir($dest)) {
            return false;
        }
        $entries = @scandir($src);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $src . '/' . $entry;
            $to = $dest . '/' . $entry;
            if (is_dir($from) && !is_link($from)) {
                if (!self::copyDir($from, $to)) {
                    return false;
                }
            } else {
                if (!@copy($from, $to)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $num = $value;
        if (in_array($unit, ['g', 'm', 'k'], true)) {
            $num = substr($value, 0, -1);
        }
        $bytes = (float) $num;
        return match ($unit) {
            'g' => (int) ($bytes * 1024 * 1024 * 1024),
            'm' => (int) ($bytes * 1024 * 1024),
            'k' => (int) ($bytes * 1024),
            default => (int) $bytes,
        };
    }

    private static function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the maximum allowed size.',
            UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder on the server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write the file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.',
            default => 'File upload failed.',
        };
    }

    /**
     * Move the new tree out of the themes directory and put the backup back.
     *
     * When the backup cannot be put back, `backup_path` stays set so the only
     * remaining copy is still named in the result.
     *
     * @param array{
     *   ok: bool,
     *   slug: string,
     *   path: string,
     *   headers: array<string, string>,
     *   is_block: bool,
     *   is_classic: bool,
     *   is_child: bool,
     *   overwritten: bool,
     *   previous_version: string,
     *   backup_path: string,
     *   errors: list<string>,
     *   warnings: list<string>
     * } $result
     * @param array<string, string> $headers
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   path: string,
     *   headers: array<string, string>,
     *   is_block: bool,
     *   is_classic: bool,
     *   is_child: bool,
     *   overwritten: bool,
     *   previous_version: string,
     *   backup_path: string,
     *   errors: list<string>,
     *   warnings: list<string>
     * }
     */
    private static function failOverwriteAndRestore(
        array $result,
        string $tmpBase,
        string $backupPath,
        string $dest,
        string $slug,
        array $headers,
        string $previousVersion
    ): array {
        if ($tmpBase !== '') {
            self::removeDir($tmpBase);
        }
        self::removePlacedTheme($dest);

        $result['slug'] = $slug;
        $result['headers'] = $headers;
        $result['overwritten'] = false;
        $result['ok'] = false;
        $restored = !file_exists($dest)
            && !is_link($dest)
            && self::restoreBackupToDest($backupPath, $dest, $slug);
        if (!$restored) {
            $result['previous_version'] = $previousVersion;
            $result['backup_path'] = $backupPath;
            $result['errors'][] = 'Could not install the theme into the themes directory, '
                . 'and the previous version could not be restored. Backup: ' . $backupPath;

            return $result;
        }

        $result['errors'][] = 'Could not install the theme into the themes directory. '
            . 'The previous version was restored.';

        return $result;
    }

    /**
     * Move the installed theme into a new stamp directory.
     *
     * On failure the theme is still at $dest, or it has been put back there.
     *
     * @return array{error: string, previous_version: string, backup_path: string}
     */
    private static function backupInstalledTheme(
        string $themesRoot,
        string $dest,
        string $slug,
        ?string $contentDir
    ): array {
        $fail = static function (string $error): array {
            return ['error' => $error, 'previous_version' => '', 'backup_path' => ''];
        };

        if (!self::isBackupSlug($slug)) {
            return $fail('Could not back up the existing theme, so it was left unchanged.');
        }
        if (is_link($dest)) {
            return $fail('Cannot replace a symlinked theme path. The existing theme was left unchanged.');
        }
        if (!is_dir($dest)) {
            return $fail('Could not back up the existing theme, so it was left unchanged.');
        }

        $resolvedContent = self::resolveContentDir($contentDir, $themesRoot);
        $backupRoot = self::ensureBackupRoot($resolvedContent, $themesRoot);
        if ($backupRoot === null) {
            return $fail('Could not prepare the theme backup directory. The existing theme was left unchanged.');
        }

        $slugDir = $backupRoot . '/' . $slug;
        if (is_link($slugDir) || !self::ensurePrivateDir($slugDir) || is_link($slugDir)) {
            return $fail('Could not prepare the theme backup directory. The existing theme was left unchanged.');
        }

        $stampDir = self::createBackupStamp($slugDir);
        if ($stampDir === null) {
            return $fail('Could not prepare the theme backup directory. The existing theme was left unchanged.');
        }

        $previousVersion = self::versionFromThemeDir($dest);
        $payload = $stampDir . '/' . $slug;
        $moved = self::movePath($dest, $payload)
            && self::backupPayloadIsSafe($backupRoot, $themesRoot, $payload);
        if (!$moved) {
            if (!file_exists($dest) && !is_link($dest) && (is_dir($payload) || is_link($payload))) {
                self::movePath($payload, $dest);
            }
            self::removeBackupStamp($stampDir);

            return $fail('Could not back up the existing theme, so it was left unchanged.');
        }

        $realStamp = realpath($stampDir);

        return [
            'error' => '',
            'previous_version' => $previousVersion,
            'backup_path' => $realStamp === false ? $stampDir : $realStamp,
        ];
    }

    /**
     * Move `{stamp}/{slug}` back to the themes directory and drop the empty stamp.
     */
    private static function restoreBackupToDest(string $stampDir, string $dest, string $slug): bool
    {
        $payload = rtrim($stampDir, '/\\') . '/' . $slug;
        if (is_link($payload) || !is_dir($payload) || is_link($dest) || file_exists($dest)) {
            return false;
        }
        if (!self::movePath($payload, $dest) || !is_dir($dest) || is_link($dest)) {
            return false;
        }

        self::removeBackupStamp($stampDir);

        return true;
    }

    /**
     * @param array{stamp: string, payload: string, version: string, name: string} $found
     * @param array{
     *   ok: bool,
     *   slug: string,
     *   version: string,
     *   backup_path: string,
     *   errors: list<string>
     * } $result
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   version: string,
     *   backup_path: string,
     *   errors: list<string>
     * }
     */
    private static function finishRestore(
        array $result,
        array $found,
        string $dest,
        string $slug,
        string $displaced
    ): array {
        if (file_exists($dest) || is_link($dest)) {
            return self::abortRestore($result, $dest, $slug, $displaced, $found['payload']);
        }

        $payload = $found['payload'];
        $moved = self::movePath($payload, $dest);
        $style = $dest . '/style.css';
        $liveOk = $moved
            && is_dir($dest)
            && !is_link($dest)
            && is_file($style)
            && !is_link($style);
        if (!$liveOk) {
            if (!is_dir($payload) && is_dir($dest) && !is_link($dest)) {
                self::movePath($dest, $payload);
            }
            self::removePlacedTheme($dest);
            if ($displaced !== '') {
                if (!self::restoreBackupToDest($displaced, $dest, $slug)) {
                    $result['backup_path'] = $displaced;
                    $result['errors'][] = 'Could not restore the previous theme, '
                        . 'and the installed theme could not be put back.';

                    return $result;
                }
                $result['errors'][] = 'Could not restore the previous theme. The installed theme was left unchanged.';

                return $result;
            }
            $result['errors'][] = 'Could not restore the previous theme.';

            return $result;
        }

        self::removeBackupStamp($found['stamp']);
        if ($displaced !== '') {
            self::pruneSlugBackups(dirname($displaced), self::DEFAULT_MAX_BACKUPS);
        }

        $result['ok'] = true;
        $result['version'] = $found['version'];
        $result['backup_path'] = $displaced;

        return $result;
    }

    /**
     * Put the theme that was installed before this restore back in place.
     *
     * @param array{
     *   ok: bool,
     *   slug: string,
     *   version: string,
     *   backup_path: string,
     *   errors: list<string>
     * } $result
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   version: string,
     *   backup_path: string,
     *   errors: list<string>
     * }
     */
    private static function abortRestore(
        array $result,
        string $dest,
        string $slug,
        string $displaced,
        string $payload
    ): array {
        if (!is_dir($payload) && is_dir($dest) && !is_link($dest)) {
            self::movePath($dest, $payload);
        }
        self::removePlacedTheme($dest);
        if ($displaced === '') {
            $result['errors'][] = 'Could not restore the previous theme.';

            return $result;
        }
        if (!file_exists($dest) && !is_link($dest) && self::restoreBackupToDest($displaced, $dest, $slug)) {
            $result['errors'][] = 'Could not restore the previous theme. The installed theme was left unchanged.';

            return $result;
        }

        $result['backup_path'] = $displaced;
        $result['errors'][] = 'Could not restore the previous theme, and the installed theme could not be put back.';

        return $result;
    }

    /**
     * @return array{ok: bool, slug: string, version: string, backup_path: string, errors: list<string>}
     */
    private static function emptyRestoreResult(): array
    {
        return [
            'ok' => false,
            'slug' => '',
            'version' => '',
            'backup_path' => '',
            'errors' => [],
        ];
    }

    /**
     * Newest stamp whose payload is `{stamp}/{slug}` with a real style.css.
     *
     * @param array<string, mixed> $args
     *
     * @return array{stamp: string, payload: string, version: string, name: string}|null
     */
    private static function findRestorableBackup(string $slug, string $themesRoot, array $args): ?array
    {
        $contentDir = self::resolveContentDir(
            isset($args['content_dir']) && is_string($args['content_dir']) ? $args['content_dir'] : null,
            $themesRoot
        );
        if ($contentDir === '') {
            return null;
        }

        $backupParent = rtrim($contentDir, '/\\') . '/' . self::BACKUP_PARENT_NAME;
        if (
            is_link($backupParent)
            || !is_dir($backupParent)
            || self::directoryIsInside($themesRoot, $backupParent)
            || self::directoryIsInside($backupParent, $themesRoot)
        ) {
            return null;
        }

        $slugDir = $backupParent . '/' . $slug;
        if (is_link($slugDir) || !is_dir($slugDir)) {
            return null;
        }

        $rootReal = realpath($backupParent);
        $slugReal = realpath($slugDir);
        if ($rootReal === false || $slugReal === false) {
            return null;
        }
        if (!self::pathIsInside(self::normalizeFsPath($rootReal), self::normalizeFsPath($slugReal))) {
            return null;
        }

        $stampDir = self::newestBackupStamp($slugReal);
        if ($stampDir === null) {
            return null;
        }

        $payload = $stampDir . '/' . $slug;
        if (!self::backupPayloadIsSafe($rootReal, $themesRoot, $payload)) {
            return null;
        }

        $headers = self::headersFromThemeDir($payload);
        if ($headers === [] || trim((string) ($headers['Theme Name'] ?? '')) === '') {
            return null;
        }

        $realStamp = realpath($stampDir);

        return [
            'stamp' => $realStamp === false ? $stampDir : $realStamp,
            'payload' => $payload,
            'version' => trim((string) ($headers['Version'] ?? '')),
            'name' => trim((string) ($headers['Theme Name'] ?? '')),
        ];
    }

    /**
     * Create `{content}/.ap-theme-backups` at mode 0700, outside the themes directory.
     *
     * A deny `.htaccess` is written in that directory when one is not already there.
     */
    private static function ensureBackupRoot(string $contentDir, string $themesRoot): ?string
    {
        if ($contentDir === '' || !is_dir($contentDir) || is_link($contentDir) || !is_writable($contentDir)) {
            return null;
        }

        $root = rtrim($contentDir, '/\\') . '/' . self::BACKUP_PARENT_NAME;
        if (
            is_link($root)
            || self::directoryIsInside($themesRoot, $root)
            || self::directoryIsInside($root, $themesRoot)
        ) {
            return null;
        }
        if (!self::ensurePrivateDir($root) || is_link($root)) {
            return null;
        }

        $real = realpath($root);
        $contentReal = realpath($contentDir);
        if ($real === false || $contentReal === false) {
            return null;
        }
        if (!self::pathIsInside(self::normalizeFsPath($contentReal), self::normalizeFsPath($real))) {
            return null;
        }
        if (self::directoryIsInside($themesRoot, $real)) {
            return null;
        }

        $deny = $real . '/.htaccess';
        if (!is_file($deny)) {
            $written = @file_put_contents($deny, self::BACKUP_HTACCESS);
            if ($written === false) {
                return null;
            }
            @chmod($deny, 0644);
        }

        return $real;
    }

    /**
     * Create one `{YmdHis}{sequence}-{hex}` directory under the slug's backup directory.
     *
     * The sequence is per process so two backups in the same UTC second still
     * sort in the order they were created.
     */
    private static function createBackupStamp(string $slugDir): ?string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $sequence = self::$backupSequence + 1 + $attempt;
            if ($sequence > 999999) {
                return null;
            }

            try {
                $hex = bin2hex(random_bytes(4));
            } catch (\Throwable) {
                return null;
            }

            $stamp = gmdate('YmdHis') . sprintf('%06d', $sequence) . '-' . $hex;
            if (preg_match(self::BACKUP_STAMP_PATTERN, $stamp) !== 1) {
                continue;
            }

            $path = $slugDir . '/' . $stamp;
            if (!@mkdir($path, 0700)) {
                continue;
            }

            self::$backupSequence = $sequence;
            @chmod($path, 0700);
            if (is_dir($path) && !is_link($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Whether a backed-up theme resolved inside the backup root and outside themes.
     */
    private static function backupPayloadIsSafe(string $backupRoot, string $themesRoot, string $payload): bool
    {
        if (is_link($payload) || !is_dir($payload)) {
            return false;
        }

        $rootReal = realpath($backupRoot);
        $payloadReal = realpath($payload);
        if ($rootReal === false || $payloadReal === false) {
            return false;
        }

        $root = self::normalizeFsPath($rootReal);
        $path = self::normalizeFsPath($payloadReal);
        if (!self::pathIsInside($root, $path)) {
            return false;
        }

        $themesReal = realpath($themesRoot);
        if ($themesReal !== false) {
            $themes = self::normalizeFsPath($themesReal);
            if ($path === $themes || self::pathIsInside($themes, $path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Move a directory. `rename` is used when it succeeds.
     *
     * When `rename` fails and the destination was not created, the tree is
     * copied and the source is removed. A failed copy removes a partial
     * destination. Symlinks are refused.
     */
    private static function movePath(string $from, string $to): bool
    {
        if ($from === '' || $to === '' || is_link($from) || is_link($to) || file_exists($to) || !is_dir($from)) {
            return false;
        }

        if (@rename($from, $to)) {
            return is_dir($to) && !is_link($to);
        }
        if (file_exists($to) || is_link($to)) {
            return false;
        }
        if (!self::copyDir($from, $to)) {
            self::removePlacedTheme($to);

            return false;
        }
        if (!self::removeDir($from)) {
            self::removePlacedTheme($to);

            return false;
        }

        return is_dir($to) && !is_link($to);
    }

    /**
     * Delete a partial theme destination. A missing path counts as clear.
     */
    private static function removePlacedTheme(string $dest): bool
    {
        if (is_link($dest) || (file_exists($dest) && !is_dir($dest))) {
            return @unlink($dest);
        }
        if (is_dir($dest)) {
            return self::removeDir($dest);
        }

        return true;
    }

    /**
     * Delete one stamp directory. Removes the slug directory and backup root when they are empty.
     */
    private static function removeBackupStamp(string $stampDir): void
    {
        $stampDir = rtrim($stampDir, '/\\');
        $stamp = basename($stampDir);
        if (preg_match(self::BACKUP_STAMP_PATTERN, $stamp) !== 1) {
            return;
        }

        $slugDir = dirname($stampDir);
        $root = dirname($slugDir);
        if (basename($root) !== self::BACKUP_PARENT_NAME || is_link($stampDir)) {
            return;
        }

        self::removeDir($stampDir);
        if (!is_dir($slugDir) || is_link($slugDir) || !self::directoryIsEmpty($slugDir)) {
            return;
        }
        @rmdir($slugDir);

        if (!is_dir($root) || is_link($root)) {
            return;
        }

        $entries = @scandir($root);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.htaccess') {
                continue;
            }

            return;
        }

        @unlink($root . '/.htaccess');
        @rmdir($root);
    }

    /**
     * Keep the newest stamp directories for one slug and delete the rest.
     *
     * `$slugDir` is `{content}/.ap-theme-backups/{slug}`. Names that are not
     * stamp directories are left alone.
     */
    private static function pruneSlugBackups(string $slugDir, int $keep): void
    {
        if ($keep < 1 || is_link($slugDir) || !is_dir($slugDir)) {
            return;
        }
        if (basename(dirname($slugDir)) !== self::BACKUP_PARENT_NAME) {
            return;
        }

        $entries = @scandir($slugDir);
        if (!is_array($entries)) {
            return;
        }

        $stamps = [];
        foreach ($entries as $entry) {
            if (preg_match(self::BACKUP_STAMP_PATTERN, $entry) !== 1) {
                continue;
            }
            $path = $slugDir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $stamps[] = $entry;
            }
        }

        rsort($stamps, SORT_STRING);
        foreach (array_slice($stamps, $keep) as $entry) {
            self::removeDir($slugDir . '/' . $entry);
        }
    }

    private static function newestBackupStamp(string $slugDir): ?string
    {
        if (is_link($slugDir) || !is_dir($slugDir)) {
            return null;
        }

        $entries = @scandir($slugDir);
        if (!is_array($entries)) {
            return null;
        }

        $stamps = [];
        foreach ($entries as $entry) {
            if (preg_match(self::BACKUP_STAMP_PATTERN, $entry) !== 1) {
                continue;
            }
            $path = $slugDir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $stamps[] = $entry;
            }
        }
        if ($stamps === []) {
            return null;
        }

        rsort($stamps, SORT_STRING);

        return $slugDir . '/' . $stamps[0];
    }

    /**
     * Content directory that owns `.ap-theme-backups`.
     *
     * An explicit directory wins. Otherwise `AP_CONTENT_DIR` wins when that
     * constant is defined and non-empty. Otherwise the parent of the themes
     * directory is used.
     */
    private static function resolveContentDir(?string $contentDir, string $themesRoot): string
    {
        if ($contentDir !== null && trim($contentDir) !== '') {
            return rtrim($contentDir, '/\\');
        }
        if (defined('AP_CONTENT_DIR') && is_string(AP_CONTENT_DIR) && AP_CONTENT_DIR !== '') {
            return rtrim(AP_CONTENT_DIR, '/\\');
        }

        $themesRoot = rtrim($themesRoot, '/\\');
        if ($themesRoot !== '' && $themesRoot !== '.' && $themesRoot !== '/') {
            $parent = dirname($themesRoot);
            if ($parent !== '' && $parent !== '.' && $parent !== $themesRoot) {
                return $parent;
            }
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private static function headersFromThemeDir(string $dir): array
    {
        $style = rtrim($dir, '/\\') . '/style.css';
        if (!is_file($style) || is_link($style)) {
            return [];
        }
        $raw = @file_get_contents($style);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        return self::parseStyleCssContents($raw);
    }

    private static function versionFromThemeDir(string $dir): string
    {
        return trim((string) (self::headersFromThemeDir($dir)['Version'] ?? ''));
    }

    private static function isBackupSlug(string $slug): bool
    {
        return $slug !== '.'
            && $slug !== '..'
            && !str_contains($slug, '/')
            && !str_contains($slug, '\\')
            && preg_match('/\A[a-z0-9]+(?:[_-][a-z0-9]+)*\z/', $slug) === 1;
    }

    /**
     * Create a directory at mode 0700. An existing directory is left unchanged.
     */
    private static function ensurePrivateDir(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (is_dir($path)) {
            return is_writable($path);
        }
        if (!@mkdir($path, 0700, true) && !is_dir($path)) {
            return false;
        }
        @chmod($path, 0700);

        return is_dir($path) && !is_link($path) && is_writable($path);
    }

    private static function directoryIsEmpty(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir)) {
            return false;
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $path is the same as $root or a location inside it.
     */
    private static function directoryIsInside(string $root, string $path): bool
    {
        $rootNorm = self::normalizeFsPath(rtrim($root, '/\\'));
        $pathNorm = self::normalizeFsPath(rtrim($path, '/\\'));
        if ($rootNorm === '' || $pathNorm === '') {
            return false;
        }
        if ($pathNorm === $rootNorm || self::pathIsInside($rootNorm, $pathNorm)) {
            return true;
        }

        $rootReal = realpath($root);
        $pathReal = realpath($path);
        if ($rootReal === false || $pathReal === false) {
            return false;
        }
        $rootReal = self::normalizeFsPath($rootReal);
        $pathReal = self::normalizeFsPath($pathReal);

        return $pathReal === $rootReal || self::pathIsInside($rootReal, $pathReal);
    }

    private static function pathIsInside(string $root, string $path): bool
    {
        $root = self::normalizeFsPath($root);
        $path = self::normalizeFsPath($path);
        if ($root === '' || $path === '') {
            return false;
        }

        return $path === $root || str_starts_with($path, $root . '/');
    }

    private static function normalizeFsPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return $path;
    }
}

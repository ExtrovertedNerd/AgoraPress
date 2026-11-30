<?php

/**
 * Verified extension download handler.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Download
{
    private const MAX_SIG_BYTES = 4096;
    private const ZIP_TIMEOUT_SECONDS = 30;

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $opts
     * @return array{ok: bool, error: string, path: string}
     */
    public static function fetchVerified(
        array $entry,
        ?callable $transport = null,
        array $opts = []
    ): array {
        $tmpDir = $opts['tmp_dir'] ?? sys_get_temp_dir();

        $zipRes = AP_Ext_Http::get(
            $entry['download_url'],
            (int) $entry['size'],
            $transport,
            self::ZIP_TIMEOUT_SECONDS
        );
        if ((int) $zipRes['status'] === 0 || !empty($zipRes['error'])) {
            return ['ok' => false, 'error' => $zipRes['error'], 'path' => ''];
        }
        $body = $zipRes['body'];

        if (strlen($body) !== (int) $entry['size']) {
            return ['ok' => false, 'error' => 'size_mismatch', 'path' => ''];
        }

        if (!hash_equals($entry['sha256'], hash('sha256', $body))) {
            return ['ok' => false, 'error' => 'sha256_mismatch', 'path' => ''];
        }

        $sigRes = AP_Ext_Http::get(
            $entry['signature_url'],
            self::MAX_SIG_BYTES,
            $transport
        );
        if ((int) $sigRes['status'] === 0 || !empty($sigRes['error'])) {
            return ['ok' => false, 'error' => $sigRes['error'], 'path' => ''];
        }
        $sigBody = $sigRes['body'];

        $lines = preg_split('/\r\n|\r|\n/', $sigBody);
        $sigLine = $lines[1] ?? '';
        if (trim($sigLine) !== $entry['signature']) {
            return ['ok' => false, 'error' => 'signature_mismatch', 'path' => ''];
        }

        $path = tempnam($tmpDir, 'apext');
        if ($path === false || file_put_contents($path, $body) === false || chmod($path, 0600) === false) {
            if ($path !== false) {
                @unlink($path);
            }
            return ['ok' => false, 'error' => 'temp_failed', 'path' => ''];
        }

        $verifyRes = AP_Minisign::verifyFile(
            $path,
            $sigBody,
            $opts['pub_key'] ?? null,
            (int) $entry['size']
        );
        if (!$verifyRes['ok']) {
            @unlink($path);
            return ['ok' => false, 'error' => $verifyRes['error'], 'path' => ''];
        }

        if ($verifyRes['trusted_comment'] !== $entry['signature_trusted_comment']) {
            @unlink($path);
            return ['ok' => false, 'error' => 'comment_mismatch', 'path' => ''];
        }

        return ['ok' => true, 'error' => '', 'path' => $path];
    }
}

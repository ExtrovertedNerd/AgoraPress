<?php

/**
 * Minisign key and signature parsing utilities.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Minisign
{
    public const PUBLIC_KEY = 'RWSLydGy04pSdvP3v1HrOtpIy6/tipJLqWQG1JK95XYnjohyKcKr/jFu';
    public const KEY_ID = '76528AD3B2D1C98B';
    public const DEFAULT_MAX_BYTES = 41943040;
    private const MAX_SIG_FILE_BYTES = 4096;

    public static function available(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached') &&
               function_exists('sodium_crypto_generichash_init');
    }

    public static function decodePublicKey(string $b64): ?array
    {
        $raw = base64_decode(trim($b64), true);
        if ($raw === false || strlen($raw) !== 42 || substr($raw, 0, 2) !== 'Ed') {
            return null;
        }

        return [
            'key_id' => strtoupper(bin2hex(strrev(substr($raw, 2, 8)))),
            'key'    => substr($raw, 10),
        ];
    }

    public static function parseSignature(string $text): ?array
    {
        if ($text === '' || strlen($text) > self::MAX_SIG_FILE_BYTES) {
            return null;
        }

        $lines = preg_split('/\r\n|\n|\r/', trim($text));
        if (count($lines) < 4) {
            return null;
        }

        if (strpos($lines[0], 'untrusted comment:') !== 0) {
            return null;
        }

        $sigRaw = base64_decode($lines[1], true);
        if ($sigRaw === false || strlen($sigRaw) !== 74) {
            return null;
        }

        $globalSig = base64_decode($lines[3], true);
        if ($globalSig === false || strlen($globalSig) !== 64) {
            return null;
        }

        if (strpos($lines[2], 'trusted comment: ') !== 0) {
            return null;
        }

        return [
            'alg'             => substr($sigRaw, 0, 2),
            'key_id'          => strtoupper(bin2hex(strrev(substr($sigRaw, 2, 8)))),
            'sig'             => substr($sigRaw, 10),
            'trusted_comment' => substr($lines[2], 17),
            'global_sig'      => $globalSig,
        ];
    }

    private static function prepare(
        string $minisig,
        ?string $publicKeyB64
    ): array {
        if (!self::available()) {
            return ['ok' => false, 'error' => 'sodium_missing', 'trusted_comment' => ''];
        }

        $sig = self::parseSignature($minisig);
        if ($sig === null) {
            return ['ok' => false, 'error' => 'bad_format', 'trusted_comment' => ''];
        }

        $key = self::decodePublicKey($publicKeyB64 ?? self::PUBLIC_KEY);
        if ($key === null) {
            return ['ok' => false, 'error' => 'bad_key', 'trusted_comment' => ''];
        }

        if ($sig['alg'] !== 'ED') {
            return ['ok' => false, 'error' => 'unsupported_algorithm', 'trusted_comment' => ''];
        }

        if (!hash_equals($key['key_id'], $sig['key_id'])) {
            return ['ok' => false, 'error' => 'key_id_mismatch', 'trusted_comment' => ''];
        }

        return ['ok' => true, 'sig' => $sig, 'key' => $key];
    }

    private static function finish(
        string $messageHash,
        array $sig,
        array $key
    ): array {
        if (!sodium_crypto_sign_verify_detached($sig['sig'], $messageHash, $key['key'])) {
            return ['ok' => false, 'error' => 'bad_signature', 'trusted_comment' => ''];
        }

        $globalData = $sig['sig'] . $sig['trusted_comment'];
        if (!sodium_crypto_sign_verify_detached($sig['global_sig'], $globalData, $key['key'])) {
            return ['ok' => false, 'error' => 'bad_global_signature', 'trusted_comment' => ''];
        }

        return [
            'ok'              => true,
            'error'           => '',
            'trusted_comment' => $sig['trusted_comment'],
        ];
    }

    /**
     * @return array{ok: bool, error: string, trusted_comment: string}
     */
    public static function verifyString(
        string $data,
        string $minisig,
        ?string $publicKeyB64 = null,
        int $maxBytes = self::DEFAULT_MAX_BYTES
    ): array {
        $prep = self::prepare($minisig, $publicKeyB64);
        if (!$prep['ok']) {
            return $prep;
        }

        if (strlen($data) > $maxBytes) {
            return ['ok' => false, 'error' => 'too_large', 'trusted_comment' => ''];
        }

        $hash = sodium_crypto_generichash($data, '', 64);
        return self::finish($hash, $prep['sig'], $prep['key']);
    }

    /**
     * @return array{ok: bool, error: string, trusted_comment: string}
     */
    public static function verifyFile(
        string $path,
        string $minisig,
        ?string $publicKeyB64 = null,
        int $maxBytes = self::DEFAULT_MAX_BYTES
    ): array {
        $prep = self::prepare($minisig, $publicKeyB64);
        if (!$prep['ok']) {
            return $prep;
        }

        if (!is_readable($path)) {
            return ['ok' => false, 'error' => 'unreadable', 'trusted_comment' => ''];
        }

        $size = filesize($path);
        if ($size !== false && $size > $maxBytes) {
            return ['ok' => false, 'error' => 'too_large', 'trusted_comment' => ''];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return ['ok' => false, 'error' => 'unreadable', 'trusted_comment' => ''];
        }

        $state = sodium_crypto_generichash_init('', 64);
        $bytesRead = 0;

        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }

            $bytesRead += strlen($chunk);
            if ($bytesRead > $maxBytes) {
                fclose($handle);
                return ['ok' => false, 'error' => 'too_large', 'trusted_comment' => ''];
            }

            sodium_crypto_generichash_update($state, $chunk);
        }

        fclose($handle);
        $hash = sodium_crypto_generichash_final($state, 64);
        return self::finish($hash, $prep['sig'], $prep['key']);
    }
}

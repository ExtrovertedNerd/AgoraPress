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
}

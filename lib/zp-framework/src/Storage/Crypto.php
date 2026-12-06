<?php

namespace Zpdock\Framework\Storage;

/**
 * Encrypt/decrypt destination credentials at rest. Key is derived from the WP
 * salts (so moving/cloning a site invalidates stored secrets — the user
 * reconnects). See zp-backup-implementation.md §3.2.
 *
 * Blob format: "v1:<cipher>:<base64(nonce)>:<base64(ciphertext)>" — self-describing.
 * cipher = 'sodium' (secretbox) when libsodium is available, else 'aesgcm'
 * (OpenSSL AES-256-GCM, tag appended to the ciphertext).
 */
final class Crypto
{
    private const INFO   = 'zp-framework-storage-v1';
    private const PREFIX = 'v1';

    public static function encrypt(string $plaintext): string
    {
        $key = self::key();

        if (self::hasSodium()) {
            $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
            self::memzero($key);

            return self::pack('sodium', $nonce, $cipher);
        }

        $nonce = random_bytes(12); // GCM IV
        $tag   = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Crypto: AES-256-GCM encryption failed.');
        }

        // Append the 16-byte auth tag so decrypt can split it back out.
        return self::pack('aesgcm', $nonce, $cipher . $tag);
    }

    public static function decrypt(string $blob): string
    {
        [$cipherName, $nonce, $data] = self::unpack($blob);
        $key = self::key();

        if ($cipherName === 'sodium') {
            if (!self::hasSodium()) {
                throw new \RuntimeException('Crypto: libsodium not available to decrypt this blob.');
            }
            $plain = sodium_crypto_secretbox_open($data, $nonce, $key);
            self::memzero($key);
            if ($plain === false) {
                throw new \RuntimeException('Crypto: decryption failed (tampered or wrong key).');
            }

            return $plain;
        }

        if ($cipherName === 'aesgcm') {
            $tag        = substr($data, -16);
            $ciphertext = substr($data, 0, -16);
            $plain      = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
            if ($plain === false) {
                throw new \RuntimeException('Crypto: decryption failed (tampered or wrong key).');
            }

            return $plain;
        }

        throw new \RuntimeException(esc_html("Crypto: unknown cipher '{$cipherName}'."));
    }

    private static function pack(string $cipher, string $nonce, string $data): string
    {
        return implode(':', [self::PREFIX, $cipher, base64_encode($nonce), base64_encode($data)]);
    }

    /** @return array{0:string,1:string,2:string} [cipher, nonce, data] */
    private static function unpack(string $blob): array
    {
        $parts = explode(':', $blob, 4);
        if (count($parts) !== 4 || $parts[0] !== self::PREFIX) {
            throw new \RuntimeException('Crypto: malformed blob.');
        }
        $nonce = base64_decode($parts[2], true);
        $data  = base64_decode($parts[3], true);
        if ($nonce === false || $data === false) {
            throw new \RuntimeException('Crypto: malformed blob (base64).');
        }

        return [$parts[1], $nonce, $data];
    }

    private static function hasSodium(): bool
    {
        return function_exists('sodium_crypto_secretbox')
            && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES');
    }

    /**
     * Best-effort key wipe. The paragonie/sodium_compat polyfill (used by WP when
     * the native libsodium extension is absent) throws from sodium_memzero because
     * it cannot securely wipe PHP memory — that must never break encryption, so we
     * swallow it. When the native extension is present the wipe happens for real.
     */
    private static function memzero(string &$key): void
    {
        try {
            sodium_memzero($key);
        } catch (\Throwable $e) {
            $key = '';
        }
    }

    /** 32-byte key via HKDF-SHA256 over the concatenated WP salts. */
    private static function key(): string
    {
        $material = (defined('AUTH_KEY') ? AUTH_KEY : '')
            . (defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '')
            . (defined('LOGGED_IN_KEY') ? LOGGED_IN_KEY : '')
            . (defined('NONCE_KEY') ? NONCE_KEY : '');

        // Fall back to a stable, install-specific value if salts are undefined
        // (never in real WP, but keeps CLI harnesses from producing an empty key).
        if ($material === '') {
            $material = (string) get_option('zpdock_framework_crypto_fallback');
            if ($material === '') {
                $material = bin2hex(random_bytes(32));
                add_option('zpdock_framework_crypto_fallback', $material, '', 'no');
            }
        }

        return hash_hkdf('sha256', $material, 32, self::INFO);
    }
}

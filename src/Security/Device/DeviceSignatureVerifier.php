<?php

declare(strict_types=1);

namespace App\Security\Device;

/**
 * Pure crypto for device-bound requests: no container, no database, so it can be tested
 * on its own.
 *
 * Protocol (v1), the same for the storefront (WebCrypto) and the mobile app:
 *  - The device generates an ECDSA P-256 key pair once. The private key never leaves it
 *    (non-extractable WebCrypto key in IndexedDB; Keychain / Keystore on mobile).
 *  - keyId = base64url( SHA-256( SPKI DER of the public key ) ).
 *  - Each signed request carries these headers:
 *        X-Device-Key-Id      keyId
 *        X-Device-Public-Key  base64 SPKI DER (only needed until the server knows the key;
 *                             the storefront always sends it, it is public)
 *        X-Device-Timestamp   Unix time in seconds
 *        X-Device-Nonce       random, 16-128 chars of [A-Za-z0-9_-]
 *        X-Device-Signature   base64url ECDSA-SHA256 signature, raw r||s (64 bytes, what
 *                             WebCrypto returns) or DER (what most native libraries return)
 *  - The signed string is the lines below joined by "\n":
 *        BFU-DEVICE-V1
 *        <HTTP METHOD, upper case>
 *        <URL path, no query string, e.g. /api/paystack/initialize-payment>
 *        <timestamp>
 *        <nonce>
 *        <base64url SHA-256 of the raw request body; of "" when there is no body>
 */
final class DeviceSignatureVerifier
{
    public const VERSION = 'BFU-DEVICE-V1';

    public static function canonicalString(string $method, string $path, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [
            self::VERSION,
            strtoupper($method),
            $path,
            $timestamp,
            $nonce,
            self::base64UrlEncode(hash('sha256', $body, true)),
        ]);
    }

    /**
     * Decodes a base64 (standard or url-safe) SPKI DER and returns it, or null when it is
     * not a P-256 EC public key.
     */
    public static function decodeP256PublicKey(string $encoded): ?string
    {
        $der = self::base64Decode($encoded);
        if (null === $der || \strlen($der) < 59 || \strlen($der) > 200) {
            return null;
        }

        $key = openssl_pkey_get_public(self::spkiDerToPem($der));
        if (false === $key) {
            return null;
        }

        $details = openssl_pkey_get_details($key);
        if (false === $details || OPENSSL_KEYTYPE_EC !== ($details['type'] ?? null)) {
            return null;
        }

        if ('prime256v1' !== ($details['ec']['curve_name'] ?? null)) {
            return null;
        }

        return $der;
    }

    public static function keyIdFromSpkiDer(string $der): string
    {
        return self::base64UrlEncode(hash('sha256', $der, true));
    }

    public static function spkiDerToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function verify(string $publicKeyPem, string $data, string $signature): bool
    {
        $raw = self::base64Decode($signature);
        if (null === $raw) {
            return false;
        }

        // WebCrypto returns IEEE P1363 (r||s); OpenSSL wants ASN.1 DER.
        $der = 64 === \strlen($raw) ? self::rawSignatureToDer($raw) : $raw;

        $key = openssl_pkey_get_public($publicKeyPem);
        if (false === $key) {
            return false;
        }

        return 1 === openssl_verify($data, $der, $key, OPENSSL_ALGO_SHA256);
    }

    public static function isValidNonce(string $nonce): bool
    {
        // \z, not $: $ also matches before a final newline, which would let "<nonce>\n" through.
        return 1 === preg_match('/^[A-Za-z0-9_-]{16,128}\z/', $nonce);
    }

    public static function rawSignatureToDer(string $raw): string
    {
        $r = self::derInteger(substr($raw, 0, 32));
        $s = self::derInteger(substr($raw, 32, 32));
        $sequence = $r . $s;

        return "\x30" . self::derLength(\strlen($sequence)) . $sequence;
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64Decode(string $value): ?string
    {
        $value = strtr(trim($value), '-_', '+/');
        $padding = \strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($value, true);

        return false === $decoded || '' === $decoded ? null : $decoded;
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ('' === $bytes) {
            $bytes = "\x00";
        }
        // A leading 1 bit would make the integer negative: prefix a zero byte.
        if (\ord($bytes[0]) > 0x7F) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . self::derLength(\strlen($bytes)) . $bytes;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return \chr($length);
        }

        $encoded = ltrim(pack('N', $length), "\x00");

        return \chr(0x80 | \strlen($encoded)) . $encoded;
    }
}

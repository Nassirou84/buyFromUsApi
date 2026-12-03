<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Device\DeviceSignatureVerifier as V;
use PHPUnit\Framework\TestCase;

/**
 * The vector below was produced by the browser's WebCrypto (ECDSA P-256, raw r||s
 * signature), exactly as the storefront signs requests, so this pins PHP <-> browser interop.
 */
final class DeviceSignatureVerifierTest extends TestCase
{
    private const SPKI = 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE3INeSFE+9bAcWNaR0uzmjaANlx0FeLhpY4ZX/D7xSVplXpF+Gqrncte2a5vzjk8qGR5sn3+LFg4/ImWkX/vh2w==';
    private const KEY_ID = 'pyHrjbL0GzY64UIMMKhg76hfys2gOkWBQEEJ1uVDRSw';
    private const BODY = '{"basketUid":"B-abc123","paymentMethod":"card"}';
    private const TS = '1796273555';
    private const NONCE = 'F3pUBqp2B-jxqIMvuFY3lg';
    private const SIG = 'RIjyICcIHZ1HOf1v62L3qpO4HdHvFxr5Sixa_eg5MR-R6JoL0Qk-MiNSXGO08JGgHenBeyqRZDiEIVRY_uYRIg';

    public function testWebCryptoSignatureVerifies(): void
    {
        $der = V::decodeP256PublicKey(self::SPKI);
        self::assertNotNull($der);
        self::assertSame(self::KEY_ID, V::keyIdFromSpkiDer($der));

        $canonical = V::canonicalString('POST', '/api/paystack/initialize-payment', self::TS, self::NONCE, self::BODY);
        self::assertTrue(V::verify(V::spkiDerToPem($der), $canonical, self::SIG));
    }

    public function testAnyChangeToTheRequestBreaksTheSignature(): void
    {
        $pem = V::spkiDerToPem((string) V::decodeP256PublicKey(self::SPKI));

        foreach ([
            ['GET', '/api/paystack/initialize-payment', self::TS, self::NONCE, self::BODY],
            ['POST', '/api/devices/approval-requests/x/approve', self::TS, self::NONCE, self::BODY],
            ['POST', '/api/paystack/initialize-payment', (string) ((int) self::TS + 1), self::NONCE, self::BODY],
            ['POST', '/api/paystack/initialize-payment', self::TS, self::NONCE . 'A', self::BODY],
            ['POST', '/api/paystack/initialize-payment', self::TS, self::NONCE, str_replace('card', 'mobile_money', self::BODY)],
        ] as $case) {
            self::assertFalse(V::verify($pem, V::canonicalString(...$case), self::SIG), implode(' ', $case));
        }
    }

    public function testDerSignaturesFromNativeLibrariesVerify(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $pem = openssl_pkey_get_details($key)['key'];
        $data = V::canonicalString('POST', '/api/x', '1', str_repeat('a', 16), '');
        openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256);

        self::assertTrue(V::verify($pem, $data, V::base64UrlEncode($der)));
    }

    public function testOnlyP256KeysAreAccepted(): void
    {
        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $pem = openssl_pkey_get_details($rsa)['key'];
        $spki = base64_encode((string) base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pem)));

        self::assertNull(V::decodeP256PublicKey($spki));
        self::assertNull(V::decodeP256PublicKey('not base64 at all !!'));
    }

    public function testNonceFormat(): void
    {
        self::assertTrue(V::isValidNonce('F3pUBqp2B-jxqIMvuFY3lg'));
        self::assertFalse(V::isValidNonce('short'));
        self::assertFalse(V::isValidNonce(str_repeat('a', 16) . "\n"));
    }
}

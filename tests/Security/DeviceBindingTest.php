<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Service\DeviceTrustScheduler;
use App\Enumeration\DeviceRecoveryStatusEnum;
use App\Entity\Basket;
use App\Entity\BlockedTransaction;
use App\Entity\DeviceRecovery;
use App\Entity\Notification;
use App\Entity\PaymentMethod;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\TrustedDeviceStatusEnum;
use App\Security\Device\DeviceSignatureVerifier as V;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use OpenSSLAsymmetricKey;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Device binding: only trusted devices pay; other devices' payments are blocked and must
 * be approved from a different, trusted device key.
 */
final class DeviceBindingTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        // .env.test turns binding off for the rest of the suite; these tests need it on.
        $_SERVER['DEVICE_BINDING_ENFORCED'] = $_ENV['DEVICE_BINDING_ENFORCED'] = '1';
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        $_SERVER['DEVICE_BINDING_ENFORCED'] = $_ENV['DEVICE_BINDING_ENFORCED'] = '0';
        parent::tearDown();
    }

    public function testAccessTokenOnlyWorksFromTheDeviceItWasIssuedTo(): void
    {
        $device = $this->newKey();
        $this->signedRequest($device, 'POST', '/api/mobile/auth/register', [
            'email' => 'bound@test.com', 'password' => 'Passw0rd!x', 'firstName' => 'a', 'lastName' => 'b',
        ], ['HTTP_X_CLIENT' => 'mobile']);
        self::assertResponseStatusCodeSame(201);
        $tokens = $this->response();
        $bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token']];

        // Same device: accepted.
        $this->signedRequest($device, 'GET', '/api/devices', null, $bearer);
        self::assertResponseIsSuccessful();

        // Copied to another device: refused.
        $this->signedRequest($this->newKey(), 'GET', '/api/devices', null, $bearer);
        self::assertResponseStatusCodeSame(401);

        // Used without any device signature (curl, Postman...): refused.
        $this->signedRequest(null, 'GET', '/api/devices', null, $bearer);
        self::assertResponseStatusCodeSame(401);

        // The refresh token is bound the same way.
        $this->signedRequest($this->newKey(), 'POST', '/api/mobile/auth/refresh', ['refresh_token' => $tokens['refresh_token']], ['HTTP_X_CLIENT' => 'mobile']);
        self::assertResponseStatusCodeSame(401);
        $this->signedRequest($device, 'POST', '/api/mobile/auth/refresh', ['refresh_token' => $tokens['refresh_token']], ['HTTP_X_CLIENT' => 'mobile']);
        self::assertResponseIsSuccessful();
    }

    public function testUnsignedClientCannotSignIn(): void
    {
        $this->signedRequest(null, 'POST', '/api/mobile/auth/register', [
            'email' => 'unsigned-login@test.com', 'password' => 'Passw0rd!x', 'firstName' => 'a', 'lastName' => 'b',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('device_proof_required', $this->response()['message']);
    }

    public function testAnonymousCannotUseDeviceEndpoints(): void
    {
        $this->signedRequest(null, 'GET', '/api/devices');
        self::assertResponseStatusCodeSame(401);

        $this->signedRequest(null, 'POST', '/api/devices/approval-requests/BT-x/approve');
        self::assertResponseStatusCodeSame(401);
    }

    public function testUnsignedPaymentFromSignedInCustomerIsRefused(): void
    {
        $user = $this->createUser('unsigned@test.com');
        $this->createBasket($user, 'B-unsigned');
        $this->client->loginUser($user);

        $this->signedRequest(null, 'POST', '/api/paystack/initialize-payment', ['basketUid' => 'B-unsigned', 'paymentMethod' => 'card']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('device_proof_required', $this->response()['message']);
    }

    public function testBlockedPaymentApprovedFromTrustedDevice(): void
    {
        $user = $this->createUser('owner@test.com');
        $this->createBasket($user, 'B-owner');
        $trustedKey = $this->newKey();
        $this->createDevice($user, $trustedKey, TrustedDeviceStatusEnum::TRUSTED);
        $newKey = $this->newKey();
        $this->client->loginUser($user);

        // 1. Payment from the new device is blocked and recorded, with a push notification.
        $this->signedRequest($newKey, 'POST', '/api/paystack/initialize-payment', ['basketUid' => 'B-owner', 'paymentMethod' => 'card']);
        self::assertResponseStatusCodeSame(403);
        $blocked = $this->response();
        self::assertSame('device_not_trusted', $blocked['message']);
        self::assertFalse($blocked['canVerifyByEmail']);
        $uid = $blocked['blockedTransactionUid'];

        $this->em->clear();
        self::assertNotNull($this->em->getRepository(BlockedTransaction::class)->findOneBy(['uid' => $uid]));
        $notification = $this->em->getRepository(Notification::class)->findOneBy(['subjectUid' => $uid]);
        self::assertNotNull($notification);
        self::assertSame(Notification::PUSH_PENDING, $notification->getPushStatus());

        // 2. The untrusted device cannot list or approve its own request.
        $this->signedRequest($newKey, 'GET', '/api/devices/approval-requests');
        self::assertSame([], $this->response()['requests']);
        $this->signedRequest($newKey, 'POST', "/api/devices/approval-requests/$uid/approve");
        self::assertResponseStatusCodeSame(403);

        // 3. A JWT alone (no device signature) cannot approve either.
        $this->signedRequest(null, 'POST', "/api/devices/approval-requests/$uid/approve");
        self::assertResponseStatusCodeSame(403);

        // 4. The trusted device sees it and approves it.
        $this->signedRequest($trustedKey, 'GET', '/api/devices/approval-requests');
        self::assertSame($uid, $this->response()['requests'][0]['uid']);
        $this->signedRequest($trustedKey, 'POST', "/api/devices/approval-requests/$uid/approve");
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $device = $this->em->getRepository(TrustedDevice::class)->findOneBy(['keyId' => $newKey['keyId']]);
        self::assertTrue($device->isTrusted());
    }

    public function testDeniedDeviceIsRevokedAndStaysBlocked(): void
    {
        $user = $this->createUser('deny@test.com');
        $this->createBasket($user, 'B-deny');
        $trustedKey = $this->newKey();
        $this->createDevice($user, $trustedKey, TrustedDeviceStatusEnum::TRUSTED);
        $intruderKey = $this->newKey();
        $this->client->loginUser($user);

        $this->signedRequest($intruderKey, 'POST', '/api/paystack/initialize-payment', ['basketUid' => 'B-deny', 'paymentMethod' => 'card']);
        $uid = $this->response()['blockedTransactionUid'];

        $this->signedRequest($trustedKey, 'POST', "/api/devices/approval-requests/$uid/deny");
        self::assertResponseIsSuccessful();

        $this->signedRequest($intruderKey, 'POST', '/api/paystack/initialize-payment', ['basketUid' => 'B-deny', 'paymentMethod' => 'card']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('device_revoked', $this->response()['message']);
    }

    public function testReplayedSignatureIsRefused(): void
    {
        $user = $this->createUser('replay@test.com');
        $key = $this->newKey();
        $this->createDevice($user, $key, TrustedDeviceStatusEnum::TRUSTED);
        $this->client->loginUser($user);

        $server = $this->signatureHeaders($key, 'GET', '/api/devices/approval-requests', '');
        $this->client->request('GET', '/api/devices/approval-requests', [], [], $server);
        self::assertTrue($this->response()['trusted']);

        $this->client->request('GET', '/api/devices/approval-requests', [], [], $server);
        self::assertFalse($this->response()['trusted']);
    }

    public function testAccountWithoutTrustedDeviceIsOfferedEmailVerification(): void
    {
        $user = $this->createUser('legacy@test.com');
        $this->createBasket($user, 'B-legacy');
        $this->client->loginUser($user);

        $this->signedRequest($this->newKey(), 'POST', '/api/paystack/initialize-payment', ['basketUid' => 'B-legacy', 'paymentMethod' => 'card']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('device_bootstrap_required', $this->response()['message']);
        self::assertTrue($this->response()['canVerifyByEmail']);
    }

    public function testDeviceInWaitingPeriodCannotPayUntilItEnds(): void
    {
        $user = $this->createUser('waiting@test.com');
        $this->createBasket($user, 'B-waiting');
        $key = $this->newKey();
        $device = $this->createDevice($user, $key, TrustedDeviceStatusEnum::PENDING);
        $device->scheduleTrust(new \DateTimeImmutable('+48 hours'), 'email_verification');
        $this->em->flush();
        $this->client->loginUser($user);

        $this->signedRequest($key, 'POST', '/api/paystack/initialize-payment', ['basketUid' => 'B-waiting', 'paymentMethod' => 'card']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('device_trust_pending', $this->response()['message']);

        // Waiting period over: the device is promoted on its next request.
        $this->em->getRepository(TrustedDevice::class)->find($device->getId())->setTrustScheduledAt(new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        $this->signedRequest($key, 'GET', '/api/devices/approval-requests');
        self::assertTrue($this->response()['trusted']);
    }

    public function testEmailCodeDoesNotTrustADeviceForPayments(): void
    {
        $user = $this->createUser('email-code@test.com');
        $trustedKey = $this->newKey();
        $this->createDevice($user, $trustedKey, TrustedDeviceStatusEnum::TRUSTED);
        $this->em->flush();
        $newKey = $this->newKey();

        // Simulates a confirmed 2FA code on a new device.
        $request = \Symfony\Component\HttpFoundation\Request::create('/api/2fa/verify', 'POST', [], [], [], $this->signatureHeaders($newKey, 'POST', '/api/2fa/verify', ''));
        $service = static::getContainer()->get(\App\Service\TrustedDeviceService::class);
        $device = $service->trustAfterSecondFactor($user, $request);

        self::assertNotNull($device);
        self::assertFalse($device->isTrusted());
        self::assertTrue($device->isTrustedForLogin());
        self::assertFalse($device->hasTrustScheduled()); // a trusted device exists: it must approve
    }

    public function testCustomerCannotUseSupportRecovery(): void
    {
        $customer = $this->createUser('not-admin@test.com');
        $this->client->loginUser($customer);

        $this->signedRequest(null, 'GET', '/api/admin/customers/' . $customer->getId() . '/devices');
        self::assertResponseStatusCodeSame(403);
        $this->signedRequest(null, 'POST', '/api/admin/customers/' . $customer->getId() . '/devices/recovery', ['deviceId' => 1, 'phoneVerified' => true, 'idVerified' => true]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSupportRecoveryNeedsTwoStrongChecksAndTrustsTheDeviceAtOnce(): void
    {
        $customer = $this->createUser('recover-me@test.com');
        $card = (new PaymentMethod())->setCustomer($customer)->setMethodType('card')->setCardLast4('4242');
        $this->em->persist($card);
        $device = $this->createDevice($customer, $this->newKey(), TrustedDeviceStatusEnum::PENDING);
        $admin = $this->createUser('support@test.com')->setRoles(['ROLE_ADMIN']);
        $this->em->flush();
        $this->client->loginUser($admin);
        $url = '/api/admin/customers/' . $customer->getId() . '/devices/recovery';

        // Wrong card + last order (which does not count): refused.
        $this->signedRequest(null, 'POST', $url, ['deviceId' => $device->getId(), 'cardLast4' => '1111', 'lastOrderVerified' => true, 'phoneVerified' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('not_enough_checks', $this->response()['message']);

        // Right card + phone: the device is trusted right away (no waiting period).
        $this->signedRequest(null, 'POST', $url, ['deviceId' => $device->getId(), 'cardLast4' => '4242', 'phoneVerified' => true, 'note' => 'Called back on file number']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('device_recovery_trusted', $this->response()['message']);
        self::assertSame('completed', $this->response()['recovery']['status']);

        $this->em->clear();
        $reloaded = $this->em->getRepository(TrustedDevice::class)->find($device->getId());
        self::assertTrue($reloaded->isTrusted());
        self::assertFalse($reloaded->hasTrustScheduled());
        $recovery = $this->em->getRepository(DeviceRecovery::class)->findOneBy(['device' => $reloaded]);
        self::assertNotNull($recovery);
        self::assertSame(DeviceRecoveryStatusEnum::COMPLETED, $recovery->getStatus());
        self::assertNotNull($this->em->getRepository(Notification::class)->findOneBy(['subjectUid' => (string) $device->getId()]));

        // A second recovery of the same device is refused: it is already trusted.
        $this->signedRequest(null, 'POST', $url, ['deviceId' => $device->getId(), 'cardLast4' => '4242', 'phoneVerified' => true]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('device_already_trusted', $this->response()['message']);
    }

    public function testASupportRecoveryStillWaitingIsTrustedAtOnce(): void
    {
        // Scheduled with the old 48-hour wait, before recoveries became instant.
        $customer = $this->createUser('old-recovery@test.com');
        $device = $this->createDevice($customer, $this->newKey(), TrustedDeviceStatusEnum::PENDING);
        $device->scheduleTrust(new \DateTimeImmutable('+40 hours'), DeviceTrustScheduler::REASON_SUPPORT);
        $this->em->flush();

        self::assertTrue(static::getContainer()->get(DeviceTrustScheduler::class)->promoteIfDue($device));
        self::assertTrue($device->isTrusted());
    }

    public function testAnEmailConfirmedDeviceStillWaits(): void
    {
        $customer = $this->createUser('email-wait@test.com');
        $device = $this->createDevice($customer, $this->newKey(), TrustedDeviceStatusEnum::PENDING);
        $device->scheduleTrust(new \DateTimeImmutable('+40 hours'), DeviceTrustScheduler::REASON_EMAIL);
        $this->em->flush();

        self::assertFalse(static::getContainer()->get(DeviceTrustScheduler::class)->promoteIfDue($device));
        self::assertFalse($device->isTrusted());
    }

    public function testRecoveryPinCanOnlyBeSetFromATrustedDevice(): void
    {
        $user = $this->createUser('pin-owner@test.com');
        $trusted = $this->newKey();
        $this->createDevice($user, $trusted, TrustedDeviceStatusEnum::TRUSTED);
        $pending = $this->newKey();
        $this->createDevice($user, $pending, TrustedDeviceStatusEnum::PENDING);
        $this->client->loginUser($user);

        $this->signedRequest($pending, 'POST', '/api/account/recovery-pin', ['pin' => '583920']);
        self::assertResponseStatusCodeSame(403);

        $this->signedRequest($trusted, 'POST', '/api/account/recovery-pin', ['pin' => '123456']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('recovery_pin_too_weak', $this->response()['message']);

        $this->signedRequest($trusted, 'POST', '/api/account/recovery-pin', ['pin' => '583920']);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $reloaded = $this->em->getRepository(User::class)->find($user->getId());
        self::assertTrue($reloaded->isRecoveryPinSet());
        self::assertNotSame('583920', $reloaded->getRecoveryPinHash());
    }

    public function testSupportPinCheckLocksAfterThreeWrongAnswers(): void
    {
        $customer = $this->createUser('pin-locked@test.com');
        $customer->setRecoveryPinHash(password_hash('583920', PASSWORD_DEFAULT));
        $admin = $this->createUser('support-pin@test.com')->setRoles(['ROLE_ADMIN']);
        $this->em->flush();
        $this->client->loginUser($admin);
        $url = '/api/admin/customers/' . $customer->getId() . '/devices/check-pin';

        $this->signedRequest(null, 'POST', $url, ['pin' => '583920']);
        self::assertTrue($this->response()['match']);

        foreach (['111112', '222223', '333334'] as $wrong) {
            $this->signedRequest(null, 'POST', $url, ['pin' => $wrong]);
            self::assertFalse($this->response()['match']);
        }

        // Locked, even with the right PIN.
        $this->signedRequest(null, 'POST', $url, ['pin' => '583920']);
        self::assertResponseStatusCodeSame(429);
    }

    public function testRecoveryPinCountsAsAStrongCheck(): void
    {
        $customer = $this->createUser('pin-recover@test.com');
        $customer->setRecoveryPinHash(password_hash('583920', PASSWORD_DEFAULT));
        $device = $this->createDevice($customer, $this->newKey(), TrustedDeviceStatusEnum::PENDING);
        $admin = $this->createUser('support-pin2@test.com')->setRoles(['ROLE_ADMIN']);
        $this->em->flush();
        $this->client->loginUser($admin);

        $this->signedRequest(null, 'POST', '/api/admin/customers/' . $customer->getId() . '/devices/recovery', [
            'deviceId' => $device->getId(), 'recoveryPin' => '583920', 'idVerified' => true,
        ]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testBlockLinkNeedsOnlyTheEmailedTokenAndBlocksTheDevice(): void
    {
        $user = $this->createUser('block-link@test.com');
        $intruderKey = $this->newKey();
        $intruder = $this->createDevice($user, $intruderKey, TrustedDeviceStatusEnum::PENDING);
        $intruder->setBlockToken(hash('sha256', 'the-emailed-token'), new \DateTimeImmutable('+1 hour'));
        $this->em->flush();
        $this->client->loginUser($user);

        // Wrong token: refused.
        $this->signedRequest(null, 'POST', '/api/devices/block-by-link', ['token' => 'guess']);
        self::assertResponseStatusCodeSame(404);

        // No trusted device, not even a device signature: signed in and the emailed token is
        // enough on its own to block the device.
        $this->signedRequest(null, 'POST', '/api/devices/block-by-link', ['token' => 'the-emailed-token']);
        self::assertResponseIsSuccessful();

        // Single-use: the same token cannot be replayed.
        $this->signedRequest(null, 'POST', '/api/devices/block-by-link', ['token' => 'the-emailed-token']);
        self::assertResponseStatusCodeSame(404);

        $this->em->clear();
        self::assertSame(TrustedDeviceStatusEnum::REVOKED, $this->em->getRepository(TrustedDevice::class)->find($intruder->getId())->getStatus());
    }

    public function testBlockedDeviceLosesItsAccessTokenImmediately(): void
    {
        $device = $this->newKey();
        $this->signedRequest($device, 'POST', '/api/mobile/auth/register', [
            'email' => 'blocked-session@test.com', 'password' => 'Passw0rd!x', 'firstName' => 'a', 'lastName' => 'b',
        ], ['HTTP_X_CLIENT' => 'mobile']);
        $tokens = $this->response();
        $bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token']];

        $row = $this->em->getRepository(TrustedDevice::class)->findOneBy(['keyId' => $device['keyId']]);
        static::getContainer()->get(\App\Service\TrustedDeviceService::class)->revoke($row);

        $this->signedRequest($device, 'GET', '/api/devices', null, $bearer);
        self::assertResponseStatusCodeSame(401);
        $this->signedRequest($device, 'POST', '/api/mobile/auth/refresh', ['refresh_token' => $tokens['refresh_token']], ['HTTP_X_CLIENT' => 'mobile']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testCardDetailsAreOnlyShownToTrustedDevices(): void
    {
        $user = $this->createUser('card-details@test.com');
        $card = (new PaymentMethod())->setCustomer($user)->setMethodType('card')->setCardLast4('4242')->setCardBrand('visa');
        $this->em->persist($card);
        $trusted = $this->newKey();
        $this->createDevice($user, $trusted, TrustedDeviceStatusEnum::TRUSTED);
        $pending = $this->newKey();
        $this->createDevice($user, $pending, TrustedDeviceStatusEnum::PENDING);
        $this->client->loginUser($user);

        $this->signedRequest($pending, 'GET', '/api/payment-methods', null, ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('visa', $body);
        self::assertStringNotContainsString('4242', $body);

        $this->signedRequest($trusted, 'GET', '/api/payment-methods', null, ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('4242', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return array{key: OpenSSLAsymmetricKey, spki: string, keyId: string}
     */
    private function newKey(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $pem = openssl_pkey_get_details($key)['key'];
        $der = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pem));

        return ['key' => $key, 'spki' => base64_encode($der), 'keyId' => V::keyIdFromSpkiDer($der)];
    }

    /**
     * @param array{key: OpenSSLAsymmetricKey, spki: string, keyId: string} $key
     *
     * @return array<string, string>
     */
    private function signatureHeaders(array $key, string $method, string $path, string $body): array
    {
        $timestamp = (string) time();
        $nonce = V::base64UrlEncode(random_bytes(16));
        openssl_sign(V::canonicalString($method, $path, $timestamp, $nonce, $body), $signature, $key['key'], OPENSSL_ALGO_SHA256);

        return [
            'HTTP_X_DEVICE_KEY_ID' => $key['keyId'],
            'HTTP_X_DEVICE_PUBLIC_KEY' => $key['spki'],
            'HTTP_X_DEVICE_TIMESTAMP' => $timestamp,
            'HTTP_X_DEVICE_NONCE' => $nonce,
            'HTTP_X_DEVICE_SIGNATURE' => V::base64UrlEncode($signature),
            'HTTP_X_DEVICE_TYPE' => 'web',
        ];
    }

    /**
     * @param array{key: OpenSSLAsymmetricKey, spki: string, keyId: string}|null $key
     * @param array<string, mixed>|null                                           $body
     * @param array<string, string>                                               $extraServer
     */
    private function signedRequest(?array $key, string $method, string $path, ?array $body = null, array $extraServer = []): void
    {
        $content = null === $body ? '' : (string) json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + $extraServer;
        if (null !== $key) {
            $server += $this->signatureHeaders($key, $method, $path, $content);
        }

        $this->client->request($method, $path, [], [], $server, $content);
    }

    /**
     * @return array<string, mixed>
     */
    private function response(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function createUser(string $email): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('a')->setLastName('b');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createBasket(User $user, string $uid): void
    {
        $basket = (new Basket())->setUid($uid);
        $basket->setUser($user);
        $this->em->persist($basket);
        $this->em->flush();
    }

    /**
     * @param array{key: OpenSSLAsymmetricKey, spki: string, keyId: string} $key
     */
    private function createDevice(User $user, array $key, TrustedDeviceStatusEnum $status): TrustedDevice
    {
        $device = (new TrustedDevice())
            ->setUser($user)
            ->setKeyId($key['keyId'])
            ->setPublicKey(V::spkiDerToPem((string) base64_decode($key['spki'])))
            ->setStatus($status);
        if (TrustedDeviceStatusEnum::TRUSTED === $status) {
            $device->markTrusted();
        }
        $this->em->persist($device);
        $this->em->flush();

        return $device;
    }
}

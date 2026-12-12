<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\TrustedDeviceStatusEnum;
use App\Repository\TrustedDeviceRepository;
use App\Security\Device\DeviceProof;
use App\Security\Device\DeviceSignatureVerifier;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;

use function is_array;
use function is_string;

/**
 * Devices bound to an account.
 *
 * Legacy behaviour (fingerprint visitorId, used by the 2FA "known device" check) is kept so
 * older clients keep working. On top of it, devices that hold an ECDSA key are recognised
 * from the signature on their requests (see DeviceSignatureVerifier for the protocol):
 *  - registering an account trusts the device it was created on;
 *  - signing in from an unknown device records it as PENDING (or TRUSTED once the 2FA code
 *    is confirmed, or when it is a browser that was already trusted by fingerprint);
 *  - only TRUSTED devices can pay and approve other devices (DeviceApprovalService).
 */
class TrustedDeviceService
{
    private const PROOF_ATTRIBUTE = '_device_proof';
    private const MAX_CLOCK_SKEW_SECONDS = 300;
    private const NONCE_TTL_SECONDS = 900;

    public function __construct(
        private EntityManagerInterface $entityManagerInterface,
        private TrustedDeviceRepository $trustedDeviceRepository,
        private CacheItemPoolInterface $nonceCache,
        private DeviceTrustScheduler $trustScheduler,
        private bool $enforced = true,
    ) {
    }

    /**
     * DEVICE_BINDING_ENFORCED: when true, sessions (access and refresh tokens) and payments
     * of signed-in users only work from the device key they are bound to, and unsigned
     * clients cannot get or use a session at all.
     */
    public function isBindingEnforced(): bool
    {
        return $this->enforced;
    }

    // ------------------------------------------------------------------
    // Legacy fingerprint API (unchanged behaviour)
    // ------------------------------------------------------------------

    public function createTrustedDeviceEntry(array $data, ?User $user): TrustedDevice
    {
        $trustedDevice = new TrustedDevice();
        $trustedDevice->setVisitorId(isset($data['visitorId']) && is_string($data['visitorId']) ? self::hashVisitorId($data['visitorId']) : null);
        $this->applyFingerprint($trustedDevice, $data);
        $trustedDevice->setUser($user);
        // An emailed code only proves access to the inbox: the device may sign in without a
        // new code, but it is not trusted for payments (it holds no key anyway).
        $trustedDevice->setStatus(TrustedDeviceStatusEnum::PENDING);
        $trustedDevice->markLoginVerified();

        $this->entityManagerInterface->persist($trustedDevice);
        $this->entityManagerInterface->flush();

        return $trustedDevice;
    }

    public function findTrustedDeviceByVisitorId(string $visitorId): ?TrustedDevice
    {
        $hashedVisitorId = self::hashVisitorId($visitorId);

        return $this->trustedDeviceRepository->findOneBy(['visitorId' => $hashedVisitorId]);
    }

    public function isDeviceTrusted(string $visitorId, ?User $user): bool
    {
        if ('' === $visitorId || null === $user) {
            return false;
        }

        $trustedDevice = $this->trustedDeviceRepository->findOneBy([
            'visitorId' => self::hashVisitorId($visitorId),
            'user' => $user,
        ]);

        return null !== $trustedDevice && $trustedDevice->isTrustedForLogin();
    }

    public function removeTrustedDevice(TrustedDevice $trustedDevice): void
    {
        $this->entityManagerInterface->remove($trustedDevice);
        $this->entityManagerInterface->flush();
    }

    public static function hashVisitorId($visitorId): string
    {
        return hash('sha256', (string) $visitorId);
    }

    // ------------------------------------------------------------------
    // Cryptographic device proof
    // ------------------------------------------------------------------

    /**
     * Checks the X-Device-* headers of the request once (the result is kept on the request,
     * so a second call does not count the nonce as replayed).
     */
    public function readProof(Request $request): DeviceProof
    {
        $cached = $request->attributes->get(self::PROOF_ATTRIBUTE);
        if ($cached instanceof DeviceProof) {
            return $cached;
        }

        $proof = $this->computeProof($request);
        $request->attributes->set(self::PROOF_ATTRIBUTE, $proof);

        return $proof;
    }

    /**
     * The device row of this user that the request is signed by, or null.
     */
    public function findDeviceForRequest(User $user, Request $request): ?TrustedDevice
    {
        $proof = $this->readProof($request);
        if (!$proof->valid || null === $proof->keyId) {
            return null;
        }

        $device = $this->trustedDeviceRepository->findOneByUserAndKeyId($user, $proof->keyId);
        if (null !== $device) {
            $this->trustScheduler->promoteIfDue($device);
        }

        return $device;
    }

    /**
     * Finds the signing device for this user, or records it. A browser that was already
     * trusted by fingerprint gets its key attached and stays trusted; any other new device
     * is created with $statusIfNew. Returns null when the request carries no valid proof.
     *
     * @param array<string, mixed> $fingerprint
     */
    public function resolveDevice(
        User $user,
        Request $request,
        array $fingerprint = [],
        TrustedDeviceStatusEnum $statusIfNew = TrustedDeviceStatusEnum::PENDING,
    ): ?TrustedDevice {
        $proof = $this->readProof($request);
        if (!$proof->valid || null === $proof->keyId || null === $proof->publicKeyPem) {
            return null;
        }

        $device = $this->trustedDeviceRepository->findOneByUserAndKeyId($user, $proof->keyId);
        if (null !== $device) {
            $this->trustScheduler->promoteIfDue($device);
        }

        $alertNewDevice = false;
        if (null === $device) {
            $visitorId = is_string($fingerprint['visitorId'] ?? null) ? $fingerprint['visitorId'] : '';
            $legacy = '' !== $visitorId
                ? $this->trustedDeviceRepository->findLegacyTrusted($user, self::hashVisitorId($visitorId))
                : null;

            if (null !== $legacy) {
                // Same browser, already trusted by fingerprint before device keys existed (rows
                // created since only get login trust): bind the key to it.
                $device = $legacy;
            } else {
                $device = (new TrustedDevice())->setUser($user);
                if ('' !== $visitorId) {
                    $device->setVisitorId(self::hashVisitorId($visitorId));
                }
                TrustedDeviceStatusEnum::TRUSTED === $statusIfNew ? $device->markTrusted() : $device->setStatus($statusIfNew);
                $this->entityManagerInterface->persist($device);
                // An existing account showed up on a device it never used: alert by email.
                $alertNewDevice = TrustedDeviceStatusEnum::PENDING === $statusIfNew;
            }

            $device->setKeyId($proof->keyId)->setPublicKey($proof->publicKeyPem);
        }

        $this->applyFingerprint($device, $fingerprint);
        $device->setDeviceType($proof->clientInfo['deviceType'] ?? $device->getDeviceType());
        $device->setName($proof->clientInfo['name'] ?? $device->getName());
        $device->setLastSeenAt(new DateTimeImmutable());
        $device->setLastIp($request->getClientIp());

        $this->entityManagerInterface->flush();

        if ($alertNewDevice) {
            $this->trustScheduler->alertNewDevice($device);
        }

        return $device;
    }

    /**
     * Registration: the device the account is created on is trusted.
     *
     * @param array<string, mixed> $fingerprint
     */
    public function enrollOnRegistration(User $user, Request $request, array $fingerprint = []): ?TrustedDevice
    {
        $device = $this->resolveDevice($user, $request, $fingerprint, TrustedDeviceStatusEnum::TRUSTED);

        if (null === $device && is_string($fingerprint['visitorId'] ?? null) && '' !== $fingerprint['visitorId']) {
            // Client without a device key yet: keep the old fingerprint trust.
            return $this->createTrustedDeviceEntry($fingerprint, $user);
        }

        return $device;
    }

    /**
     * Login: records the device and tells whether it is trusted, which decides if a 2FA code
     * is needed (for users with 2FA on). Falls back to the fingerprint for clients that do
     * not sign yet.
     *
     * @param array<string, mixed> $fingerprint
     */
    public function isTrustedForLogin(User $user, Request $request, array $fingerprint = []): bool
    {
        $device = $this->resolveDevice($user, $request, $fingerprint);
        if (null !== $device) {
            return $device->isTrustedForLogin();
        }

        return $this->isDeviceTrusted(is_string($fingerprint['visitorId'] ?? null) ? $fingerprint['visitorId'] : '', $user);
    }

    /**
     * A second factor (emailed code) was confirmed on this device. That proves access to the
     * email inbox, which could be hijacked, so it only lets the device sign in: payments stay
     * blocked until a trusted device approves it. If the account has no trusted device that
     * could ever approve it, the emailed code is the only verification available, so the
     * device is trusted right away instead of waiting.
     *
     * @param array<string, mixed> $fingerprint
     */
    public function trustAfterSecondFactor(User $user, Request $request, array $fingerprint = []): ?TrustedDevice
    {
        $device = $this->resolveDevice($user, $request, $fingerprint);

        if (null !== $device) {
            if (!$device->isTrusted() && TrustedDeviceStatusEnum::REVOKED !== $device->getStatus()) {
                $device->markLoginVerified();

                $justTrusted = !$this->hasTrustedKeyBoundDevice($user);
                if ($justTrusted) {
                    $device->markTrusted();
                }

                $this->entityManagerInterface->flush();

                if ($justTrusted) {
                    $this->trustScheduler->alertDeviceTrusted($device);
                }
            }

            return $device;
        }

        $visitorId = is_string($fingerprint['visitorId'] ?? null) ? $fingerprint['visitorId'] : '';
        if ('' !== $visitorId && !$this->isDeviceTrusted($visitorId, $user)) {
            return $this->createTrustedDeviceEntry($fingerprint, $user);
        }

        return null;
    }

    public function hasTrustedKeyBoundDevice(User $user): bool
    {
        return $this->trustedDeviceRepository->hasTrustedKeyBoundDevice($user);
    }

    public function trust(TrustedDevice $device): void
    {
        $device->markTrusted();
        $this->entityManagerInterface->flush();
    }

    public function revoke(TrustedDevice $device): void
    {
        $device->markRevoked();
        $this->revokeSessions($device);
        $this->entityManagerInterface->flush();
    }

    /**
     * Ends every session of a device right away: deletes its refresh tokens. Its access token
     * is refused from the next request on, because JwtDeviceBindingListener rejects tokens of
     * revoked devices.
     */
    public function revokeSessions(TrustedDevice $device): void
    {
        $keyId = $device->getKeyId();
        $email = $device->getUser()?->getEmail();
        if (null === $keyId || null === $email) {
            return;
        }

        $this->entityManagerInterface->createQuery(
            'DELETE FROM App\Entity\RefreshToken r WHERE r.deviceKeyId = :key AND r.username = :email'
        )
            ->setParameter('key', $keyId)
            ->setParameter('email', $email)
            ->execute();
    }

    public function isDeviceKeyRevokedFor(string $keyId, string $email): bool
    {
        return $this->trustedDeviceRepository->isRevokedForEmail($keyId, $email);
    }

    /**
     * Whether the device signing in has been banned (revoked) for this account. Checked
     * before issuing a 2FA prompt or a token: a banned device must be refused outright, not
     * sent through the "new device" flow, since an emailed code would otherwise let it back in.
     */
    public function isBannedDeviceFor(Request $request, string $email): bool
    {
        $proof = $this->readProof($request);

        return $proof->valid && null !== $proof->keyId && $this->isDeviceKeyRevokedFor($proof->keyId, $email);
    }

    /**
     * @return list<TrustedDevice>
     */
    public function listForUser(User $user): array
    {
        return $this->trustedDeviceRepository->findForUser($user);
    }

    private function computeProof(Request $request): DeviceProof
    {
        $headers = $request->headers;
        $keyId = (string) $headers->get('X-Device-Key-Id', '');
        $signature = (string) $headers->get('X-Device-Signature', '');
        $timestamp = (string) $headers->get('X-Device-Timestamp', '');
        $nonce = (string) $headers->get('X-Device-Nonce', '');
        $publicKeyHeader = (string) $headers->get('X-Device-Public-Key', '');

        if ('' === $keyId && '' === $signature) {
            return DeviceProof::absent();
        }

        if ('' === $keyId || '' === $signature || '' === $timestamp || '' === $nonce || \strlen($keyId) > 64) {
            return DeviceProof::invalid('device_proof_incomplete');
        }

        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            return DeviceProof::invalid('device_proof_expired', $keyId);
        }

        if (!DeviceSignatureVerifier::isValidNonce($nonce)) {
            return DeviceProof::invalid('device_proof_incomplete', $keyId);
        }

        if ('' !== $publicKeyHeader) {
            $der = DeviceSignatureVerifier::decodeP256PublicKey($publicKeyHeader);
            if (null === $der) {
                return DeviceProof::invalid('device_key_unsupported', $keyId);
            }
            if (!hash_equals(DeviceSignatureVerifier::keyIdFromSpkiDer($der), $keyId)) {
                return DeviceProof::invalid('device_key_mismatch', $keyId);
            }
            $publicKeyPem = DeviceSignatureVerifier::spkiDerToPem($der);
        } else {
            $publicKeyPem = $this->trustedDeviceRepository->findAnyByKeyId($keyId)?->getPublicKey();
            if (null === $publicKeyPem) {
                return DeviceProof::invalid('device_key_unknown', $keyId);
            }
        }

        $canonical = DeviceSignatureVerifier::canonicalString(
            $request->getMethod(),
            $request->getBaseUrl() . $request->getPathInfo(),
            $timestamp,
            $nonce,
            (string) $request->getContent(),
        );

        if (!DeviceSignatureVerifier::verify($publicKeyPem, $canonical, $signature)) {
            return DeviceProof::invalid('device_signature_invalid', $keyId);
        }

        // Only a correctly signed request burns its nonce, so garbage cannot block real ones.
        $nonceItem = $this->nonceCache->getItem('device_nonce_' . hash('sha256', $keyId . '|' . $nonce));
        if ($nonceItem->isHit()) {
            return DeviceProof::invalid('device_proof_replayed', $keyId);
        }
        $nonceItem->set(1);
        $nonceItem->expiresAfter(self::NONCE_TTL_SECONDS);
        $this->nonceCache->save($nonceItem);

        $deviceType = strtolower((string) $headers->get('X-Device-Type', ''));

        return DeviceProof::valid($keyId, $publicKeyPem, [
            'deviceType' => \in_array($deviceType, ['web', 'mobile'], true) ? $deviceType : null,
            'name' => self::cleanLabel($headers->get('X-Device-Name')),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyFingerprint(TrustedDevice $device, array $data): void
    {
        foreach (['language' => 'setLanguage', 'platform' => 'setPlatform', 'timeZone' => 'setTimeZone', 'userAgent' => 'setUserAgent'] as $field => $setter) {
            $value = $data[$field] ?? null;
            if (is_string($value) && '' !== $value) {
                $device->{$setter}(mb_substr($value, 0, 255));
            }
        }
    }

    private static function cleanLabel(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        // Header values are ASCII; the client percent-encodes the label.
        $value = trim(strip_tags(rawurldecode($value)));

        return '' === $value ? null : mb_substr($value, 0, 120);
    }

    /**
     * @param mixed $fingerprint
     *
     * @return array<string, mixed>
     */
    public static function fingerprintFrom(mixed $fingerprint): array
    {
        return is_array($fingerprint) ? $fingerprint : [];
    }
}

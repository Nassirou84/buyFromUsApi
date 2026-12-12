<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use App\Enumeration\TrustedDeviceStatusEnum;
use App\Repository\TrustedDeviceRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A device (browser or mobile app install) bound to a user.
 *
 * Two generations live in this table:
 *  - legacy rows, identified only by a hashed FingerprintJS `visitorId` (no key), created by
 *    the 2FA flow before device keys existed. They still count for the 2FA "known device"
 *    check, and are upgraded in place the first time the same browser signs in with a key.
 *  - key-bound rows: the device holds an ECDSA P-256 private key that never leaves it; we
 *    store its public key and identify it by `keyId` (base64url SHA-256 of the SPKI DER).
 *    Every sensitive request from it is signed (see DeviceSignatureVerifier), so it can be
 *    recognised anywhere in the app and cannot be impersonated by copying an identifier.
 */
#[ApiResource(
    operations: [
        new Delete(
            security: "is_granted('ROLE_ADMIN') or object.getUser() == user"
        ),
    ],
    denormalizationContext: ['groups' => ['trusted_device:read', 'user:login:read']],
)]
#[ORM\Entity(repositoryClass: TrustedDeviceRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_TRUSTED_DEVICE_USER_KEY', columns: ['user_id', 'key_id'])]
#[ORM\Index(name: 'IDX_TRUSTED_DEVICE_KEY', columns: ['key_id'])]
class TrustedDevice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['trusted_device:read', 'user:login:read', 'blocked_transaction:read'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    /** Hashed FingerprintJS visitor id. Null for devices that only ever enrolled with a key. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $visitorId = null;

    /** base64url(SHA-256(SPKI DER of the public key)). Null on legacy fingerprint-only rows. */
    #[ORM\Column(length: 64, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?string $keyId = null;

    /** PEM-encoded ECDSA P-256 public key. Never serialized. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $publicKey = null;

    #[ORM\Column(length: 16, enumType: TrustedDeviceStatusEnum::class, options: ['default' => 'trusted'])]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private TrustedDeviceStatusEnum $status = TrustedDeviceStatusEnum::TRUSTED;

    /** 'web' or 'mobile', as declared by the client. */
    #[ORM\Column(length: 16, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read', 'blocked_transaction:read'])]
    private ?string $deviceType = null;

    /** Human label shown in device lists ("Chrome on Windows", "iPhone de Aly"). */
    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read', 'blocked_transaction:read'])]
    private ?string $name = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?string $language = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read', 'blocked_transaction:read'])]
    private ?string $platform = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?string $timeZone = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read', 'blocked_transaction:read'])]
    private ?string $userAgent = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $lastIp = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?DateTimeImmutable $trustedAt = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $revokedAt = null;

    /**
     * Set when a second factor (emailed code) was confirmed on this device. It lets the
     * device sign in without a new code, but never lets it pay: an email inbox can be
     * hijacked, so payment trust only comes from a trusted device, or after trustScheduledAt.
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?DateTimeImmutable $loginVerifiedAt = null;

    /**
     * When this PENDING device becomes TRUSTED on its own: the waiting period after an
     * email confirmation (account with no trusted device) or a support recovery. The user's
     * devices and email are alerted, so the real owner can block it before then.
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?DateTimeImmutable $trustScheduledAt = null;

    /** 'email_verification' or 'support_recovery'. */
    #[ORM\Column(length: 32, nullable: true)]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?string $trustScheduledReason = null;

    /**
     * SHA-256 of the single-use "This wasn't me" token emailed in the security alert about
     * this device. Blocks this device when redeemed, signed in as its owner, no trusted
     * device required (see DeviceApprovalService::blockByLink). Never serialized.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $blockTokenHash = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $blockTokenExpiresAt = null;

    #[ORM\Column]
    #[Groups(['trusted_device:read', 'user:login:read'])]
    private ?DateTimeImmutable $createdAt = null;

    #[ORM\ManyToOne(inversedBy: 'trustedDevices')]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $user = null;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getVisitorId(): ?string
    {
        return $this->visitorId;
    }

    public function setVisitorId(?string $visitorId): static
    {
        $this->visitorId = $visitorId;

        return $this;
    }

    public function getKeyId(): ?string
    {
        return $this->keyId;
    }

    public function setKeyId(?string $keyId): static
    {
        $this->keyId = $keyId;

        return $this;
    }

    public function getPublicKey(): ?string
    {
        return $this->publicKey;
    }

    public function setPublicKey(?string $publicKey): static
    {
        $this->publicKey = $publicKey;

        return $this;
    }

    public function isKeyBound(): bool
    {
        return null !== $this->keyId && null !== $this->publicKey;
    }

    public function getStatus(): TrustedDeviceStatusEnum
    {
        return $this->status;
    }

    public function setStatus(TrustedDeviceStatusEnum $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function isTrusted(): bool
    {
        return TrustedDeviceStatusEnum::TRUSTED === $this->status;
    }

    public function markTrusted(): static
    {
        $this->status = TrustedDeviceStatusEnum::TRUSTED;
        $this->trustedAt = new DateTimeImmutable();
        $this->revokedAt = null;
        $this->clearTrustSchedule();

        return $this;
    }

    public function markRevoked(): static
    {
        $this->status = TrustedDeviceStatusEnum::REVOKED;
        $this->revokedAt = new DateTimeImmutable();
        $this->clearTrustSchedule();
        $this->setBlockToken(null, null);

        return $this;
    }

    /** May sign in without a new 2FA code (trusted, or a code was confirmed on it). */
    public function isTrustedForLogin(): bool
    {
        return $this->isTrusted()
            || (TrustedDeviceStatusEnum::PENDING === $this->status && null !== $this->loginVerifiedAt);
    }

    public function markLoginVerified(): static
    {
        $this->loginVerifiedAt ??= new DateTimeImmutable();

        return $this;
    }

    public function getLoginVerifiedAt(): ?DateTimeImmutable
    {
        return $this->loginVerifiedAt;
    }

    public function scheduleTrust(DateTimeImmutable $at, string $reason): static
    {
        $this->status = TrustedDeviceStatusEnum::PENDING;
        $this->revokedAt = null;
        $this->trustScheduledAt = $at;
        $this->trustScheduledReason = $reason;

        return $this;
    }

    public function clearTrustSchedule(): static
    {
        $this->trustScheduledAt = null;
        $this->trustScheduledReason = null;

        return $this;
    }

    public function hasTrustScheduled(): bool
    {
        return TrustedDeviceStatusEnum::PENDING === $this->status && null !== $this->trustScheduledAt;
    }

    public function isTrustDue(?DateTimeImmutable $now = null): bool
    {
        return $this->hasTrustScheduled() && $this->trustScheduledAt <= ($now ?? new DateTimeImmutable());
    }

    public function getTrustScheduledAt(): ?DateTimeImmutable
    {
        return $this->trustScheduledAt;
    }

    public function setTrustScheduledAt(?DateTimeImmutable $at): static
    {
        $this->trustScheduledAt = $at;

        return $this;
    }

    public function getTrustScheduledReason(): ?string
    {
        return $this->trustScheduledReason;
    }

    public function setBlockToken(?string $tokenHash, ?DateTimeImmutable $expiresAt): static
    {
        $this->blockTokenHash = $tokenHash;
        $this->blockTokenExpiresAt = null === $tokenHash ? null : $expiresAt;

        return $this;
    }

    public function getBlockTokenHash(): ?string
    {
        return $this->blockTokenHash;
    }

    public function isBlockTokenValid(?DateTimeImmutable $now = null): bool
    {
        return null !== $this->blockTokenHash
            && null !== $this->blockTokenExpiresAt
            && $this->blockTokenExpiresAt > ($now ?? new DateTimeImmutable());
    }

    public function getDeviceType(): ?string
    {
        return $this->deviceType;
    }

    public function setDeviceType(?string $deviceType): static
    {
        $this->deviceType = $deviceType;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(?string $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function getPlatform(): ?string
    {
        return $this->platform;
    }

    public function setPlatform(?string $platform): static
    {
        $this->platform = $platform;

        return $this;
    }

    public function getTimeZone(): ?string
    {
        return $this->timeZone;
    }

    public function setTimeZone(?string $timeZone): static
    {
        $this->timeZone = $timeZone;

        return $this;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = $userAgent;

        return $this;
    }

    public function getLastIp(): ?string
    {
        return $this->lastIp;
    }

    public function setLastIp(?string $lastIp): static
    {
        $this->lastIp = $lastIp;

        return $this;
    }

    public function getLastSeenAt(): ?DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(?DateTimeImmutable $lastSeenAt): static
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }

    public function getTrustedAt(): ?DateTimeImmutable
    {
        return $this->trustedAt;
    }

    public function getRevokedAt(): ?DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }
}

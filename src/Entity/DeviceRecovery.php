<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enumeration\DeviceRecoveryStatusEnum;
use App\Repository\DeviceRecoveryRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Audit record of a support-assisted recovery: a customer who lost access to all their
 * trusted devices proved their identity to support, who scheduled one of their pending
 * devices to become trusted after the waiting period. Which checks passed, who ran them and
 * when are kept here; the customer's other devices and email were alerted and can block
 * the device (which cancels the recovery) until scheduledFor.
 */
#[ORM\Entity(repositoryClass: DeviceRecoveryRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_DEVICE_RECOVERY_UID', fields: ['uid'])]
#[ORM\Index(name: 'IDX_DEVICE_RECOVERY_DEVICE_STATUS', columns: ['device_id', 'status'])]
class DeviceRecovery
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\Column(length: 40)]
    private string $uid;

    /** The customer being recovered. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    /** The device that will become trusted. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?TrustedDevice $device = null;

    /** The support agent (admin) who ran the checks. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $performedBy = null;

    /**
     * Result of each identity check: cardLast4 (verified by the API against the customer's
     * saved cards), phone, idDocument, lastOrder (confirmed by the agent).
     *
     * @var array<string, bool>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $checks = [];

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(length: 16, enumType: DeviceRecoveryStatusEnum::class)]
    private DeviceRecoveryStatusEnum $status = DeviceRecoveryStatusEnum::SCHEDULED;

    #[ORM\Column]
    private DateTimeImmutable $scheduledFor;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $closedAt = null;

    public function __construct(string $uid, DateTimeImmutable $scheduledFor)
    {
        $this->uid = $uid;
        $this->scheduledFor = $scheduledFor;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUid(): string
    {
        return $this->uid;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getDevice(): ?TrustedDevice
    {
        return $this->device;
    }

    public function setDevice(TrustedDevice $device): static
    {
        $this->device = $device;

        return $this;
    }

    public function getPerformedBy(): ?User
    {
        return $this->performedBy;
    }

    public function setPerformedBy(?User $performedBy): static
    {
        $this->performedBy = $performedBy;

        return $this;
    }

    /**
     * @return array<string, bool>
     */
    public function getChecks(): array
    {
        return $this->checks;
    }

    /**
     * @param array<string, bool> $checks
     */
    public function setChecks(array $checks): static
    {
        $this->checks = $checks;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getStatus(): DeviceRecoveryStatusEnum
    {
        return $this->status;
    }

    public function close(DeviceRecoveryStatusEnum $status): static
    {
        $this->status = $status;
        $this->closedAt = new DateTimeImmutable();

        return $this;
    }

    public function getScheduledFor(): DateTimeImmutable
    {
        return $this->scheduledFor;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getClosedAt(): ?DateTimeImmutable
    {
        return $this->closedAt;
    }
}

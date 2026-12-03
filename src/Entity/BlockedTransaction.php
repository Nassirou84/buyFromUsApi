<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enumeration\BlockedTransactionStatusEnum;
use App\Repository\BlockedTransactionRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A payment attempt that was stopped because it came from a device the account does not
 * trust yet. It is shown on the user's trusted devices (storefront pop-up, and later the
 * mobile app through its Notification), and only a trusted device can approve it, which
 * trusts the requesting device so it can then pay, or deny it, which revokes that device.
 *
 * No order is created for a blocked attempt: the basket is left as it was and the customer
 * simply pays again from the requesting device once it is approved.
 */
#[ORM\Entity(repositoryClass: BlockedTransactionRepository::class)]
#[ORM\Index(name: 'IDX_BLOCKED_TX_USER_STATUS', columns: ['user_id', 'status'])]
#[ORM\UniqueConstraint(name: 'UNIQ_BLOCKED_TX_UID', fields: ['uid'])]
class BlockedTransaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\Column(length: 40)]
    #[Groups(['blocked_transaction:read'])]
    private string $uid;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    /** The untrusted device the payment came from. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups(['blocked_transaction:read'])]
    private ?TrustedDevice $device = null;

    #[ORM\Column(length: 16, enumType: BlockedTransactionStatusEnum::class)]
    #[Groups(['blocked_transaction:read'])]
    private BlockedTransactionStatusEnum $status = BlockedTransactionStatusEnum::PENDING;

    /** Why it was blocked: device_not_trusted, device_bootstrap_required, ... */
    #[ORM\Column(length: 64)]
    #[Groups(['blocked_transaction:read'])]
    private string $reason = 'device_not_trusted';

    #[ORM\Column(length: 64, nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?string $basketUid = null;

    #[ORM\Column]
    #[Groups(['blocked_transaction:read'])]
    private float $amount = 0.0;

    #[ORM\Column(length: 8, nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?string $currency = null;

    /** 'card', 'mobile_money' or 'saved_card'. */
    #[ORM\Column(length: 32, nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?string $paymentMethod = null;

    /**
     * Snapshot of the basket at the time of the attempt, so the approver sees exactly what
     * was being bought even if the basket changes afterwards.
     *
     * @var list<array{productUid: ?string, title: ?string, quantity: int, unitPrice: float}>
     */
    #[ORM\Column(type: Types::JSON)]
    #[Groups(['blocked_transaction:read'])]
    private array $items = [];

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?array $shippingAddress = null;

    #[ORM\Column(length: 45, nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?string $ipAddress = null;

    #[ORM\Column(length: 512, nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?string $userAgent = null;

    #[ORM\Column]
    #[Groups(['blocked_transaction:read'])]
    private DateTimeImmutable $createdAt;

    #[ORM\Column]
    #[Groups(['blocked_transaction:read'])]
    private DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    #[Groups(['blocked_transaction:read'])]
    private ?DateTimeImmutable $decidedAt = null;

    /** The trusted device that approved or denied it. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TrustedDevice $decidedByDevice = null;

    public function __construct(string $uid, DateTimeImmutable $expiresAt)
    {
        $this->uid = $uid;
        $this->createdAt = new DateTimeImmutable();
        $this->expiresAt = $expiresAt;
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

    public function getStatus(): BlockedTransactionStatusEnum
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return BlockedTransactionStatusEnum::PENDING === $this->status;
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        return ($now ?? new DateTimeImmutable()) >= $this->expiresAt;
    }

    public function decide(BlockedTransactionStatusEnum $status, ?TrustedDevice $by): static
    {
        $this->status = $status;
        $this->decidedAt = new DateTimeImmutable();
        $this->decidedByDevice = $by;

        return $this;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function setReason(string $reason): static
    {
        $this->reason = $reason;

        return $this;
    }

    public function getBasketUid(): ?string
    {
        return $this->basketUid;
    }

    public function setBasketUid(?string $basketUid): static
    {
        $this->basketUid = $basketUid;

        return $this;
    }

    public function getAmount(): float
    {
        return $this->amount;
    }

    public function setAmount(float $amount): static
    {
        $this->amount = $amount;

        return $this;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function setCurrency(?string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getPaymentMethod(): ?string
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(?string $paymentMethod): static
    {
        $this->paymentMethod = $paymentMethod;

        return $this;
    }

    /**
     * @return list<array{productUid: ?string, title: ?string, quantity: int, unitPrice: float}>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * @param list<array{productUid: ?string, title: ?string, quantity: int, unitPrice: float}> $items
     */
    public function setItems(array $items): static
    {
        $this->items = $items;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getShippingAddress(): ?array
    {
        return $this->shippingAddress;
    }

    /**
     * @param array<string, mixed>|null $shippingAddress
     */
    public function setShippingAddress(?array $shippingAddress): static
    {
        $this->shippingAddress = $shippingAddress;

        return $this;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function setIpAddress(?string $ipAddress): static
    {
        $this->ipAddress = $ipAddress;

        return $this;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = null === $userAgent ? null : mb_substr($userAgent, 0, 512);

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getDecidedAt(): ?DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getDecidedByDevice(): ?TrustedDevice
    {
        return $this->decidedByDevice;
    }
}

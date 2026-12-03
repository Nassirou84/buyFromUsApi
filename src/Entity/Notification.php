<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enumeration\NotificationTypeEnum;
use App\Repository\NotificationRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A notification for one user: shown in-app and/or pushed to their mobile app.
 *
 * Push delivery is not wired yet: rows are created with pushStatus 'pending' when the
 * 'push' channel is requested, for a future sender (Expo / FCM / APNs) to pick up, mark
 * 'sent' or 'failed', and fill pushedAt / pushError. In-app state is readAt.
 *
 * `subjectType` + `subjectUid` point at what the notification is about (for a device
 * approval request: 'blocked_transaction' + its uid) so a client can open the right screen
 * or call the right action; `data` carries a JSON payload for rendering without a lookup.
 */
#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Index(name: 'IDX_NOTIFICATION_RECIPIENT_READ', columns: ['recipient_id', 'read_at'])]
#[ORM\Index(name: 'IDX_NOTIFICATION_PUSH_STATUS', columns: ['push_status'])]
#[ORM\UniqueConstraint(name: 'UNIQ_NOTIFICATION_UID', fields: ['uid'])]
class Notification
{
    public const CHANNEL_IN_APP = 'in_app';
    public const CHANNEL_PUSH = 'push';
    public const CHANNEL_EMAIL = 'email';

    public const PRIORITY_LOW = 'low';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH = 'high';

    public const PUSH_PENDING = 'pending';
    public const PUSH_SENT = 'sent';
    public const PUSH_FAILED = 'failed';
    public const PUSH_SKIPPED = 'skipped';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\Column(length: 40)]
    #[Groups(['notification:read'])]
    private string $uid;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $recipient = null;

    #[ORM\Column(length: 64, enumType: NotificationTypeEnum::class)]
    #[Groups(['notification:read'])]
    private NotificationTypeEnum $type = NotificationTypeEnum::GENERAL;

    #[ORM\Column(length: 255)]
    #[Groups(['notification:read'])]
    private string $title = '';

    #[ORM\Column(type: Types::TEXT)]
    #[Groups(['notification:read'])]
    private string $body = '';

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    #[Groups(['notification:read'])]
    private array $data = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    #[Groups(['notification:read'])]
    private array $channels = [self::CHANNEL_IN_APP];

    #[ORM\Column(length: 16)]
    #[Groups(['notification:read'])]
    private string $priority = self::PRIORITY_NORMAL;

    /** Deep link / route the client should open ("/user/security", "flot://devices/approve/BT-..."). */
    #[ORM\Column(length: 512, nullable: true)]
    #[Groups(['notification:read'])]
    private ?string $actionUrl = null;

    /** Whether the notification asks the user to do something (approve/deny). */
    #[ORM\Column(options: ['default' => false])]
    #[Groups(['notification:read'])]
    private bool $actionRequired = false;

    #[ORM\Column(length: 64, nullable: true)]
    #[Groups(['notification:read'])]
    private ?string $subjectType = null;

    #[ORM\Column(length: 64, nullable: true)]
    #[Groups(['notification:read'])]
    private ?string $subjectUid = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['notification:read'])]
    private ?DateTimeImmutable $readAt = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $pushStatus = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $pushedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $pushError = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $pushAttempts = 0;

    #[ORM\Column(nullable: true)]
    #[Groups(['notification:read'])]
    private ?DateTimeImmutable $expiresAt = null;

    #[ORM\Column]
    #[Groups(['notification:read'])]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $updatedAt = null;

    public function __construct(string $uid)
    {
        $this->uid = $uid;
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

    public function getRecipient(): ?User
    {
        return $this->recipient;
    }

    public function setRecipient(User $recipient): static
    {
        $this->recipient = $recipient;

        return $this;
    }

    public function getType(): NotificationTypeEnum
    {
        return $this->type;
    }

    public function setType(NotificationTypeEnum $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = mb_substr($title, 0, 255);

        return $this;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function setBody(string $body): static
    {
        $this->body = $body;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getChannels(): array
    {
        return $this->channels;
    }

    /**
     * @param list<string> $channels
     */
    public function setChannels(array $channels): static
    {
        $this->channels = array_values(array_unique($channels));
        $this->pushStatus = \in_array(self::CHANNEL_PUSH, $this->channels, true) ? self::PUSH_PENDING : null;

        return $this;
    }

    public function getPriority(): string
    {
        return $this->priority;
    }

    public function setPriority(string $priority): static
    {
        $this->priority = $priority;

        return $this;
    }

    public function getActionUrl(): ?string
    {
        return $this->actionUrl;
    }

    public function setActionUrl(?string $actionUrl): static
    {
        $this->actionUrl = $actionUrl;

        return $this;
    }

    public function isActionRequired(): bool
    {
        return $this->actionRequired;
    }

    public function setActionRequired(bool $actionRequired): static
    {
        $this->actionRequired = $actionRequired;

        return $this;
    }

    public function getSubjectType(): ?string
    {
        return $this->subjectType;
    }

    public function getSubjectUid(): ?string
    {
        return $this->subjectUid;
    }

    public function setSubject(?string $type, ?string $uid): static
    {
        $this->subjectType = $type;
        $this->subjectUid = $uid;

        return $this;
    }

    public function getReadAt(): ?DateTimeImmutable
    {
        return $this->readAt;
    }

    public function isRead(): bool
    {
        return null !== $this->readAt;
    }

    public function markRead(): static
    {
        $this->readAt ??= new DateTimeImmutable();
        $this->touch();

        return $this;
    }

    public function getPushStatus(): ?string
    {
        return $this->pushStatus;
    }

    public function markPushed(): static
    {
        $this->pushStatus = self::PUSH_SENT;
        $this->pushedAt = new DateTimeImmutable();
        $this->pushError = null;
        ++$this->pushAttempts;
        $this->touch();

        return $this;
    }

    public function markPushFailed(string $error): static
    {
        $this->pushStatus = self::PUSH_FAILED;
        $this->pushError = $error;
        ++$this->pushAttempts;
        $this->touch();

        return $this;
    }

    public function markPushSkipped(): static
    {
        $this->pushStatus = self::PUSH_SKIPPED;
        $this->touch();

        return $this;
    }

    public function getPushedAt(): ?DateTimeImmutable
    {
        return $this->pushedAt;
    }

    public function getPushError(): ?string
    {
        return $this->pushError;
    }

    public function getPushAttempts(): int
    {
        return $this->pushAttempts;
    }

    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}

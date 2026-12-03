<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Notification;
use App\Entity\User;
use App\Enumeration\NotificationTypeEnum;
use App\Repository\NotificationRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creates user notifications. Persistence only for now: push delivery to the mobile app
 * will read rows whose pushStatus is 'pending' (see Notification).
 */
class NotificationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private NotificationRepository $notificationRepository,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $channels
     */
    public function create(
        User $recipient,
        NotificationTypeEnum $type,
        string $title,
        string $body,
        array $data = [],
        array $channels = [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH],
        string $priority = Notification::PRIORITY_NORMAL,
        ?string $actionUrl = null,
        bool $actionRequired = false,
        ?string $subjectType = null,
        ?string $subjectUid = null,
        ?DateTimeImmutable $expiresAt = null,
        bool $flush = true,
    ): Notification {
        $notification = (new Notification('N-' . bin2hex(random_bytes(12))))
            ->setRecipient($recipient)
            ->setType($type)
            ->setTitle($title)
            ->setBody($body)
            ->setData($data)
            ->setChannels($channels)
            ->setPriority($priority)
            ->setActionUrl($actionUrl)
            ->setActionRequired($actionRequired)
            ->setSubject($subjectType, $subjectUid)
            ->setExpiresAt($expiresAt);

        $this->entityManager->persist($notification);
        if ($flush) {
            $this->entityManager->flush();
        }

        return $notification;
    }

    /**
     * Marks the open notifications about one subject as read, e.g. once a blocked payment
     * has been approved or denied from any device.
     */
    public function resolveSubject(User $user, string $subjectType, string $subjectUid, bool $flush = true): void
    {
        foreach ($this->notificationRepository->findUnreadForSubject($user, $subjectType, $subjectUid) as $notification) {
            $notification->markRead();
        }

        if ($flush) {
            $this->entityManager->flush();
        }
    }
}

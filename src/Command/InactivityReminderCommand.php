<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\InactivityReminderMessage;
use App\Repository\PromoCodeRepository;
use App\Repository\UserRepository;
use App\Service\MarketingEmailService;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

use function sprintf;

/**
 * Emails users inactive for 30+ days (no login since, or never logged in and created 30+ days ago),
 * respecting their inactivity-reminder opt-in and the type's cooldown (MarketingEmailService). An
 * unused personal promo code, if any, is attached to the email; the email still sends without one.
 */
#[AsCommand(name: 'app:marketing:inactivity-reminder', description: 'Email users inactive for 30+ days')]
final class InactivityReminderCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly PromoCodeRepository $promoCodeRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $now = new DateTimeImmutable();
        $cutoff = $now->modify('-30 days');
        $users = $this->userRepository->findInactiveSince($cutoff);

        $count = 0;
        foreach ($users as $user) {
            $profile = $user->getUserProfile();
            if (null === $profile) {
                continue;
            }
            if (!$profile->isInactivityReminder()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_INACTIVITY_REMINDER)) {
                continue;
            }

            $lastLoginAt = $user->getLastLoginAt();
            $since = null !== $lastLoginAt ? DateTimeImmutable::createFromInterface($lastLoginAt) : $user->getCreatedAt();
            $daysInactive = null !== $since ? $now->diff($since)->days : 0;

            $promoCode = $this->promoCodeRepository->findUnusedPersonalFor($user, $now);

            $discountCode = null;
            $discountPercent = null;
            $discountExpiresAt = null;
            if (null !== $promoCode) {
                $discountCode = $promoCode->getCode();
                $discountPercent = (int) $promoCode->getDiscount();
                $discountExpiresAt = $promoCode->getExpiresAt()?->format('d/m/Y');
            }

            $this->bus->dispatch(new InactivityReminderMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                $daysInactive,
                $discountCode,
                $discountPercent,
                $discountExpiresAt,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_INACTIVITY_REMINDER);
            ++$count;
        }

        $io->success(sprintf('%d inactivity reminder(s) queued.', $count));

        return Command::SUCCESS;
    }
}

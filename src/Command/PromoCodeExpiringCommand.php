<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\PromoCodeExpiringMessage;
use App\Repository\PromoCodeRepository;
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
 * Emails users whose personal promo code expires within 3 days, respecting their promo-code-expiring
 * opt-in and the type's cooldown (MarketingEmailService).
 */
#[AsCommand(name: 'app:marketing:promo-code-expiring', description: 'Email users whose personal promo code is about to expire')]
final class PromoCodeExpiringCommand extends Command
{
    public function __construct(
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
        $promoCodes = $this->promoCodeRepository->findPersonalExpiringSoon($now, $now->modify('+3 days'));

        $count = 0;
        foreach ($promoCodes as $promoCode) {
            $user = $promoCode->getUser();
            if (null === $user) {
                continue;
            }
            $profile = $user->getUserProfile();
            if (null === $profile) {
                continue;
            }
            if (!$profile->isPromoCodeExpiring()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_PROMO_CODE_EXPIRING)) {
                continue;
            }

            $expiresAt = $promoCode->getExpiresAt();

            $this->bus->dispatch(new PromoCodeExpiringMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                (string) $promoCode->getCode(),
                (int) $promoCode->getDiscount(),
                null !== $expiresAt ? $expiresAt->format('d/m/Y') : '',
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_PROMO_CODE_EXPIRING);
            ++$count;
        }

        $io->success(sprintf('%d promo code expiring reminder(s) queued.', $count));

        return Command::SUCCESS;
    }
}

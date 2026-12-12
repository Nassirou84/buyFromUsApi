<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\PromoCodeOfferMessage;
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
 * Emails users who got a personal promo code in the last 24h and haven't used it yet, respecting
 * their promo-code-offer opt-in and the type's cooldown (MarketingEmailService).
 */
#[AsCommand(name: 'app:marketing:promo-code-offer', description: 'Email users about a personal promo code created in the last 24h')]
final class PromoCodeOfferCommand extends Command
{
    public function __construct(
        private readonly PromoCodeRepository $promoCodeRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
        private readonly string $currency,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $now = new DateTimeImmutable();
        $promoCodes = $this->promoCodeRepository->findPersonalRecentlyCreated($now->modify('-24 hours'));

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
            if (!$profile->isPromoCodeOffer()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_PROMO_CODE_OFFER)) {
                continue;
            }

            $expiresAt = $promoCode->getExpiresAt();
            $minSpend = $promoCode->getMinSpend();

            $this->bus->dispatch(new PromoCodeOfferMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                (string) $promoCode->getCode(),
                (int) $promoCode->getDiscount(),
                null !== $expiresAt ? $expiresAt->format('d/m/Y') : null,
                null !== $minSpend ? (float) $minSpend : null,
                $this->currency,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_PROMO_CODE_OFFER);
            ++$count;
        }

        $io->success(sprintf('%d promo code offer email(s) queued.', $count));

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\PromoCodeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * Background bookkeeping: flips isActive to false on promo codes past their expiresAt.
 * Checkout already refuses an expired code regardless of isActive (PromoCodeService::checkPromoCode),
 * so this only keeps the admin list and the isActive flag matching reality. Run from cron, e.g. every
 * 15 minutes.
 */
#[AsCommand(name: 'app:promo-codes:deactivate-expired', description: 'Deactivate promo codes past their expiry date')]
final class DeactivateExpiredPromoCodesCommand extends Command
{
    public function __construct(
        private readonly PromoCodeService $promoCodeService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $this->promoCodeService->deactivateExpired();

        $io->success(sprintf('%d promo code(s) deactivated.', $count));

        return Command::SUCCESS;
    }
}

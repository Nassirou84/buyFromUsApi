<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\BasketService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * Background bookkeeping: re-prices and re-locks basket lines whose price lock has passed, across every
 * basket, not just ones a customer happens to reopen. Checkout already charges the live price regardless
 * (BasketItem::getUnitPrice()), so this only keeps priceAtAdd from lingering stale on abandoned baskets for
 * code that reads it directly (e.g. DeviceApprovalService). Run from cron, e.g. every hour.
 */
#[AsCommand(name: 'app:basket-items:refresh-price-locks', description: 'Refresh priceAtAdd on basket items whose price lock has expired')]
final class RefreshBasketPriceLocksCommand extends Command
{
    public function __construct(
        private readonly BasketService $basketService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $this->basketService->refreshAllExpiredPriceLocks();

        $io->success(sprintf('%d basket item(s) price lock refreshed.', $count));

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ProductViewService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * Flushes the Redis product-view counters (bumped by ProductBySlugProvider on every fetch by
 * slug) into Product::viewCount. Run from cron, e.g. every 5 minutes.
 */
#[AsCommand(name: 'app:product-views:sync', description: 'Sync pending Redis product view counters into the database')]
final class ProductViewSyncCommand extends Command
{
    public function __construct(
        private readonly ProductViewService $productViewService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $this->productViewService->syncToDatabase();

        $io->success(sprintf('%d product(s) view count synced.', $count));

        return Command::SUCCESS;
    }
}

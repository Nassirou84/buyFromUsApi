<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\DealService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * Background bookkeeping: flips isActive to false on deal campaigns past their endsAt.
 * DealCampaign::getStatus() already reports "ended" from the dates alone, and isLiveAt() already
 * excludes it from pricing, so this only keeps the admin list and the isActive flag matching
 * reality. Run from cron, e.g. every 15 minutes.
 */
#[AsCommand(name: 'app:deals:deactivate-ended', description: 'Deactivate deal campaigns past their end date')]
final class DeactivateEndedDealsCommand extends Command
{
    public function __construct(
        private readonly DealService $dealService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $this->dealService->deactivateEnded();

        $io->success(sprintf('%d deal campaign(s) deactivated.', $count));

        return Command::SUCCESS;
    }
}

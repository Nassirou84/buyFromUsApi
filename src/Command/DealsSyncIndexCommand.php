<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\IndexProductMessage;
use App\Repository\DealCampaignRepository;
use App\Service\ElasticsearchService;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

use function count;
use function sprintf;

/**
 * Safety net for the deal prices in the search index: re-indexes the products of the campaigns that started or ended
 * in the last minutes. Saving a deal already queues delayed re-indexes for those moments; this catches any lost on
 * the way (worker or Redis restarted...). Run it from cron, e.g. every 5 minutes with the default 10-minute window.
 */
#[AsCommand(name: 'app:deals:sync-index', description: 'Re-index the products of deals that just started or ended')]
final class DealsSyncIndexCommand extends Command
{
    public function __construct(
        private readonly DealCampaignRepository $campaignRepository,
        private readonly MessageBusInterface $bus,
        private readonly ElasticsearchService $elasticsearch,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'How far back to look for deals starting or ending', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->elasticsearch->isEnabled()) {
            $io->note('Elasticsearch is disabled (ELASTICSEARCH_URL empty): nothing to do.');

            return Command::SUCCESS;
        }
        $minutes = max(1, (int) $input->getOption('minutes'));
        $now = new DateTimeImmutable();

        $uids = [];
        foreach ($this->campaignRepository->findWithBoundaryBetween($now->modify("-$minutes minutes"), $now) as $campaign) {
            foreach ($campaign->getItems() as $item) {
                $uid = $item->getProduct()->getUid();
                if (null !== $uid) {
                    $uids[$uid] = true;
                }
            }
        }
        foreach (array_keys($uids) as $uid) {
            $this->bus->dispatch(new IndexProductMessage((string) $uid));
        }

        $io->success(sprintf('%d product(s) queued for re-indexing.', count($uids)));

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ExchangeRateApiService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:currency-rate-update',
    description: 'Update currency rates',
)]
class CurrencyRateUpdateCommand extends Command
{
    public function __construct(
        private ExchangeRateApiService $exchangeRateApiService,
        private ElasticsearchReindexCommand $reindexCommand,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Update currency rates');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $this->exchangeRateApiService->updateRates();
        $io->success('Currency rates updated successfully.');

        // Product prices (and their variants') are stored in the Elasticsearch documents, so
        // they go stale the moment the rate changes: reindex right away instead of waiting for
        // a separate manual/cron run.
        $io->section('Reindexing products in Elasticsearch so their prices follow the new rate');
        if (Command::SUCCESS !== $this->reindexCommand->run(new ArrayInput([]), $output)) {
            $io->warning('Elasticsearch reindex did not complete; product prices there may be stale until the next run.');
        }

        return Command::SUCCESS;
    }
}

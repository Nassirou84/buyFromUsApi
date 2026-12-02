<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Product;
use App\Exception\ElasticsearchException;
use App\Service\ElasticsearchService;
use App\Service\ProductSearchDocumentBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function count;
use function sprintf;

/**
 * Creates the product index and sends every product to it directly (no queue). Run it once after installing
 * Elasticsearch, after a mapping change (--recreate), and after the exchange rate changed: prices are stored in
 * the documents.
 */
#[AsCommand(
    name: 'app:elasticsearch:reindex',
    description: 'Index every product in Elasticsearch (creates the index when missing)',
)]
final class ElasticsearchReindexCommand extends Command
{
    private const BATCH_SIZE = 200;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ElasticsearchService $elasticsearch,
        private readonly ProductSearchDocumentBuilder $documentBuilder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('recreate', null, InputOption::VALUE_NONE, 'Delete the index and create it again with the current mapping first');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->elasticsearch->isEnabled()) {
            $io->error('ELASTICSEARCH_URL is empty: Elasticsearch is disabled.');

            return Command::FAILURE;
        }

        try {
            if ($input->getOption('recreate')) {
                $this->elasticsearch->recreateIndex();
                $io->note(sprintf('Index "%s" recreated.', $this->elasticsearch->getIndex()));
            } else {
                $this->elasticsearch->ensureIndex();
            }

            $total = (int) $this->entityManager->createQuery('SELECT COUNT(p.id) FROM ' . Product::class . ' p WHERE p.uid IS NOT NULL')->getSingleScalarResult();
            $io->progressStart($total);
            $indexed = $failed = 0;
            $lastId = 0;
            while (true) {
                /** @var list<Product> $products */
                $products = $this->entityManager->createQuery(
                    'SELECT p FROM ' . Product::class . ' p WHERE p.uid IS NOT NULL AND p.id > :last ORDER BY p.id ASC',
                )->setParameter('last', $lastId)->setMaxResults(self::BATCH_SIZE)->getResult();
                if ([] === $products) {
                    break;
                }

                $documents = [];
                foreach ($products as $product) {
                    $documents[(string) $product->getUid()] = $this->documentBuilder->build($product);
                    $lastId = (int) $product->getId();
                }
                $batchFailed = $this->elasticsearch->bulkIndex($documents);
                $failed += $batchFailed;
                $indexed += count($documents) - $batchFailed;
                $io->progressAdvance(count($documents));
                // Keep memory flat on a large catalog.
                $this->entityManager->clear();
            }
            $io->progressFinish();
        } catch (ElasticsearchException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if ($failed > 0) {
            $io->warning(sprintf('%d products indexed, %d failed.', $indexed, $failed));

            return Command::FAILURE;
        }
        $io->success(sprintf('%d products indexed in "%s".', $indexed, $this->elasticsearch->getIndex()));

        return Command::SUCCESS;
    }
}

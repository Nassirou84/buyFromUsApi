<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Product;
use App\Service\KeywordNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_slice;
use function count;
use function implode;
use function sprintf;

/**
 * Gives existing products their subcategory's default keywords, as a new product gets them in the manager.
 * Additive: the product's own keywords stay first, the subcategory ones are appended (no duplicates, case
 * ignored, KeywordNormalizer limits). Saving re-indexes the changed products in Elasticsearch through Messenger
 * when it is on; app:elasticsearch:reindex does it at once.
 */
#[AsCommand(
    name: 'app:products:apply-subcategory-keywords',
    description: 'Add the default keywords of each product\'s subcategory to the product',
)]
final class ProductsApplySubcategoryKeywordsCommand extends Command
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would change without saving');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $changed = $unchanged = $withoutDefaults = 0;
        $rows = [];
        $lastId = 0;
        while (true) {
            /** @var list<Product> $products */
            $products = $this->entityManager->createQuery(
                'SELECT p, s FROM ' . Product::class . ' p JOIN p.subcategory s WHERE p.id > :last ORDER BY p.id ASC',
            )->setParameter('last', $lastId)->setMaxResults(self::BATCH_SIZE)->getResult();
            if ([] === $products) {
                break;
            }

            foreach ($products as $product) {
                $lastId = (int) $product->getId();
                $defaults = $product->getSubcategory()?->getKeywords() ?? [];
                if ([] === $defaults) {
                    ++$withoutDefaults;
                    continue;
                }
                $before = $product->getKeywords();
                $after = KeywordNormalizer::normalize([...$before, ...$defaults]);
                if ($after === $before) {
                    ++$unchanged;
                    continue;
                }
                ++$changed;
                $rows[] = [$product->getUid(), mb_strimwidth((string) $product->getTitle(), 0, 40, '…'), implode(', ', array_slice($after, count($before)))];
                if (!$dryRun) {
                    $product->setKeywords($after);
                }
            }

            if (!$dryRun) {
                $this->entityManager->flush();
            }
            $this->entityManager->clear();
        }

        if ([] !== $rows) {
            $io->table(['Product', 'Title', 'Keywords added'], $rows);
        }
        $io->success(sprintf(
            '%s%d product(s) %s, %d already had them, %d in a subcategory without keywords.',
            $dryRun ? '[dry run] ' : '',
            $changed,
            $dryRun ? 'would get keywords' : 'updated',
            $unchanged,
            $withoutDefaults,
        ));

        return Command::SUCCESS;
    }
}

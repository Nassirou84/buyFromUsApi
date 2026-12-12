<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\ProductCollectionRepository;
use App\Service\ProductCollectionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function count;
use function sprintf;

/**
 * Gives a slug to the collections created before slugs existed (new ones get theirs on creation). Run once after
 * the deploy that added them; running it again does nothing.
 */
#[AsCommand(name: 'app:collections:fill-slugs', description: 'Give a slug to the collections that have none')]
final class FillCollectionSlugsCommand extends Command
{
    public function __construct(
        private readonly ProductCollectionRepository $collectionRepository,
        private readonly ProductCollectionService $collectionService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $collections = $this->collectionRepository->findWithoutSlug();
        foreach ($collections as $collection) {
            $this->collectionService->assignSlug($collection);
            // One at a time: the next one's uniqueness check must see this slug.
            $this->entityManager->flush();
        }

        $io->success(sprintf('%d collection(s) given a slug.', count($collections)));

        return Command::SUCCESS;
    }
}

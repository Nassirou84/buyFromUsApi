<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\ProductCollection;
use App\Service\ProductCollectionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Saves a collection from the manager, with a unique slug from its title on creation (and on the first edit of a
 * collection created before slugs).
 *
 * @implements ProcessorInterface<ProductCollection, ProductCollection>
 */
final class ProductCollectionProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductCollectionService $collectionService,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ProductCollection
    {
        $this->collectionService->assignSlug($data);
        $this->entityManager->persist($data);
        $this->entityManager->flush();

        return $data;
    }
}

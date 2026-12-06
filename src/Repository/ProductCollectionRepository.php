<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProductCollection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProductCollection>
 */
class ProductCollectionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProductCollection::class);
    }

    /**
     * The collections shown on the storefront: active, with at least one product, newest first.
     *
     * @return list<ProductCollection>
     */
    public function findActiveWithProducts(): array
    {
        /** @var list<ProductCollection> */
        return $this->createQueryBuilder('c')
            ->innerJoin('c.items', 'i')
            ->andWhere('c.isActive = true')
            ->groupBy('c.id')
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The active collections the admin chose for the homepage, with at least one product, newest first.
     *
     * @return list<ProductCollection>
     */
    public function findForHomePage(): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin('c.items', 'i')
            ->andWhere('c.isActive = true')
            ->andWhere('c.displayOnHomePage = true')
            ->groupBy('c.id')
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** Adds one click, in one statement (no lost update between two visitors). */
    public function incrementClickCount(ProductCollection $collection): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE product_collection SET click_count = click_count + 1 WHERE id = :id',
            ['id' => $collection->getId()],
        );
    }
}

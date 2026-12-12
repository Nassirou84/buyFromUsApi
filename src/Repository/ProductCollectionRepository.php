<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProductCollection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function ctype_digit;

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
     * The collections of this type shown on the storefront: active, with at least one product, newest first. The
     * standard ones are the storefront's collections, the gift ones the app's Discover > Gifts section.
     *
     * @return list<ProductCollection>
     */
    public function findActiveWithProducts(string $type = ProductCollection::TYPE_STANDARD): array
    {
        /** @var list<ProductCollection> */
        return $this->createQueryBuilder('c')
            ->innerJoin('c.items', 'i')
            ->andWhere('c.isActive = true')
            ->andWhere('c.type = :type')
            ->setParameter('type', $type)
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

    /** The collection with this slug, or with this id when the value is only digits. */
    public function findOneBySlugOrId(string $slugOrId): ?ProductCollection
    {
        return ctype_digit($slugOrId) ? $this->find((int) $slugOrId) : $this->findOneBy(['slug' => $slugOrId]);
    }

    public function isSlugTaken(string $slug, ?int $exceptId = null): bool
    {
        $qb = $this->createQueryBuilder('c')->select('COUNT(c.id)')->andWhere('c.slug = :slug')->setParameter('slug', $slug);
        if (null !== $exceptId) {
            $qb->andWhere('c.id != :id')->setParameter('id', $exceptId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * The collections created before slugs, oldest first.
     *
     * @return list<ProductCollection>
     */
    public function findWithoutSlug(): array
    {
        /** @var list<ProductCollection> */
        return $this->createQueryBuilder('c')
            ->andWhere('c.slug IS NULL')
            ->orderBy('c.id', 'ASC')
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

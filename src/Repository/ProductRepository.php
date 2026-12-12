<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Photo;
use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }


    /**
     * Distinct brands starting with the (already lower-cased) text.
     *
     * @return list<string>
     */
    public function findBrandsStartingWith(string $text, int $limit): array
    {
        return $this->createQueryBuilder('p')
            ->select('DISTINCT p.brand')
            ->andWhere('LOWER(p.brand) LIKE :prefix')
            ->setParameter('prefix', self::escapeLike($text) . '%')
            ->orderBy('p.brand', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * Products whose title or keywords (tags) contain the (already lower-cased) text: titles starting with it first,
     * then titles containing it, then tag-only matches, each the newest first.
     * May contain several rows with the same title (the same product from several sellers): callers de-duplicate.
     *
     * @return list<array{id: int, title: string, slug: ?string, productCondition: ?string}>
     */
    public function findTitlesMatching(string $text, int $limit): array
    {
        return $this->createQueryBuilder('p')
            ->select('p.id', 'p.title', 'p.slug', 'p.productCondition')
            // Titles starting with the text first, then titles containing it, then products only tagged with it.
            ->addSelect('CASE WHEN LOWER(p.title) LIKE :prefix THEN 0 WHEN LOWER(p.title) LIKE :contains THEN 1 ELSE 2 END AS HIDDEN startsWith')
            ->andWhere('LOWER(p.title) LIKE :contains OR p.keywordsSearch LIKE :contains')
            ->setParameter('prefix', self::escapeLike($text) . '%')
            ->setParameter('contains', '%' . self::escapeLike($text) . '%')
            ->orderBy('startsWith', 'ASC')
            ->addOrderBy('p.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Cover image URL per product id: the photo flagged as cover, else the oldest photo. Products without photos are absent.
     *
     * @param list<int> $productIds
     *
     * @return array<int, string>
     */
    public function findCoverImageUrls(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(ph.product) AS productId', 'ph.url')
            ->from(Photo::class, 'ph')
            ->andWhere('ph.product IN (:ids)')
            ->setParameter('ids', $productIds)
            ->orderBy('ph.isCover', 'DESC')
            ->addOrderBy('ph.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $urls = [];
        foreach ($rows as $row) {
            $urls[(int) $row['productId']] ??= $row['url'];
        }

        return $urls;
    }

    private static function escapeLike(string $text): string
    {
        return addcslashes($text, '%_\\');
    }

    public function countRecentlyUpdatedInDays(int $days): int
    {
        return $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.updatedAt IS NOT NULL')
            ->andWhere('p.updatedAt >= :date')
            ->setParameter('date', new \DateTime("-$days days"))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Uids of the products in any of these categories or subcategories.
     *
     * @param list<int> $categoryIds
     * @param list<int> $subcategoryIds
     *
     * @return list<string>
     */
    public function findUidsInCategories(array $categoryIds, array $subcategoryIds): array
    {
        if ([] === $categoryIds && [] === $subcategoryIds) {
            return [];
        }
        $qb = $this->createQueryBuilder('p')->select('p.uid')->andWhere('p.uid IS NOT NULL');
        $or = $qb->expr()->orX();
        if ([] !== $categoryIds) {
            $or->add('IDENTITY(p.category) IN (:categories)');
            $qb->setParameter('categories', $categoryIds);
        }
        if ([] !== $subcategoryIds) {
            $or->add('IDENTITY(p.subcategory) IN (:subcategories)');
            $qb->setParameter('subcategories', $subcategoryIds);
        }

        return $qb->andWhere($or)->getQuery()->getSingleColumnResult();
    }

    /** Counts $quantity units of $product just bought on a paid order, in one statement. */
    public function incrementOrderCount(Product $product, int $quantity): void
    {
        if ($quantity < 1) {
            return;
        }
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE product SET order_count = order_count + :quantity WHERE id = :id',
            ['quantity' => $quantity, 'id' => $product->getId()],
        );
    }

    /** Counts $quantity units of $product just given back on a customer return, in one statement. */
    public function incrementReturnCount(Product $product, int $quantity): void
    {
        if ($quantity < 1) {
            return;
        }
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE product SET return_count = return_count + :quantity WHERE id = :id',
            ['quantity' => $quantity, 'id' => $product->getId()],
        );
    }

    /** Counts $quantity units of $product on an order the customer just cancelled, in one statement. */
    public function incrementCancelCount(Product $product, int $quantity): void
    {
        if ($quantity < 1) {
            return;
        }
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE product SET cancel_count = cancel_count + :quantity WHERE id = :id',
            ['quantity' => $quantity, 'id' => $product->getId()],
        );
    }

    //    /**
    //     * @return Product[] Returns an array of Product objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('p.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?Product
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
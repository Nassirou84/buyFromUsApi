<?php

namespace App\Repository;

use App\Entity\Product;
use App\Entity\RelatedProduct;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RelatedProduct>
 */
class RelatedProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RelatedProduct::class);
    }

    /**
     * Related items of a product, with the related product and its photos fetch-joined
     * so building the cover image doesn't trigger one query per item.
     *
     * @return RelatedProduct[]
     */
    public function findForProductWithPhotos(Product $product): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('related', 'photo')
            ->innerJoin('r.related', 'related')
            ->leftJoin('related.photos', 'photo')
            ->andWhere('r.product = :product')
            ->setParameter('product', $product)
            ->orderBy('r.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

//    /**
//     * @return RelatedProduct[] Returns an array of RelatedProduct objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('r')
//            ->andWhere('r.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('r.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?RelatedProduct
//    {
//        return $this->createQueryBuilder('r')
//            ->andWhere('r.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}

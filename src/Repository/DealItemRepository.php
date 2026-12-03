<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DealCampaign;
use App\Entity\DealItem;
use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DealItem>
 */
class DealItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DealItem::class);
    }

    /**
     * The product's items in other active campaigns whose period overlaps $campaign's: a product has one deal at a
     * time.
     *
     * @return list<DealItem>
     */
    public function findOverlapping(Product $product, DealCampaign $campaign): array
    {
        $qb = $this->createQueryBuilder('i')
            ->join('i.campaign', 'c')
            ->andWhere('i.product = :product')
            ->andWhere('c.isActive = true')
            ->andWhere('c.startsAt < :endsAt')
            ->andWhere('c.endsAt > :startsAt')
            ->setParameter('product', $product)
            ->setParameter('startsAt', $campaign->getStartsAt())
            ->setParameter('endsAt', $campaign->getEndsAt());
        if (null !== $campaign->getId()) {
            $qb->andWhere('c != :campaign')->setParameter('campaign', $campaign);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Adds $quantity to the units sold, in one statement (no lost update between two payments).
     *
     * @return int the new sold quantity
     */
    public function incrementSold(DealItem $item, int $quantity): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            'UPDATE deal_item SET sold_quantity = sold_quantity + :quantity WHERE id = :id',
            ['quantity' => $quantity, 'id' => $item->getId()],
        );

        return (int) $connection->fetchOne('SELECT sold_quantity FROM deal_item WHERE id = :id', ['id' => $item->getId()]);
    }
}

<?php

namespace App\Repository;

use App\Entity\Inventory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Inventory>
 */
class InventoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Inventory::class);
    }

    /**
     * One page of the admin inventory list, newest first.
     *
     * @param string|null $type   Inventory::TYPE_* to keep only one source
     * @param string|null $search matched against the product title, its uid and the serial number
     *
     * @return array{items: Inventory[], totalItems: int}
     */
    public function findAdminPage(int $page, int $pageSize, ?string $type = null, ?string $search = null, ?bool $isAvailable = null): array
    {
        $qb = $this->createQueryBuilder('i')
            ->innerJoin('i.product', 'p');

        if (null !== $type) {
            $qb->andWhere('i.type = :type')->setParameter('type', $type);
        }
        if (null !== $isAvailable) {
            $qb->andWhere('i.isAvailable = :isAvailable')->setParameter('isAvailable', $isAvailable);
        }
        if (null !== $search && '' !== $search) {
            $like = '%' . addcslashes(mb_strtolower($search), '%_\\') . '%';
            $qb->andWhere('LOWER(p.title) LIKE :search OR LOWER(p.uid) LIKE :search OR LOWER(i.serialNumber) LIKE :search')
                ->setParameter('search', $like);
        }

        $total = (int) (clone $qb)->select('COUNT(i.id)')->getQuery()->getSingleScalarResult();

        $items = $this->withRelations($qb)
            ->orderBy('i.createdAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        return ['items' => $items, 'totalItems' => $total];
    }

    /**
     * The most recent entry carrying this serial number (compared without case), if any.
     */
    public function findOneBySerialNumber(string $serialNumber): ?Inventory
    {
        return $this->withRelations($this->createQueryBuilder('i')->innerJoin('i.product', 'p'))
            ->andWhere('LOWER(i.serialNumber) = :serial')
            ->setParameter('serial', mb_strtolower($serialNumber))
            ->orderBy('i.createdAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Loads what the list shows for the source (return, order, admin) in the same query. */
    private function withRelations(QueryBuilder $qb): QueryBuilder
    {
        return $qb->addSelect('p', 'ri', 'r', 'oi', 'o', 'u')
            ->leftJoin('i.productReturnItem', 'ri')
            ->leftJoin('ri.productReturn', 'r')
            ->leftJoin('ri.orderItem', 'oi')
            ->leftJoin('oi.currentOrder', 'o')
            ->leftJoin('i.addedBy', 'u');
    }
}

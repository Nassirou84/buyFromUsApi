<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DealCampaign;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DealCampaign>
 */
class DealCampaignRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DealCampaign::class);
    }

    /**
     * Active campaigns running now, the ones ending first first.
     *
     * @return list<DealCampaign>
     */
    public function findLive(): array
    {
        $now = new DateTimeImmutable();

        return $this->createQueryBuilder('c')
            ->andWhere('c.isActive = true')
            ->andWhere('c.startsAt <= :now')
            ->andWhere('c.endsAt > :now')
            ->setParameter('now', $now)
            ->orderBy('c.endsAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Campaigns starting or ending between $from and $to: their products' prices changed then.
     *
     * @return list<DealCampaign>
     */
    public function findWithBoundaryBetween(DateTimeInterface $from, DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('(c.startsAt > :from AND c.startsAt <= :to) OR (c.endsAt > :from AND c.endsAt <= :to)')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getResult();
    }

    public function isSlugTaken(string $slug, ?int $exceptId = null): bool
    {
        $qb = $this->createQueryBuilder('c')->select('COUNT(c.id)')->andWhere('c.slug = :slug')->setParameter('slug', $slug);
        if (null !== $exceptId) {
            $qb->andWhere('c.id != :id')->setParameter('id', $exceptId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }
}

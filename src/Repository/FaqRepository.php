<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Faq;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Faq>
 */
class FaqRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Faq::class);
    }

    /**
     * Records a visitor's answer to "Was this helpful?" in one UPDATE, so votes sent at the same time all count.
     * A visitor who changes their mind sends their previous answer, which is taken back (never below zero).
     * The satisfaction rate follows the counts.
     */
    public function recordVote(Faq $faq, bool $helpful, ?bool $previous): void
    {
        if ($previous === $helpful) {
            return;
        }

        $helpfulDelta = ($helpful ? 1 : 0) - (true === $previous ? 1 : 0);
        $notHelpfulDelta = ($helpful ? 0 : 1) - (false === $previous ? 1 : 0);

        $this->createQueryBuilder('f')
            ->update()
            ->set('f.helpfulCount', 'CASE WHEN f.helpfulCount + :helpful < 0 THEN 0 ELSE f.helpfulCount + :helpful END')
            ->set('f.notHelpfulCount', 'CASE WHEN f.notHelpfulCount + :notHelpful < 0 THEN 0 ELSE f.notHelpfulCount + :notHelpful END')
            ->where('f.id = :id')
            ->setParameter('helpful', $helpfulDelta)
            ->setParameter('notHelpful', $notHelpfulDelta)
            ->setParameter('id', $faq->getId())
            ->getQuery()
            ->execute();

        // Separate statement: within one UPDATE, databases differ on whether the new or old counts are read.
        $this->createQueryBuilder('f')
            ->update()
            ->set('f.satisfactionRate', 'CASE WHEN f.helpfulCount + f.notHelpfulCount = 0 THEN 0 ELSE (f.helpfulCount * 1.0) / (f.helpfulCount + f.notHelpfulCount) END')
            ->where('f.id = :id')
            ->setParameter('id', $faq->getId())
            ->getQuery()
            ->execute();

        $this->getEntityManager()->refresh($faq);
    }
}

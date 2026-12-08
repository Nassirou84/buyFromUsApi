<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HomeSlider;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HomeSlider>
 */
class HomeSliderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HomeSlider::class);
    }

    public function findOneByPlatform(string $platform): ?HomeSlider
    {
        return $this->findOneBy(['platform' => $platform]);
    }
}

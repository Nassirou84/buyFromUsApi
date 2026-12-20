<?php

declare(strict_types=1);

namespace App\DataProvider;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;
use Symfony\Bundle\SecurityBundle\Security;

class DriverCompletedAssignDeliveriesProvider implements ProviderInterface
{
    public function __construct(
        private AssignDeliveryRepository $assignDeliveryRepository,
        private Security $security,
        private Pagination $pagination,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        $driver = $this->security->getUser();
        if (!$driver instanceof User) {
            return [];
        }

        $queryBuilder = $this->assignDeliveryRepository->createCompletedForDriverQueryBuilder($driver);

        if (!$this->pagination->isEnabled($operation, $context)) {
            return $queryBuilder->getQuery()->getResult();
        }

        [, $offset, $limit] = $this->pagination->getPagination($operation, $context);

        $query = $queryBuilder->setFirstResult($offset)->setMaxResults($limit)->getQuery();

        return new Paginator(new DoctrinePaginator($query, false));
    }
}

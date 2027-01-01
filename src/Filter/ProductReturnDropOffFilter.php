<?php

declare(strict_types=1);

namespace App\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\ProductReturnItem;
use App\Enumeration\ProductReturnStatusEnum;
use Doctrine\ORM\QueryBuilder;

use function implode;
use function in_array;
use function sprintf;

/**
 * `?dropOff=` narrows product returns to where the items collected by a driver are:
 * `dropped_off` (every item left at the facility), `partial` (only some) or `with_driver`
 * (collected, nothing dropped off and not yet checked by an admin). Returns the customer
 * brought to the facility never match. Any other value is refused (422) by the schema enum.
 */
final class ProductReturnDropOffFilter implements FilterInterface
{
    private const PARAMETER_NAME = 'dropOff';

    private const VALUES = ['dropped_off', 'partial', 'with_driver'];

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $value = $context['filters'][self::PARAMETER_NAME] ?? null;

        if (!in_array($value, self::VALUES, true)) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $expr = $queryBuilder->expr();
        // EXISTS (an item of this return matching $condition), on its own alias each time.
        $hasItem = static function (string $condition) use ($queryNameGenerator, $alias): string {
            $itemAlias = $queryNameGenerator->generateJoinAlias('dropOffItem');

            return sprintf(
                'EXISTS (SELECT 1 FROM %s %s WHERE %s.productReturn = %s%s)',
                ProductReturnItem::class,
                $itemAlias,
                $itemAlias,
                $alias,
                '' === $condition ? '' : sprintf(' AND %s.%s', $itemAlias, $condition),
            );
        };
        $someDroppedOff = $hasItem('droppedOffAt IS NOT NULL');
        $someNotDroppedOff = $hasItem('droppedOffAt IS NULL');

        $queryBuilder->andWhere(sprintf('%s.collectedAtFacilityAt IS NULL', $alias));

        match ($value) {
            'dropped_off' => $queryBuilder->andWhere($someDroppedOff)->andWhere($expr->not($someNotDroppedOff)),
            'partial' => $queryBuilder->andWhere($someDroppedOff)->andWhere($someNotDroppedOff),
            'with_driver' => $queryBuilder
                ->andWhere($hasItem(''))
                ->andWhere($expr->not($someDroppedOff))
                ->andWhere(sprintf('%s.itemsVerifiedAt IS NULL', $alias))
                ->andWhere(sprintf('%s.status = :%s', $alias, $statusParameter = $queryNameGenerator->generateParameterName('dropOffStatus')))
                ->setParameter($statusParameter, ProductReturnStatusEnum::COLLECTED->value),
        };
    }

    public function getDescription(string $resourceClass): array
    {
        return [
            self::PARAMETER_NAME => [
                'property' => self::PARAMETER_NAME,
                'type' => 'string',
                'required' => false,
                'description' => sprintf('Where the collected items are: %s.', implode(', ', self::VALUES)),
                'schema' => ['type' => 'string', 'enum' => self::VALUES],
            ],
        ];
    }
}

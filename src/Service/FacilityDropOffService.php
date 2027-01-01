<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AssignDelivery;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function str_starts_with;
use function trim;

/**
 * The driver's last run of the day: bringing the items collected at return pickups back to the
 * facility, with a photo of each item as proof.
 */
class FacilityDropOffService
{
    private const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GcsUploaderService $uploader,
        #[Autowire(env: 'FACILITY_ADDRESS')]
        private readonly string $facilityAddress,
    ) {
    }

    public function getFacilityAddress(): ?string
    {
        $address = trim($this->facilityAddress);

        return '' === $address ? null : $address;
    }

    /**
     * The items of the driver's return pickups completed (and not refused) today, dropped off or
     * not, so the run shows completed for the rest of the day.
     *
     * @return list<ProductReturnItem>
     */
    public function getItems(User $driver, DateTime $now): array
    {
        /** @var list<ProductReturnItem> $items */
        $items = $this->collectedItems($driver)
            ->andWhere('pickup.completedAt >= :startOfDay')
            ->setParameter('startOfDay', (clone $now)->setTime(0, 0))
            ->orderBy('item.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $items;
    }

    /** The item, when it is on one of the driver's completed, not refused return pickups. */
    public function findDriverItem(User $driver, int $id): ?ProductReturnItem
    {
        /** @var ProductReturnItem|null $item */
        $item = $this->collectedItems($driver)
            ->andWhere('item.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        return $item;
    }

    /**
     * @throws InvalidArgumentException photo_required, invalid_photo
     * @throws LogicException           already_dropped_off
     */
    public function dropOff(ProductReturnItem $item, ?UploadedFile $photo, DateTime $now): ProductReturnItem
    {
        if ($item->isDroppedOff()) {
            throw new LogicException('already_dropped_off');
        }
        if (null === $photo) {
            throw new InvalidArgumentException('photo_required');
        }
        // A file PHP refused (too big for the server's upload limit, cut short) was still taken:
        // calling it missing would tell the driver to take a photo they just took.
        if (!$photo->isValid() || !str_starts_with((string) $photo->getMimeType(), 'image/') || $photo->getSize() > self::MAX_PHOTO_BYTES) {
            throw new InvalidArgumentException('invalid_photo');
        }

        $url = $this->uploader->uploadReturnDropOffImage($photo, (string) $item->getProductReturn()?->getUid());
        $item->markDroppedOff($url, $now);
        $this->entityManager->flush();

        return $item;
    }

    private function collectedItems(User $driver): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('DISTINCT item')
            ->from(ProductReturnItem::class, 'item')
            ->join('item.productReturn', 'productReturn')
            ->join('productReturn.assignDeliveries', 'pickup')
            ->andWhere('pickup.driver = :driver')
            ->andWhere('pickup.type = :type')
            ->andWhere('pickup.isCompleted = true')
            ->andWhere('pickup.isReturnDenied IS NULL OR pickup.isReturnDenied = false')
            ->setParameter('driver', $driver)
            ->setParameter('type', AssignDelivery::TYPE_RETURN_COLLECTION);
    }
}

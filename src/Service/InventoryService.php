<?php

namespace App\Service;

use App\Entity\Inventory;
use App\Entity\Product;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Repository\InventoryRepository;
use App\Exception\InventorySerialNumberTakenException;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

final class InventoryService
{
  /** Longest serial number accepted (the column is VARCHAR(100)). */
  public const SERIAL_NUMBER_MAX_LENGTH = 100;

  public function __construct(
    private EntityManagerInterface $entityManagerInterface,
    private InventoryRepository $inventoryRepository,
  ) {
  }

  /**
   * Stock added by hand from the manager (type stock). A serial number identifies one entry: when it is
   * already in the inventory the caller must update that entry instead, so the same unit is never counted twice.
   *
   * @throws InvalidArgumentException             quantity below 1 or serial number too long
   * @throws InventorySerialNumberTakenException  the serial number is already on an entry
   */
  public function addStock(Product $product, int $quantity, ?string $serialNumber, User $addedBy, bool $canBeResold = true, bool $isAvailable = true): Inventory
  {
    if ($quantity < 1) {
      throw new InvalidArgumentException('invalid_quantity');
    }
    $serialNumber = self::normalizeSerialNumber($serialNumber);
    if (null !== $serialNumber) {
      $existing = $this->inventoryRepository->findOneBySerialNumber($serialNumber);
      if (null !== $existing) {
        throw new InventorySerialNumberTakenException($existing);
      }
    }

    $inventory = (new Inventory())
      ->setProduct($product)
      ->setQuantity($quantity)
      ->setType(Inventory::TYPE_STOCK)
      ->setSerialNumber($serialNumber)
      ->setAddedBy($addedBy)
      ->setCanBeResold($canBeResold)
      ->setIsAvailable($isAvailable);

    $this->entityManagerInterface->persist($inventory);
    $this->entityManagerInterface->flush();

    return $inventory;
  }

  /**
   * Changes the quantity and flags of an existing entry, whatever its source. A null value keeps the current one.
   *
   * @throws InvalidArgumentException quantity below 0
   */
  public function updateEntry(Inventory $inventory, ?int $quantity, ?bool $isAvailable, ?bool $canBeResold): Inventory
  {
    if (null !== $quantity) {
      if ($quantity < 0) {
        throw new InvalidArgumentException('invalid_quantity');
      }
      $inventory->setQuantity($quantity);
    }
    if (null !== $isAvailable) {
      $inventory->setIsAvailable($isAvailable);
    }
    if (null !== $canBeResold) {
      $inventory->setCanBeResold($canBeResold);
    }
    $inventory->setUpdatedAt(new \DateTime());
    $this->entityManagerInterface->flush();

    return $inventory;
  }

  /**
   * Trims a scanned or typed serial number; blank means none.
   *
   * @throws InvalidArgumentException longer than SERIAL_NUMBER_MAX_LENGTH
   */
  public static function normalizeSerialNumber(?string $serialNumber): ?string
  {
    $serialNumber = null === $serialNumber ? '' : trim($serialNumber);
    if ('' === $serialNumber) {
      return null;
    }
    if (mb_strlen($serialNumber) > self::SERIAL_NUMBER_MAX_LENGTH) {
      throw new InvalidArgumentException('invalid_serial_number');
    }

    return $serialNumber;
  }

  public function updateInventoryForReturnItem(ProductReturnItem $returnItem): Inventory
  {
    $orderItem = $returnItem->getOrderItem();
    $inventory = new Inventory();
    $inventory->setProduct($orderItem->getProduct());
    $inventory->setProductReturnItem($returnItem);
    $inventory->setQuantity($returnItem->getQuantity());
    $inventory->setType(Inventory::TYPE_RETURN);

    $itemCondition = $returnItem->getItemCondition();

    if ($itemCondition == ProductReturnItem::CONDITION_GRADE_A || $itemCondition == ProductReturnItem::CONDITION_GRADE_B) {
      $inventory->setCanBeResold(true);
    }
    $inventory->setIsAvailable(true);

    $this->entityManagerInterface->persist($inventory);
    $this->entityManagerInterface->flush();

    return $inventory;
  }
}
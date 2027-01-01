<?php

namespace App\Service;
use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\PromoCode;
use App\Entity\Refund;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnDecisionEnum;
use App\Enumeration\ProductReturnReasonEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Repository\OrderItemRepository;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\ProductReturnItemRepository;
use App\Repository\ProductReturnRepository;
use App\Service\StoreCreditService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\Registry as WorkflowRegistry;


final class ProductReturnService
{
  public function __construct(
    private EntityManagerInterface $entityManagerInterface,
    private OrderRepository $orderRepository,
    private UniqUidGenerator $uniqUidGenerator,
    private ProductReturnItemRepository $productReturnItemRepository,
    private OrderItemRepository $orderItemRepository,
    private WorkflowRegistry $workflowRegistry,
    private PromoCodeService $promoCodeService,
    private StoreCreditService $storeCreditService,
    private InventoryService $inventoryService,
    private RefundService $refundService,
    private ProductReturnRepository $productReturnRepository,
    private ProductRepository $productRepository,
  ) {
  }

  /**
   * Assigns a driver to collect each initiated return that has no collection assignment yet,
   * or whose pickups were all refused. Returns that are unknown, not initiated or already
   * assigned are skipped.
   *
   * @param array<int, array{uid?: string}> $returns
   */
  public function batchAssignReturnCollection(array $returns, User $driver, \DateTime $scheduledFor): int
  {
    $processed = 0;
    foreach ($returns as $returnData) {
      $return = $this->productReturnRepository->findOneBy(['uid' => $returnData['uid'] ?? null]);
      if (!$return || $return->getStatus() !== ProductReturnStatusEnum::INITIATED->value) {
        continue;
      }
      $alreadyAssigned = $return->getAssignDeliveries()->exists(
        fn (int $key, AssignDelivery $assignment): bool => $assignment->getType() === AssignDelivery::TYPE_RETURN_COLLECTION
          && true !== $assignment->isReturnDenied()
      );
      if ($alreadyAssigned) {
        continue;
      }

      $assignment = new AssignDelivery();
      $assignment->setType(AssignDelivery::TYPE_RETURN_COLLECTION);
      $assignment->setDriver($driver);
      $assignment->setIsStarted(false);
      $assignment->setIsCompleted(false);
      $assignment->setDeliveryPin((string) random_int(100000, 999999));
      $assignment->setScheduledFor($scheduledFor);
      $return->addAssignDelivery($assignment);

      $this->entityManagerInterface->persist($assignment);
      $processed++;
    }
    $this->entityManagerInterface->flush();

    return $processed;
  }

  /** Days after delivery during which a return can be opened, on the storefront or by an admin. */
  public const RETURN_WINDOW_DAYS = 5;

  /** Inspection control (ProductReturnItem.itemControls) saying the item is the one on the order. */
  public const ITEM_MATCH_CONTROL = 'item_match';

  /**
   * Whether an admin can open a return on this order, and what is left to return.
   * The same rules as initiateReturn(): a delivered order, within RETURN_WINDOW_DAYS of delivery,
   * with at least one unit not already claimed by another return.
   *
   * @return array{eligible: bool, reason: ?string, email: string, deliveredAt: ?\DateTimeInterface, returnWindowEndsAt: ?\DateTimeInterface, acceptStoreCredit: bool, items: list<array{id: int, title: string, image: string, variant: string, quantity: int, returnedQuantity: int, availableQuantity: int}>}
   */
  public function getReturnEligibility(Order $order): array
  {
    $deliveredAt = $order->getDeliveredAt();
    $windowEndsAt = $deliveredAt ? (clone $deliveredAt)->modify(sprintf('+%d days', self::RETURN_WINDOW_DAYS)) : null;

    $items = [];
    foreach ($order->getProducts() as $orderItem) {
      $variant = $orderItem->getVariant();
      $variantImage = (is_array($variant) && !empty($variant['image']) && is_string($variant['image'])) ? $variant['image'] : null;
      $quantity = (int) ($orderItem->getQuantity() ?? 0);
      $returned = $this->returnedQuantityForItem($orderItem);
      $items[] = [
        'id' => (int) $orderItem->getId(),
        'title' => $orderItem->getProduct()?->getTitle() ?? '',
        'image' => $variantImage ?? $orderItem->getProduct()?->getCoverImage() ?? '',
        'variant' => $orderItem->getVariantAndSizeLabel() ?? '',
        'quantity' => $quantity,
        'returnedQuantity' => $returned,
        'availableQuantity' => max(0, $quantity - $returned),
      ];
    }

    $reason = null;
    if ($order->getStatus() !== OrderStatusEnum::DELIVERED->value) {
      $reason = 'only_delivered_orders_allowed';
    } elseif (!$deliveredAt) {
      $reason = 'order_not_delivered';
    } elseif (new \DateTime() > $windowEndsAt) {
      $reason = 'return_window_expired';
    } elseif ([] === array_filter($items, static fn (array $item): bool => $item['availableQuantity'] > 0)) {
      $reason = 'nothing_left_to_return';
    }

    return [
      'eligible' => null === $reason,
      'reason' => $reason,
      'email' => (string) $order->getEmail(),
      'deliveredAt' => $deliveredAt,
      'returnWindowEndsAt' => $windowEndsAt,
      // Store credit goes to an account, so guest orders can only be refunded.
      'acceptStoreCredit' => null !== $order->getCustomer(),
      'items' => $items,
    ];
  }

  /**
   * Opens a return. $createdBy is the admin who opened it for the customer (null on the storefront);
   * every rule is the same either way.
   */
  public function initiateReturn(array $requestData, ?User $createdBy = null): ProductReturn
  {
    $order = $this->orderRepository->findOneBy(['uid' => $requestData['orderNumber'] ?? null]);

    if (!$order) {
      throw new \InvalidArgumentException('order_not_found');
    }

    if ($order->getStatus() !== OrderStatusEnum::DELIVERED->value) {
      throw new \InvalidArgumentException('only_delivered_orders_allowed');
    }

    $deliveredAt = $order->getDeliveredAt();
    if (!$deliveredAt) {
      throw new \InvalidArgumentException('order_not_delivered');
    }
    $returnWindow = (clone $deliveredAt)->modify(sprintf('+%d days', self::RETURN_WINDOW_DAYS));
    if (new \DateTime() > $returnWindow) {
      throw new \InvalidArgumentException('return_window_expired');
    }

    if (empty($requestData['email'])) {
      throw new \InvalidArgumentException('email_is_required');
    }

    if ($order->getEmail() !== $requestData['email']) {
      throw new \InvalidArgumentException('email_mismatch');
    }

    if (!in_array($requestData['resolution'] ?? '', [ProductReturn::STORE_CREDIT, ProductReturn::REFUND], true)) {
      throw new \InvalidArgumentException('invalid_resolution');
    }

    $lines = $requestData['items'] ?? null;
    if (!is_array($lines) || count($lines) === 0) {
      throw new \InvalidArgumentException('return_items_are_required');
    }

    if ($requestData['resolution'] === ProductReturn::STORE_CREDIT && !$order->getCustomer()) {
      throw new \InvalidArgumentException('store_credit_not_available_for_guest_order');
    }

    $return = new ProductReturn();
    $return->setReturnOrder($order);
    $return->setEmail($requestData['email']);
    $return->setRefundtype($requestData['resolution']);
    $return->setAdditionalDetails($requestData['message'] ?? null);
    $return->setUid($this->uniqUidGenerator->generateUniqueUid(ProductReturn::class));
    $return->setStatus(ProductReturnStatusEnum::INITIATED->value);
    $return->setCreatedBy($createdBy);

    // Requested quantity per order item within THIS request (guards duplicates).
    $requestedPerItem = [];
    foreach ($lines as $line) {
      $itemId = $line['itemId'] ?? null;
      if (!$itemId) {
        throw new \InvalidArgumentException('item_is_required');
      }

      $orderItem = $this->orderItemRepository->find($itemId);
      if (!$orderItem) {
        throw new \InvalidArgumentException('item_not_found');
      }

      if ($orderItem->getCurrentOrder()?->getUid() !== $order->getUid()) {
        throw new \InvalidArgumentException('item_does_not_belong_to_order');
      }

      if (isset($requestedPerItem[$itemId])) {
        throw new \InvalidArgumentException('duplicate_item_in_request');
      }

      $quantity = (int) ($line['quantity'] ?? 0);
      if ($quantity < 1) {
        throw new \InvalidArgumentException('invalid_return_quantity');
      }

      if (empty($line['reason'])) {
        throw new \InvalidArgumentException('return_reason_is_required');
      }

      $availableQuantity = ($orderItem->getQuantity() ?? 0) - $this->returnedQuantityForItem($orderItem);
      if ($quantity > $availableQuantity) {
        throw new \InvalidArgumentException('return_quantity_exceeds_available');
      }

      $requestedPerItem[$itemId] = $quantity;

      $returnItem = new ProductReturnItem();
      $returnItem->setOrderItem($orderItem);
      $returnItem->setQuantity($quantity);
      $returnItem->setReason($line['reason']);
      $return->addReturnItem($returnItem);
    }

    $this->entityManagerInterface->persist($return);
    $this->entityManagerInterface->flush();

    foreach ($return->getReturnItems() as $returnItem) {
      $product = $returnItem->getOrderItem()?->getProduct();
      if (null !== $product) {
        $this->productRepository->incrementReturnCount($product, (int) $returnItem->getQuantity());
      }
    }

    return $return;
  }

  /**
   * Total units of an order item already claimed by a return, whatever the return's status
   * (initiated, collected or completed), so a unit can never be returned and refunded twice.
   * Only lines an admin rejected free their quantity.
   */
  public function returnedQuantityForItem(OrderItem $orderItem): int
  {
    $total = 0;
    foreach ($this->productReturnItemRepository->findBy(['orderItem' => $orderItem]) as $returnItem) {
      if ($returnItem->getDecision() !== ProductReturnDecisionEnum::REJECTED->value) {
        $total += $returnItem->getQuantity() ?? 0;
      }
    }

    return $total;
  }

  /**
   * A return is "whole" when its lines cover every order item at full quantity.
   */
  public function isWholeReturn(ProductReturn $return): bool
  {
    $order = $return->getReturnOrder();
    if (!$order) {
      return false;
    }

    $returnedPerItem = [];
    foreach ($return->getReturnItems() as $returnItem) {
      $itemId = $returnItem->getOrderItem()?->getId();
      if ($itemId !== null) {
        $returnedPerItem[$itemId] = ($returnedPerItem[$itemId] ?? 0) + ($returnItem->getQuantity() ?? 0);
      }
    }

    foreach ($order->getProducts() as $orderItem) {
      $itemId = $orderItem->getId();
      if ($itemId === null || ($returnedPerItem[$itemId] ?? 0) < ($orderItem->getQuantity() ?? 0)) {
        return false;
      }
    }

    return count($returnedPerItem) > 0;
  }

  public function updateReturnItemStatus(ProductReturnItem $item, array $inpectionResult, User $inpectedBy): ProductReturnItem
  {
    $this->assertItemsVerified($item->getProductReturn());
    $condition = $inpectionResult['condition'] ?? null;
    if ($condition !== null) {
      $item->setItemCondition($condition);
    }
    $controls = $inpectionResult['controls'] ?? null;
    if (count($controls) > 0) {
      $item->setItemControls($controls);
    }
    $item->setInspectedBy($inpectedBy);
    $item->setInspectedAt(new \DateTime());

    $this->entityManagerInterface->persist($item);
    $this->entityManagerInterface->flush();

    return $item;
  }

  public function addReturnNote(ProductReturn $return, string $note): ProductReturn
  {
    $return->setReturnNote($note);

    $this->entityManagerInterface->persist($return);
    $this->entityManagerInterface->flush();

    return $return;
  }

  public function approveReturnItem(ProductReturnItem $item, User $approvedBy): ProductReturnItem
  {
    $this->assertItemsVerified($item->getProductReturn());
    $item->setDecision(ProductReturnDecisionEnum::APPROVED->value);
    $item->setDecidedBy($approvedBy);
    $item->setDecidedAt(new \DateTime());

    $this->entityManagerInterface->persist($item);
    $this->entityManagerInterface->flush();

    return $item;
  }

  public function rejectReturnItem(ProductReturnItem $item, User $rejectedBy): ProductReturnItem
  {
    $this->assertItemsVerified($item->getProductReturn());
    $item->setDecision(ProductReturnDecisionEnum::REJECTED->value);
    $item->setDecidedBy($rejectedBy);
    $item->setDecidedAt(new \DateTime());

    $this->entityManagerInterface->persist($item);
    $this->entityManagerInterface->flush();

    return $item;
  }

  /**
   * Assigns a driver to bring a rejected item back to the customer. The item must have
   * been collected (the return is no longer initiated) and can only be sent back once.
   * The assignment is linked to the return too, so the driver gets the order address.
   */
  public function sendBackReturnItem(ProductReturnItem $item, User $driver, \DateTime $scheduledFor): AssignDelivery
  {
    $return = $item->getProductReturn();
    if (!$return || $return->getStatus() === ProductReturnStatusEnum::INITIATED->value) {
      throw new \LogicException('item_not_collected');
    }
    if ($item->getDecision() !== ProductReturnDecisionEnum::REJECTED->value) {
      throw new \LogicException('item_not_rejected');
    }
    if ($item->findRedelivery() !== null) {
      throw new \LogicException('item_already_sent_back');
    }

    $assignment = new AssignDelivery();
    $assignment->setType(AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM);
    $assignment->setDriver($driver);
    $assignment->setIsStarted(false);
    $assignment->setIsCompleted(false);
    $assignment->setDeliveryPin((string) random_int(100000, 999999));
    $assignment->setScheduledFor($scheduledFor);
    $return->addAssignDelivery($assignment);
    $item->addAssignDelivery($assignment);

    $this->entityManagerInterface->persist($assignment);
    $this->entityManagerInterface->flush();

    return $assignment;
  }

  /**
   * Closes a collected return and gives the money back (store credit or gateway refund).
   *
   * For a gateway refund, the Refund row is written and the gateway called BEFORE the return
   * is marked completed: if the gateway refuses or its outcome is unknown, the exception
   * propagates and the return stays `collected` (the failed attempt stays on record).
   */
  public function completeReturn(ProductReturn $return, User $completedBy): ProductReturn
  {
    if ($return->getStatus() === ProductReturnStatusEnum::INITIATED->value) {
      return $this->closeRefusedReturn($return, $completedBy);
    }

    $productReturnWorkflow = $this->workflowRegistry->get($return, 'product_return');
    if (!$productReturnWorkflow->can($return, 'complete_return')) {
      throw new \LogicException('cannot_complete_return');
    }
    $this->assertItemsVerified($return);

    $order = $return->getReturnOrder();
    $breakdown = $this->getRefundBreakdown($return);
    $totalToBeRefunded = $breakdown['items'] + $breakdown['shipping'];

    if ($return->getRefundType() === ProductReturn::STORE_CREDIT && $totalToBeRefunded > 0 && !$order->getCustomer()) {
      throw new \LogicException('store_credit_requires_customer_account');
    }

    $existingRefund = null;
    foreach ($return->getRefunds() as $refund) {
      if ($refund->isActive()) {
        $existingRefund = $refund;
      }
    }
    if ($existingRefund && $existingRefund->getStatus() === Refund::STATUS_NEEDS_ATTENTION) {
      throw new \LogicException('refund_needs_reconciliation');
    }

    // An accepted refund already exists when a previous completion reached the gateway but
    // failed afterwards: finish closing the return without refunding twice.
    if ($return->getRefundType() === ProductReturn::REFUND && $totalToBeRefunded > 0 && !$existingRefund) {
      $payment = $this->refundService->findRefundablePayment($order);
      if (!$payment) {
        throw new \LogicException('no_refundable_payment_for_order');
      }

      // Tax is not added to what the customer pays (Paystack is charged Order::orderPrice =
      // items after discount + shipping), so there is no extra tax to give back.
      $this->refundService->refundProductReturn(
        $return,
        $payment,
        $completedBy,
        $breakdown['items'],
        $breakdown['shipping'],
        0,
      );
    }

    // Status, store credit and inventory are committed together or not at all.
    $this->entityManagerInterface->wrapInTransaction(function () use ($return, $productReturnWorkflow, $totalToBeRefunded, $completedBy, $order): void {
      // Lock the return row (SELECT ... FOR UPDATE) and reload its status, then re-check:
      // a concurrent completion (double click, retry) waits here until the first one commits,
      // then sees `completed` and stops, so store credit and inventory are never applied twice.
      $this->entityManagerInterface->refresh($return, LockMode::PESSIMISTIC_WRITE);
      if (!$productReturnWorkflow->can($return, 'complete_return')) {
        throw new \LogicException('cannot_complete_return');
      }

      $productReturnWorkflow->apply($return, 'complete_return');
      $return->setTotalToBeRefunded($totalToBeRefunded);
      $return->setCompletedAt(new \DateTime());
      $return->setCompletedBy($completedBy);

      if ($return->getRefundType() === ProductReturn::STORE_CREDIT && $totalToBeRefunded > 0) {
        $this->storeCreditService->addStoreCredit($order->getCustomer(), $totalToBeRefunded, $completedBy, $return);
      }

      // Update inventory for returned items.
      foreach ($return->getReturnItems() as $item) {
        if ($item->getDecision() === ProductReturnDecisionEnum::APPROVED->value) {
          $this->inventoryService->updateInventoryForReturnItem($item);
        }
      }
      $this->entityManagerInterface->persist($return);
    });

    return $return;
  }

  /**
   * The customer brought the parcel to the facility instead of handing it to a driver. Every
   * returned item must be accounted for: an item whose order line has a serial number needs that
   * exact number (case and surrounding spaces ignored), any other item needs `received: true`.
   * Only when every item checks out is the return marked collected; it then follows the usual
   * inspection and refund flow.
   *
   * @param mixed $items list of {id: int, serialNumber?: string, received?: bool}
   *
   * A driver pickup still open for the return (scheduled or started, not refused) is cancelled:
   * the parcel is already here, so it is removed from the driver's run. Refused pickups are kept,
   * since they are the driver's report.
   *
   * @throws \InvalidArgumentException return_items_check_required, serial_number_mismatch, item_not_received
   * @throws \LogicException           return_cannot_be_marked_collected
   */
  public function collectAtFacility(ProductReturn $return, mixed $items, User $collectedBy): ProductReturn
  {
    $productReturnWorkflow = $this->workflowRegistry->get($return, 'product_return');
    if (!$productReturnWorkflow->can($return, 'collect_return')) {
      throw new \LogicException('return_cannot_be_marked_collected');
    }

    $this->assertItemsMatch($return, $items);

    $this->entityManagerInterface->wrapInTransaction(function () use ($return, $productReturnWorkflow, $collectedBy): void {
      $this->entityManagerInterface->refresh($return, LockMode::PESSIMISTIC_WRITE);
      if (!$productReturnWorkflow->can($return, 'collect_return')) {
        throw new \LogicException('return_cannot_be_marked_collected');
      }
      $productReturnWorkflow->apply($return, 'collect_return');
      $now = new \DateTime();
      $return->markCollectedAtFacility($collectedBy, $now);
      $return->markItemsVerified($collectedBy, $now);
      $this->tickItemMatch($return);
      foreach ($return->getAssignDeliveries()->toArray() as $assignment) {
        if (AssignDelivery::TYPE_RETURN_COLLECTION === $assignment->getType()
          && true !== $assignment->isCompleted()
          && true !== $assignment->isReturnDenied()) {
          $return->removeAssignDelivery($assignment);
          $this->entityManagerInterface->remove($assignment);
        }
      }
      $this->entityManagerInterface->persist($return);
    });

    return $return;
  }

  /**
   * A driver brought the parcel back: before inspection starts, the admin checks every item with
   * the same rule as a facility collection (serial number scanned or typed, or item without one
   * confirmed). The return stays `collected`; only the check is recorded.
   *
   * @param mixed $items list of {id: int, serialNumber?: string, received?: bool}
   *
   * @throws \InvalidArgumentException return_items_check_required, serial_number_mismatch, item_not_received
   * @throws \LogicException           return_not_collected, return_items_already_verified
   */
  public function verifyCollectedItems(ProductReturn $return, mixed $items, User $verifiedBy): ProductReturn
  {
    $this->assertCanVerifyItems($return);
    $this->assertItemsMatch($return, $items);

    $this->entityManagerInterface->wrapInTransaction(function () use ($return, $verifiedBy): void {
      $this->entityManagerInterface->refresh($return, LockMode::PESSIMISTIC_WRITE);
      $this->assertCanVerifyItems($return);
      $return->markItemsVerified($verifiedBy, new \DateTime());
      $this->tickItemMatch($return);
      $this->entityManagerInterface->persist($return);
    });

    return $return;
  }

  /**
   * The serial numbers were just checked against the order, so the inspection's "item match"
   * control is ticked on every item that has one. Items without a serial number are left alone.
   */
  private function tickItemMatch(ProductReturn $return): void
  {
    foreach ($return->getReturnItems() as $returnItem) {
      if ('' === trim((string) $returnItem->getOrderItem()?->getProductSerialNumber())) {
        continue;
      }
      $controls = $returnItem->getItemControls() ?? [];
      if (!in_array(self::ITEM_MATCH_CONTROL, $controls, true)) {
        $controls[] = self::ITEM_MATCH_CONTROL;
        $returnItem->setItemControls(array_values($controls));
        $this->entityManagerInterface->persist($returnItem);
      }
    }
  }

  private function assertCanVerifyItems(ProductReturn $return): void
  {
    if ($return->getStatus() !== ProductReturnStatusEnum::COLLECTED->value) {
      throw new \LogicException('return_not_collected');
    }
    if ($return->isItemsVerified()) {
      throw new \LogicException('return_items_already_verified');
    }
  }

  /**
   * Inspection (grading, decisions, completion) only starts once the returned items were checked.
   *
   * @throws \LogicException return_items_not_verified
   */
  private function assertItemsVerified(?ProductReturn $return): void
  {
    if (null === $return || !$return->isItemsVerified()) {
      throw new \LogicException('return_items_not_verified');
    }
  }

  /**
   * Every returned item must be accounted for: an item whose order line has a serial number needs
   * that exact number (case and surrounding spaces ignored), any other item needs `received: true`.
   *
   * @throws \InvalidArgumentException return_items_check_required, serial_number_mismatch, item_not_received
   */
  private function assertItemsMatch(ProductReturn $return, mixed $items): void
  {
    $byId = [];
    foreach (is_array($items) ? $items : [] as $item) {
      $id = is_array($item) ? ($item['id'] ?? null) : null;
      if (!is_int($id) || isset($byId[$id])) {
        throw new \InvalidArgumentException('return_items_check_required');
      }
      $byId[$id] = $item;
    }
    $returnItems = $return->getReturnItems();
    if (0 === count($returnItems) || count($byId) !== count($returnItems)) {
      throw new \InvalidArgumentException('return_items_check_required');
    }

    foreach ($returnItems as $returnItem) {
      $given = $byId[(int) $returnItem->getId()] ?? null;
      if (null === $given) {
        throw new \InvalidArgumentException('return_items_check_required');
      }
      $expected = trim((string) $returnItem->getOrderItem()?->getProductSerialNumber());
      if ('' !== $expected) {
        $serial = is_string($given['serialNumber'] ?? null) ? trim($given['serialNumber']) : '';
        if (0 !== strcasecmp($serial, $expected)) {
          throw new \InvalidArgumentException('serial_number_mismatch');
        }
      } elseif (true !== ($given['received'] ?? null)) {
        throw new \InvalidArgumentException('item_not_received');
      }
    }
  }

  /**
   * Closes a return a driver couldn't collect (pickup refused) once the customer had
   * ProductReturn::REFUSED_PICKUP_CLOSE_DELAY_DAYS to bring the parcel to the facility and didn't.
   * Nothing came back, so no refund, no store credit and no inventory change.
   */
  private function closeRefusedReturn(ProductReturn $return, User $completedBy): ProductReturn
  {
    $availableAt = $return->getRefusedCloseAvailableAt();
    if (null === $availableAt) {
      throw new \LogicException('cannot_complete_return');
    }
    if ($availableAt > new \DateTimeImmutable()) {
      throw new \LogicException('refusal_waiting_period_not_over');
    }
    if ($return->hasPendingPickup()) {
      throw new \LogicException('return_pickup_pending');
    }

    $productReturnWorkflow = $this->workflowRegistry->get($return, 'product_return');
    $this->entityManagerInterface->wrapInTransaction(function () use ($return, $productReturnWorkflow, $completedBy): void {
      // Same lock and re-check as completeReturn(), against a concurrent close.
      $this->entityManagerInterface->refresh($return, LockMode::PESSIMISTIC_WRITE);
      if (!$productReturnWorkflow->can($return, 'close_refused_return')) {
        throw new \LogicException('cannot_complete_return');
      }

      $productReturnWorkflow->apply($return, 'close_refused_return');
      $return->setTotalToBeRefunded(0);
      $return->setCompletedAt(new \DateTime());
      $return->setCompletedBy($completedBy);
      $this->entityManagerInterface->persist($return);
    });

    return $return;
  }

  /**
   * Amount owed to the customer for the approved lines of a return.
   *
   * - Items: unit price x approved quantity, minus the promo code discount on that line
   *   (see lineDiscountCalculator()). Promo code rules are not re-evaluated.
   * - Shipping: only refunded for defective items. When the whole order comes back with at least
   *   one defective item, the full shipping fee is refunded. On a partial return, the shipping fee
   *   is split equally across every unit of the order and each approved defective unit gets its share.
   */
  public function getTotalToBeRefunded(ProductReturn $return): int
  {
    $breakdown = $this->getRefundBreakdown($return);

    return $breakdown['items'] + $breakdown['shipping'];
  }

  /**
   * getTotalToBeRefunded() split by component, each rounded up separately (XOF has no
   * minor unit) so the parts always add up to the total recorded on the Refund.
   *
   * @return array{items: int, shipping: int}
   */
  public function getRefundBreakdown(ProductReturn $return): array
  {
    $none = ['items' => 0, 'shipping' => 0];
    $order = $return->getReturnOrder();
    if (!$order) {
      return $none;
    }

    // Subtotal the discount was spread over (shipping excluded) and total units in the order.
    $orderSubtotal = 0;
    $orderUnits = 0;
    foreach ($order->getProducts() as $orderItem) {
      $quantity = $orderItem->getQuantity() ?? 0;
      $orderSubtotal += ($orderItem->getUnitPrice() ?? 0) * $quantity;
      $orderUnits += $quantity;
    }
    if ($orderSubtotal <= 0 || $orderUnits === 0) {
      return $none;
    }

    $lineDiscount = $this->lineDiscountCalculator($order, $orderSubtotal);
    $shippingFee = max((float) ($order->getShippingFee() ?? 0), 0);

    $itemsRefund = 0;
    $defectiveUnits = 0;
    foreach ($return->getReturnItems() as $item) {
      if ($item->getDecision() !== ProductReturnDecisionEnum::APPROVED->value) {
        continue;
      }
      $orderItem = $item->getOrderItem();
      if (!$orderItem) {
        continue;
      }

      $quantity = $item->getQuantity() ?? 0;
      $lineTotal = ($orderItem->getUnitPrice() ?? 0) * $quantity;
      $itemsRefund += $lineTotal - min($lineDiscount($lineTotal), $lineTotal);

      if ($item->getReason() === ProductReturnReasonEnum::DEFECTIVE->value) {
        $defectiveUnits += $quantity;
      }
    }

    $shippingRefund = 0;
    if ($shippingFee > 0 && $defectiveUnits > 0) {
      $shippingRefund = $this->isWholeOrderBeingRefunded($return)
        ? $shippingFee
        : min($shippingFee, $shippingFee / $orderUnits * $defectiveUnits);
    }

    // ceil to the highest integer since XOF has no minor units.
    return [
      'items' => (int) ceil($itemsRefund),
      'shipping' => (int) ceil($shippingRefund),
    ];
  }

  /**
   * Returns a function giving the discount to deduct from a returned line of $lineTotal.
   *
   * The promo code used on the order is the reference (codes are immutable, see PromoCodeService::terminate()).
   * Its rules are not re-checked: the order used it, so its discount applies.
   * - percentage code: the code's percentage of the line.
   * - fixed code: the fixed amount split across the order by line value.
   * - code no longer found (orders from before codes became immutable): the discount saved on the
   *   order, split by line value.
   *
   * @return callable(float): float
   */
  private function lineDiscountCalculator(Order $order, float $orderSubtotal): callable
  {
    if (!$order->getPromoCode()) {
      return static fn(float $lineTotal): float => 0.0;
    }

    $promoCode = $this->promoCodeService->getOrderPromoCode($order);
    $value = max((float) ($promoCode?->getDiscount() ?? 0), 0.0);

    if ($promoCode && $promoCode->getType() === PromoCode::TYPE_PERCENTAGE) {
      $rate = min($value, 100.0) / 100;

      return static fn(float $lineTotal): float => $lineTotal * $rate;
    }

    $orderDiscount = $promoCode ? $value : max((float) ($order->getDiscount() ?? 0), 0.0);
    $share = min($orderDiscount, $orderSubtotal) / $orderSubtotal;

    return static fn(float $lineTotal): float => $lineTotal * $share;
  }

  public function isWholeOrderBeingRefunded(ProductReturn $return): bool
  {
    $order = $return->getReturnOrder();

    // Total quantity ordered per order item
    $orderedQuantities = [];
    foreach ($order->getProducts() as $orderItem) {
      $orderedQuantities[spl_object_id($orderItem)] = $orderItem->getQuantity();
    }

    if (!$orderedQuantities) {
      return false;
    }

    // Approved quantity per order item
    $returnedQuantities = [];
    foreach ($return->getReturnItems() as $returnItem) {
      if ($returnItem->getDecision() !== ProductReturnDecisionEnum::APPROVED->value) {
        continue;
      }
      $key = spl_object_id($returnItem->getOrderItem());
      $returnedQuantities[$key] = ($returnedQuantities[$key] ?? 0) + $returnItem->getQuantity();
    }

    foreach ($orderedQuantities as $key => $quantity) {
      if (($returnedQuantities[$key] ?? 0) < $quantity) {
        return false;
      }
    }

    return true;
  }
}
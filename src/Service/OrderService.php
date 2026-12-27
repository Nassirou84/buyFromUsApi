<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AssignDelivery;
use App\Entity\Basket;
use App\Entity\Courrier;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderProcessed;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Message\DriverDeliveryScheduledMessage;
use App\Message\OrderCancelledMessage;
use App\Message\OrderConfirmationMessage;
use App\Message\OrderDeliveryScheduledMessage;
use App\Message\OrderShippedMessage;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\UserRepository;
use App\Service\GcsUploaderService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Workflow\Registry as WorkflowRegistry;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

final class OrderService
{
    // A refused return pickup must say why in more than a word.
    private const MIN_DENIED_REASON_LENGTH = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TokenStorageInterface $tokenService,
        private UniqUidGenerator $uniqUidGenerator,
        private PromoCodeService $promoCodeService,
        private MessageBusInterface $messageBusInterface,
        private CardValidator $cardValidator,
        private OrderRepository $orderRepository,
        private UserRepository $userRepository,
        private int $expressShippingCost,
        private string $expressShippingDuration,
        private CurrencyProvider $currencyProvider,
        private GcsUploaderService $gcsUploaderService,
        private WorkflowRegistry $workflowRegistry,
        private CacheInterface $cache,
        private StoreCreditService $storeCreditService,
        private DealService $dealService,
        private ProductRepository $productRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function createOrder(Order $order): Order
    {
        if (!$this->tokenService->getToken()) {
            throw new Exception('Utilisateur non authentifié.');
        }
        $currentUser = $this->tokenService->getToken()->getUser();
        if (!$currentUser instanceof \App\Entity\User) {
            throw new Exception('Utilisateur non authentifié.');
        }
        $order->setCustomer($currentUser);
        $order->setUid($this->uniqUidGenerator->generateUniqueUid(Order::class));

        $this->entityManager->persist($order);
        $this->entityManager->flush();

        return $order;
    }

    public function cancelOrder(Order $order): Order
    {
        if (OrderStatusEnum::CANCELLED->value === $order->getStatus()) {
            throw new Exception('order_already_cancelled');
        }
        $user = $this->tokenService->getToken()?->getUser();
        if (!$user instanceof User || $order->getCustomer() !== $user) {
            throw new Exception('not_authorized_to_cancel_order');
        }

        $this->applyCancellation($order);

        try {
            $this->sendOrderCancelledMessage($order, null);
        } catch (Throwable $e) {
            $this->logger->error('Order {uid} cancelled, but the cancellation email failed: {message}', [
                'uid' => $order->getUid(),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }

        return $order;
    }

    /** Whether the order workflow still allows cancelling the order (checked before any refund). */
    public function canCancel(Order $order): bool
    {
        return $this->workflowRegistry->get($order, 'order')->can($order, 'cancel_order');
    }

    /**
     * Applies the "cancel_order" workflow transition and the stock-side bookkeeping (cancel
     * count per product). Public so OrderCancellationService (the admin cancel-with-refund/
     * credit flow) can reuse it without OrderService depending on RefundService, which would
     * create a circular service reference (RefundService -> PaystackService -> OrderService).
     */
    public function applyCancellation(Order $order): void
    {
        $workflow = $this->workflowRegistry->get($order, 'order');
        if (!$workflow->can($order, 'cancel_order')) {
            throw new Exception('order_cannot_be_cancelled');
        }
        $workflow->apply($order, 'cancel_order');

        $this->entityManager->persist($order);
        $this->entityManager->flush();

        foreach ($order->getProducts() as $orderItem) {
            $product = $orderItem->getProduct();
            if (null !== $product) {
                $this->productRepository->incrementCancelCount($product, (int) $orderItem->getQuantity());
            }
        }
    }

    /** Public for the same reason as applyCancellation() above. */
    public function sendOrderCancelledMessage(Order $order, ?string $refundInfo): void
    {
        $items = [];
        foreach ($order->getProducts() as $item) {
            $product = $item->getProduct();
            $items[] = [
                'IMAGE' => $this->resolveItemImageUrl($product, $item->getVariant()),
                'TITLE' => $product?->getTitle(),
                'QUANTITY' => $item->getQuantity(),
            ];
        }

        $this->messageBusInterface->dispatch(
            new OrderCancelledMessage(
                $order->getUid(),
                $order->getEmail(),
                $order->getFullName(),
                (new \DateTime())->format('d-m-Y'),
                $refundInfo,
                $items,
            )
        );
    }

    public function placeNewOrder(
        array $shippingAddress,
        Basket $basket,
        string $paymentMethod,
        array $paymentDetails,
        ?string $promoCode = null,
    ): Order {
        $user = null;
        $token = $this->tokenService->getToken();
        if ($token) {
            $user = $token->getUser();
        }

        $basketTotal = $basket->getTotalAmount();
        $totalAmount = $basketTotal;
        $discountAmount = 0;
        $taxAmount = ceil($totalAmount * $this->currencyProvider->getTaxRate());
        $promoCodeApplicable = $promoCode && $this->promoCodeService->checkPromoCode($promoCode, $basket);
        if ($promoCodeApplicable) {
            $totalAmount = $this->promoCodeService->amountAfterDiscount($promoCode, $basket);
            $discountAmount = $basketTotal - $totalAmount;
        }

        $isPaymentValid = in_array($paymentMethod, ['credit_card', 'wave-money', 'cod'], true);

        if ($isPaymentValid && 'credit_card' === $paymentMethod) {
            $isPaymentValid = [] === $this->cardValidator->validateCard($paymentDetails);
        }

        if (!$isPaymentValid) {
            throw new Exception('Invalid payment method or payment failed.');
        }

        $transactionId = 'txn_' . bin2hex(random_bytes(16));

        // Everything below is wrapped in one transaction so that a failure
        // partway through (e.g. while persisting order items) rolls back the
        // promo code usage too, instead of leaving it permanently consumed
        // with no order to show for it.
        [$order, $paymentTransaction, $orderItems, $shippingCost] = $this->entityManager->wrapInTransaction(
            function () use ($promoCodeApplicable, $promoCode, $basket, $shippingAddress, $totalAmount, $discountAmount, $taxAmount, $paymentMethod, $transactionId, $user, ) {
                // Only consume the promo code once payment has been validated, so a
                // rejected/invalid payment never burns a single-use code.
                if ($promoCodeApplicable) {
                    $this->promoCodeService->markAsUsed($promoCode, $basket);
                }

                return $this->persistOrder(
                    $shippingAddress,
                    $basket,
                    $totalAmount,
                    $discountAmount,
                    $taxAmount,
                    $paymentMethod,
                    $transactionId,
                    $user,
                );
            }
        );

        $this->sendOrderConfirmationMessage(
            $order,
            $paymentTransaction,
            $orderItems,
            $discountAmount,
            $order->getOrderPrice(),
            $basketTotal,
            $taxAmount,
            $shippingCost,
            $shippingAddress
        );

        return $order;
    }

    /**
     * Lightweight order creation for the Paystack checkout flow: the order is created up front
     * with a PENDING status and isPaidSuccessfully = false, before the customer is redirected to
     * pay. It only persists the order and its items from the basket — no Payment entity is created,
     * no confirmation email is sent and the basket is left untouched; all of that happens later,
     * once Paystack confirms the payment.
     *
     * Totals are computed from each item's current variant-aware unit price (so the selected variant's
     * price is respected), the promo code discount is applied on that same subtotal, and the stored
     * orderPrice is the discounted subtotal plus shipping. The promo code is validated but NOT marked
     * as used here (it must only be consumed once payment succeeds).
     *
     * A logged-in customer's store credit is applied right away (debited, with a CreditTrail
     * entry) so it can't be spent twice; Order::getAmountDue() is what Paystack has to collect.
     * Guests never use store credit, even when their email matches an account. The credit is
     * given back by cleanupFailedOrder() / markOrderAsFailed() if the order is never paid.
     */
    public function createPendingOrder(
        array $shippingAddress,
        Basket $basket,
        ?string $promoCode = null,
        ?string $idempotencyKey = null,
    ): Order {
        $user = $this->tokenService->getToken()?->getUser();

        // Subtotal from the current variant-aware unit price of each line, so the price actually
        // charged for the selected variant is what the totals are built on.
        // Lines bought at a deal price take no promo code on top: the code only discounts the others.
        $subtotal = 0.0;
        $promoEligibleSubtotal = 0.0;
        foreach ($basket->getBasketItems() as $item) {
            $lineTotal = $item->getUnitPrice() * $item->getQuantity();
            $subtotal += $lineTotal;
            if (null === $item->getDealItem()) {
                $promoEligibleSubtotal += $lineTotal;
            }
        }

        $discountAmount = 0.0;
        $promoCodeApplicable = $promoCode && $promoEligibleSubtotal > 0 && $this->promoCodeService->checkPromoCode($promoCode, $basket);
        if ($promoCodeApplicable) {
            $discountAmount = $this->promoCodeService->discountedAmountForAmount($promoCode, $promoEligibleSubtotal);
        }
        $totalAfterDiscount = $subtotal - $discountAmount;

        // Keep the applied promo code on the order so it can be consumed once Paystack
        // confirms the payment; the discount is already reflected in the totals above.
        $appliedPromoCode = $promoCodeApplicable ? $promoCode : null;

        $taxAmount = ceil($subtotal * $this->currencyProvider->getTaxRate());

        $isExpressShipping = 'express' === ($shippingAddress['shippingOption'] ?? null);
        $shippingCost = $isExpressShipping ? $this->expressShippingCost : 0;

        $order = new Order();
        $order->setStreet($shippingAddress['street'] ?? '');
        $order->setCity($shippingAddress['city'] ?? '');
        $order->setCountry('Ivory Coast');
        $order->setAccessToken(bin2hex(random_bytes(32)));
        $order->setSuite($shippingAddress['suite'] ?? '');
        $order->setState($shippingAddress['state'] ?? '');
        $order->setFullName($shippingAddress['fullName'] ?? '');
        $order->setEmail($shippingAddress['email'] ?? '');
        $order->setPhone($shippingAddress['phone'] ?? '');
        $uid = $this->uniqUidGenerator->generateUniqueUid(Order::class);
        $order->setUid($uid);
        // Stable, one-time reference for this order; reused on every retry so Paystack
        // dedupes the charge by reference.
        $order->setPaystackReference(sprintf('flot_%s_%s', $uid, bin2hex(random_bytes(6))));
        // The checkout idempotency lock (unique column): a concurrent/retried attempt
        // with the same key collides here and reuses this order instead of charging again.
        $order->setIdempotencyKey($idempotencyKey);
        $order->setIsPriority($isExpressShipping);
        $order->setShippingFee($shippingCost);
        $order->setEstimatedDeliveryAt(
            $isExpressShipping
            ? (new \DateTime())->modify('+' . $this->expressShippingDuration)
            : (new \DateTime())->modify('+15 days'),
        );
        $order->setDiscount(round($discountAmount, 1));
        $order->setTaxes($taxAmount);
        $order->setOrderPrice($totalAfterDiscount + $shippingCost);
        $order->setStatus(OrderStatusEnum::PENDING->value);
        $order->setIsPaidSuccessfully(false);
        $order->setPromoCode($appliedPromoCode);
        // Delivery point picked on the map / from the device location, when the
        // storefront sends one. Out-of-range or non-numeric values are dropped.
        $order->setLat($this->normalizeCoordinate($shippingAddress['lat'] ?? null, 90.0));
        $order->setLng($this->normalizeCoordinate($shippingAddress['lng'] ?? null, 180.0));

        if ($user instanceof User) {
            $order->setCustomer($user);
        } else {
            $foundUser = $this->userRepository->findOneBy(['email' => $shippingAddress['email'] ?? null]);
            if ($foundUser) {
                $order->setCustomer($foundUser);
            }
        }

        // One transaction: if the order insert fails (e.g. the idempotency key is taken),
        // the store credit debit is rolled back with it.
        $this->entityManager->wrapInTransaction(function () use ($order, $basket, $user): void {
            $this->entityManager->persist($order);

            foreach ($basket->getBasketItems() as $item) {
                $orderItem = new OrderItem();
                $orderItem->setCurrentOrder($order);
                $orderItem->setProduct($item->getProduct());
                $orderItem->setQuantity($item->getQuantity());
                $orderItem->setUnitPrice($item->getUnitPrice());
                $orderItem->setDealItem($item->getDealItem());
                $orderItem->setVariant($item->getVariant());
                $orderItem->setSize($item->getSize());
                $orderItem->setStatus(OrderItem::STATUS_PENDING);
                $this->entityManager->persist($orderItem);
                // Keep the inverse side in sync so $order->getProducts() is populated in
                // memory. The saved-card inline charge finalizes in this same request and
                // reads the items straight off this instance (no fresh reload like verify).
                $order->addProduct($orderItem);
            }

            // Only the authenticated customer's own credit, never an account matched by email.
            if ($user instanceof User) {
                $this->storeCreditService->applyToOrder($user, $order);
            }

            $this->entityManager->flush();
        });

        return $order;
    }

    /**
     * A latitude/longitude from the checkout payload as the DECIMAL string Doctrine
     * stores (8 decimals), or null when missing, not numeric or beyond ±$max.
     */
    private function normalizeCoordinate(mixed $value, float $max): ?string
    {
        if (!is_numeric($value)) {
            return null;
        }

        $value = (float) $value;
        if (!is_finite($value) || abs($value) > $max) {
            return null;
        }

        return sprintf('%.8F', $value);
    }

    /**
     * Removes a pending order created for a Paystack checkout attempt that never reached a
     * successful payment initialization. Because createPendingOrder() deliberately leaves the
     * basket intact, retrying the checkout just builds a brand-new pending order, so the
     * abandoned one has to be cleaned up here (together with its items) instead of piling up as
     * an orphaned PENDING row that the customer could never pay for.
     *
     * As a safety guard, only still-pending, not-yet-paid orders are removed; anything already
     * paid or advanced through the workflow is left untouched.
     */
    public function cleanupFailedOrder(Order $order): void
    {
        if ($order->isPaidSuccessfully() || OrderStatusEnum::PENDING->value !== $order->getStatus()) {
            return;
        }

        $this->entityManager->wrapInTransaction(function () use ($order): void {
            // Lock and re-check: a concurrent verify/webhook may have just paid it, and two
            // aborts must not both give the store credit back.
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);
            if ($order->isPaidSuccessfully() || OrderStatusEnum::PENDING->value !== $order->getStatus()) {
                return;
            }

            $this->storeCreditService->releaseFromOrder($order);

            // OrderItem uses orphanRemoval, but remove the lines explicitly so the cleanup does not
            // rely on cascade behaviour and leaves no dangling rows behind.
            foreach ($order->getProducts() as $orderItem) {
                $this->entityManager->remove($orderItem);
            }

            $this->entityManager->remove($order);
            $this->entityManager->flush();
        });
    }

    /**
     * Cleans up the PENDING order left behind when a customer aborts a Paystack
     * checkout (closes the payment window without paying), identified by its uid.
     * The actual guard lives in cleanupFailedOrder(): only a still-pending,
     * not-yet-paid order and its items are removed, so a paid or advanced order is
     * never touched. Returns true when an order was removed, false when there was
     * nothing to clean up (unknown uid, or an order past the pending stage).
     */
    public function abortPendingOrder(string $orderUid): bool
    {
        $order = $this->orderRepository->findOneBy(['uid' => $orderUid]);
        if (null === $order) {
            return false;
        }

        $willRemove = !$order->isPaidSuccessfully()
            && OrderStatusEnum::PENDING->value === $order->getStatus();

        $this->cleanupFailedOrder($order);

        return $willRemove;
    }

    /**
     * Caches the Paystack hosted-checkout authorization_url on the order so an
     * idempotent replay of /initialize-payment can resume the same modal.
     */
    public function attachAuthorizationUrl(Order $order, string $authorizationUrl): void
    {
        $order->setAuthorizationUrl($authorizationUrl);
        $this->entityManager->persist($order);
        $this->entityManager->flush();
    }

    public function markOrderAsFailed(string $orderUid): void
    {
        $order = $this->orderRepository->findOneBy(['uid' => $orderUid]);
        if (null === $order) {
            return;
        }
        $this->entityManager->wrapInTransaction(function () use ($order): void {
            $order->setIsPaymentFailed(true);
            // The order won't be fulfilled: give the applied store credit back.
            if (!$order->isPaidSuccessfully()) {
                $this->storeCreditService->releaseFromOrder($order);
            }
            $this->entityManager->persist($order);
            $this->entityManager->flush();
        });
    }

    public function confirmOrderAsPaid(string $orderUid): Order
    {
        $order = $this->orderRepository->findOneBy(['uid' => $orderUid]);
        if ($order && !$order->isPaidSuccessfully()) {
            $order->setStatus(OrderStatusEnum::PLACED->value);
            $order->setIsPaidSuccessfully(true);
            $this->entityManager->persist($order);
            $this->entityManager->flush();
            // Paid once: the units bought at a deal price now count against its quantity limit,
            // and each ordered product's orderCount counts the units just bought.
            foreach ($order->getProducts() as $orderItem) {
                $dealItem = $orderItem->getDealItem();
                if (null !== $dealItem) {
                    $this->dealService->recordSale($dealItem, (int) $orderItem->getQuantity());
                }
                $product = $orderItem->getProduct();
                if (null !== $product) {
                    $this->productRepository->incrementOrderCount($product, (int) $orderItem->getQuantity());
                }
            }
        }
        return $order;
    }

    /**
     * @return array{0: Order, 1: Payment, 2: array, 3: float|int}
     */
    private function persistOrder(
        array $shippingAddress,
        Basket $basket,
        float $totalAmount,
        float $discountAmount,
        float $taxAmount,
        string $paymentMethod,
        string $transactionId,
        ?\Symfony\Component\Security\Core\User\UserInterface $user,
    ): array {
        // Creating a new order entity and setting its properties
        $order = new Order();
        $order->setStreet($shippingAddress['street'] ?? '');
        $order->setCity($shippingAddress['city'] ?? '');
        $order->setCountry('Ivory Coast');
        $order->setAccessToken(bin2hex(random_bytes(32)));
        $order->setSuite($shippingAddress['suite'] ?? '');
        $order->setState($shippingAddress['state'] ?? '');
        $order->setFullName($shippingAddress['fullName'] ?? '');
        $order->setEmail($shippingAddress['email'] ?? '');
        $order->setPhone($shippingAddress['phone'] ?? '');
        $isExpressShipping = $shippingAddress['shippingOption'] == 'express';
        if ($isExpressShipping) {
            $totalAmount += $this->expressShippingCost;
            $shippingCost = $this->expressShippingCost;
            $order->setEstimatedDeliveryAt((new \DateTime())->modify('+' . $this->expressShippingDuration));
            $order->setShippingFee($shippingCost);
        } else {
            $shippingCost = 0;
            $order->setShippingFee($shippingCost);
            $order->setEstimatedDeliveryAt((new \DateTime())->modify('+3 weeks'));
        }
        $order->setUid($this->uniqUidGenerator->generateUniqueUid(Order::class));
        $order->setIsPriority($isExpressShipping);
        $order->setDiscount(round($discountAmount, 1));
        $order->setTaxes($taxAmount);
        $order->setOrderPrice($totalAmount);
        $order->setStatus(OrderStatusEnum::PLACED->value);

        if ($user instanceof User) {
            $order->setCustomer($user);
        } else {
            $userFromEmail = $shippingAddress['email'] ?? null;
            $foundUser = $this->userRepository->findOneBy(['email' => $userFromEmail]);
            if ($foundUser) {
                $order->setCustomer($foundUser);
            }
        }
        $this->entityManager->persist($order);

        //Saving order items
        $items = $basket->getBasketItems();
        $orderItems = [];
        foreach ($items as $item) {
            $product = $item->getProduct();

            $orderItem = new OrderItem();
            $orderItem->setCurrentOrder($order);
            $orderItem->setProduct($product);
            $orderItem->setQuantity($item->getQuantity());
            $orderItem->setUnitPrice($item->getUnitPrice());
            $orderItem->setVariant($item->getVariant());
            $orderItem->setSize($item->getSize());
            $orderItem->setStatus(OrderItem::STATUS_PENDING);
            $this->entityManager->persist($orderItem);
            $orderItems[] = [
                'IMAGE_URL' => $this->resolveItemImageUrl($product, $item->getVariant()),
                'NAME' => $product->getTitle(),
                'VARIANT' => $item->getVariantAndSizeLabel(),
                'QUANTITY' => $item->getQuantity(),
                'PRICE' => $item->getUnitPrice(),
                'SKU' => 'PR-' . $product->getId(),
            ];
        }

        //Saving payment transaction
        $paymentTransaction = new Payment();
        $paymentTransaction->setUserOrder($order);
        $paymentTransaction->setPaymentMethod($paymentMethod);
        $paymentTransaction->setTransactionId($transactionId);
        $paymentTransaction->setStatus(Payment::STATUS_COMPLETED);
        $paymentTransaction->setCurrencyCode('XOF');
        $paymentTransaction->setAmount($totalAmount);
        $paymentTransaction->setTaxedAmount($taxAmount);
        if ($paymentMethod === 'cod') {
            $paymentTransaction->setStatus(Payment::STATUS_PENDING);
        }
        if ($paymentMethod === 'credit_card') {
            $paymentTransaction->setStatus(Payment::STATUS_COMPLETED);
            $paymentTransaction->setPaymentCard('...4641');
        }
        if ($paymentMethod === 'wave-money') {
            $paymentTransaction->setStatus(Payment::STATUS_COMPLETED);
            $paymentTransaction->setMobileMoney('...4641');
        }
        $this->entityManager->persist($paymentTransaction);
        $this->entityManager->flush();

        return [$order, $paymentTransaction, $orderItems, $shippingCost];
    }

    public function sendOrderConfirmationMessage(Order $order, Payment $payment, $items, $discountAmount, $totalAmount, $subTotal, $taxAmount, $shippingCost, $shippingAddress, ): void
    {
        // Payment::paymentMethod holds the Paystack channel for gateway payments.
        $paymentType = match ($payment->getPaymentMethod()) {
            Payment::PAYMENT_METHOD_CARD => 'Carte bancaire',
            Payment::PAYMENT_METHOD_MOBILE_MONEY => 'Mobile Money',
            Payment::PAYMENT_METHOD_STORE_CREDIT => 'Crédit boutique',
            default => 'Autre',
        };

        $this->messageBusInterface->dispatch(
            new OrderConfirmationMessage(
                $order->getUid(),
                $shippingAddress['email'],
                $order->getFullName(),
                $payment->getTransactionId(),
                $order->getEstimatedDeliveryAt()->format('d-m-Y'),
                $order->isPriority() ? 'Express' : 'Standard',
                $totalAmount,
                $taxAmount,
                $subTotal,
                $shippingCost,
                $discountAmount,
                $payment->getStatus(),
                $items,
                $shippingAddress,
                $paymentType,
                $order->getAccessToken(),
                $payment->getPaymentLast4()
            )
        );
    }

    /**
     * Image shown for an order line in the confirmation email: the selected variant's own
     * image when it has one, falling back to the product cover image otherwise.
     *
     * @param array<string, mixed>|null $variant
     */
    private function resolveItemImageUrl(?Product $product, ?array $variant): ?string
    {
        $storedVariant = $product?->findVariant($variant);
        $image = $storedVariant['image'] ?? $variant['image'] ?? null;

        return is_string($image) && '' !== trim($image) ? $image : $product?->getCoverImage();
    }

    public function resendOrderConfirmation(Order $order): void
    {
        $payment = $order->getPayments()[0] ?? null;
        if (null === $payment) {
            throw new \InvalidArgumentException('No payment found for this order');
        }

        $this->sendOrderConfirmation($order, $payment);
    }

    /**
     * Builds the confirmation email data from a (already paid/placed) order and its payment,
     * then dispatches the OrderConfirmationMessage. Used both by the manual resend flow and
     * by the Paystack checkout once a payment has been verified, where the freshly created
     * Payment is passed in explicitly rather than read back off the order's lazy collection.
     */
    public function sendOrderConfirmation(Order $order, Payment $payment): void
    {
        $items = [];
        $subTotal = 0;
        foreach ($order->getProducts() as $item) {
            $product = $item->getProduct();
            $items[] = [
                'IMAGE_URL' => $this->resolveItemImageUrl($product, $item->getVariant()),
                'NAME' => $product?->getTitle(),
                'VARIANT' => $item->getVariantAndSizeLabel(),
                'QUANTITY' => $item->getQuantity(),
                'PRICE' => $item->getUnitPrice(),
                'SKU' => 'PR-' . $product?->getUid(),
            ];
            $subTotal += $item->getUnitPrice() * $item->getQuantity();
        }

        // The order's own email column is only populated from the checkout shipping
        // form; orders placed by a logged-in customer may have it blank, so fall back
        // to the customer account email before giving up.
        $recipientEmail = $order->getEmail();
        if (null === $recipientEmail || '' === $recipientEmail) {
            $recipientEmail = $order->getCustomer()?->getEmail();
        }
        if (null === $recipientEmail || false === filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('No valid recipient email for this order');
        }

        $shippingAddress = [
            'email' => $recipientEmail,
            'fullName' => $order->getFullName(),
            'street' => $order->getStreet(),
            'suite' => $order->getSuite(),
            'city' => $order->getCity(),
            'state' => $order->getState(),
            'phone' => $order->getPhone(),
        ];

        $this->sendOrderConfirmationMessage(
            $order,
            $payment,
            $items,
            $order->getDiscount() ?? 0,
            $order->getOrderPrice(),
            $subTotal,
            $order->getTaxes() ?? 0,
            $order->getShippingFee() ?? 0,
            $shippingAddress
        );
    }

    public function assignPreviousOrderToUser(User $user): void
    {
        $email = $user->getEmail();
        $previousOrders = $this->orderRepository->findBy(['email' => $email]);
        foreach ($previousOrders as $previousOrder) {
            $previousOrder->setCustomer($user);
            $this->entityManager->persist($previousOrder);
        }
        $this->entityManager->flush();
    }

    public function editOrderDetails(Order $order, array $data): Order
    {
        if (isset($data['street']) && isset($data['city']) && isset($data['state'])) {
            $order->setStreet($data['street']);
            $order->setCity($data['city']);
            $order->setState($data['state']);
            if (isset($data['suite'])) {
                $order->setSuite($data['suite']);
            }
            $order->setFullName($data['fullName'] ?? $order->getFullName());
            $order->setPhone($data['phone'] ?? $order->getPhone());
            $this->entityManager->persist($order);
            $this->entityManager->flush();

            return $order;
        } else {
            throw new \InvalidArgumentException('Missing required address fields');
        }
    }

    public function addNoteToOrder(Order $order, string $note): void
    {
        if ('' === trim($note)) {
            throw new \InvalidArgumentException('note_cannot_be_empty');
        }
        $order->setFulfillmentNote($note);
        $this->entityManager->persist($order);
        $this->entityManager->flush();
    }

    public function markAsProcessed(Order $order, array $data, array $files): OrderProcessed
    {
        $workflow = $this->workflowRegistry->get($order, 'order');
        if ($workflow->can($order, 'processed_order')) {
            $orderProcessed = new OrderProcessed();
            $orderProcessed->setCurrentOrder($order);
            if (isset($data['seller'])) {
                $orderProcessed->setSeller($data['seller']);
            }
            if (isset($data['totalUsdAmount'])) {
                $orderProcessed->setTotalUsdAmount(
                    floatval($data['totalUsdAmount'])
                );
            }
            if (isset($data['sellerOrderReference'])) {
                $orderProcessed->setSellerOrderReference($data['sellerOrderReference']);
            }
            if (isset($data['processingNote'])) {
                $orderProcessed->setProcessingNote($data['processingNote']);
            }
            $orderProcessed->setProcessedAt(new \DateTime());

            if (isset($files['receipt'])) {
                $url = $this->gcsUploaderService->uploadOrderProcessingImage($files['receipt'], $order->getUid());
                $orderProcessed->setReceipt($url);
            } else {
                throw new \InvalidArgumentException('receipt_cannot_be_empty');
            }

            $workflow->apply($order, 'processed_order');
            $order->setUpdatedAt(new \DateTime());

            $this->entityManager->persist($orderProcessed);
            $this->entityManager->flush();

            return $orderProcessed;
        } else {
            throw new \LogicException('order_cannot_be_processed');
        }
    }

    /**
     * Adds one or many tracking numbers to the order's current OrderProcessed.
     * Must be called after the order is processed and before it is marked in transit.
     *
     * @param array<string, mixed> $data
     */
    public function addTrackingNumbers(Order $order, array $data): OrderProcessed
    {
        $orderProcessed = $order->getOrderProcesseds()->last();
        if (!$orderProcessed instanceof OrderProcessed) {
            throw new \LogicException('order_not_processed');
        }

        $trackingNumbers = $data['trackingNumbers'] ?? null;
        if (!is_array($trackingNumbers) || 0 === count($trackingNumbers)) {
            throw new \InvalidArgumentException('trackingNumbers_are_required');
        }

        foreach ($trackingNumbers as $entry) {
            $trackingNumber = is_array($entry) ? ($entry['trackingNumber'] ?? null) : null;
            $carrierName = is_array($entry) ? ($entry['carrierName'] ?? null) : null;
            if (
                !is_string($trackingNumber) || '' === trim($trackingNumber)
                || !is_string($carrierName) || '' === trim($carrierName)
            ) {
                throw new \InvalidArgumentException('each_tracking_number_requires_trackingNumber_and_carrierName');
            }
            $orderProcessed->addTrackingNumber([
                'trackingNumber' => trim($trackingNumber),
                'carrierName' => trim($carrierName),
            ]);
        }

        $order->setUpdatedAt(new \DateTime());
        $this->entityManager->persist($orderProcessed);
        $this->entityManager->flush();

        return $orderProcessed;
    }

    public function markAsInTransit(Order $order, array $data, array $files): OrderProcessed
    {
        $workflow = $this->workflowRegistry->get($order, 'order');
        if ($workflow->can($order, 'ship_order')) {

            $orderProcessed = $order->getOrderProcesseds()->last();
            if (!$orderProcessed instanceof OrderProcessed) {
                throw new \LogicException('order_not_processed');
            }
            if (empty($orderProcessed->getTrackingNumbers())) {
                throw new \InvalidArgumentException('tracking_numbers_required_before_in_transit');
            }
            $orderProcessed->setShippedFromUsaAt(new \DateTime());

            $courrierRepository = $this->entityManager->getRepository(Courrier::class);

            if (!isset($data['carrier'], $data['shippingCost'])) {
                throw new \InvalidArgumentException('carrier_and_shippingCost_are_required');
            }
            $courrier = $courrierRepository->find($data['carrier']);
            if (!$courrier) {
                throw new \InvalidArgumentException('invalid_carrier');
            }
            $orderProcessed->setCourrier($courrier);
            $orderProcessed->setShippingCost(floatval($data['shippingCost']));
            if (isset($files['shippingReceipt'])) {
                $url = $this->gcsUploaderService->uploadOrderProcessingImage($files['shippingReceipt'], $order->getUid());
                $orderProcessed->setShippingReceipt($url);
            }
            if (isset($data['shippingNote'])) {
                $orderProcessed->setShippingNote($data['shippingNote']);
            }

            $workflow->apply($order, 'ship_order');
            $order->setUpdatedAt(new \DateTime());

            $this->entityManager->persist($orderProcessed);
            $this->entityManager->flush();

            $this->sendOrderShippedMessage($order, $orderProcessed);

            return $orderProcessed;
        } else {
            throw new \LogicException('order_cannot_be_marked_in_transit');
        }
    }

    /**
     * Dispatches the "order shipped" email once the order has left the facility, with just
     * enough to recognise the order (reference, items): no carrier, tracking number, address
     * or payment details, the customer tracks it with their order number instead.
     */
    private function sendOrderShippedMessage(Order $order, OrderProcessed $orderProcessed): void
    {
        $items = [];
        foreach ($order->getProducts() as $item) {
            $product = $item->getProduct();
            $items[] = [
                'IMAGE' => $this->resolveItemImageUrl($product, $item->getVariant()),
                'TITLE' => $product?->getTitle(),
                'VARIANT' => $item->getVariantAndSizeLabel(),
                'QUANTITY' => $item->getQuantity(),
            ];
        }

        $this->messageBusInterface->dispatch(
            new OrderShippedMessage(
                $order->getUid(),
                $order->getEmail(),
                $order->getFullName(),
                (string) $orderProcessed->getShippedFromUsaAt()?->format('d-m-Y'),
                (string) $order->getEstimatedDeliveryAt()?->format('d-m-Y'),
                $items,
            )
        );
    }

    /**
     * Confirms one parcel has arrived at the facility by matching the last 4
     * characters of the submitted tracking number against the order's stored
     * tracking numbers. Each matching parcel is stamped with an "arrivedAt".
     * The order only transitions to ARRIVED_IN_FACILITY once every stored
     * tracking number has been confirmed.
     *
     * @param array<string, mixed> $data
     */
    public function markAsArrivedInFacility(Order $order, array $data): OrderProcessed
    {
        $workflow = $this->workflowRegistry->get($order, 'order');
        if (!$workflow->can($order, 'arrived_in_facility')) {
            throw new \LogicException('order_cannot_be_marked_arrived_in_facility');
        }

        $orderProcessed = $order->getOrderProcesseds()->last();
        if (!$orderProcessed instanceof OrderProcessed) {
            throw new \LogicException('order_not_processed');
        }

        $trackingNumber = $data['trackingNumber'] ?? null;
        if (!is_string($trackingNumber) || '' === trim($trackingNumber)) {
            throw new \InvalidArgumentException('trackingNumber_is_required');
        }
        $submittedLastFour = substr(trim($trackingNumber), -4);

        $trackingNumbers = $orderProcessed->getTrackingNumbers();
        if (!is_array($trackingNumbers) || 0 === count($trackingNumbers)) {
            throw new \LogicException('order_has_no_tracking_numbers');
        }

        // Match the first not-yet-confirmed parcel whose last 4 digits match.
        $matchedIndex = null;
        foreach ($trackingNumbers as $index => $entry) {
            if (substr((string) $entry['trackingNumber'], -4) !== $submittedLastFour) {
                continue;
            }
            if (!empty($entry['arrivedAt'])) {
                continue;
            }
            $matchedIndex = $index;
            break;
        }

        if (null === $matchedIndex) {
            // Distinguish "no such parcel" from "already confirmed".
            foreach ($trackingNumbers as $entry) {
                if (substr((string) $entry['trackingNumber'], -4) === $submittedLastFour) {
                    throw new \InvalidArgumentException('tracking_number_already_confirmed');
                }
            }
            throw new \InvalidArgumentException('tracking_number_does_not_match');
        }

        $trackingNumbers[$matchedIndex]['arrivedAt'] = (new \DateTime())->format(\DateTimeInterface::ATOM);
        $orderProcessed->setTrackingNumbers($trackingNumbers);

        // Only transition once every parcel has been confirmed arrived.
        $allArrived = true;
        foreach ($trackingNumbers as $entry) {
            if (empty($entry['arrivedAt'])) {
                $allArrived = false;
                break;
            }
        }

        if ($allArrived) {
            $workflow->apply($order, 'arrived_in_facility');
            $orderProcessed->setCollectedAt(new \DateTime());
            if (isset($data['collectionNote'])) {
                $orderProcessed->setCollectionNote($data['collectionNote']);
            }
        }

        $order->setUpdatedAt(new \DateTime());
        $this->entityManager->persist($orderProcessed);
        $this->entityManager->flush();

        return $orderProcessed;
    }

    public function markAsOutForDelivery(Order $order): OrderProcessed
    {
        $workflow = $this->workflowRegistry->get($order, 'order');
        if ($workflow->can($order, 'out_for_delivery')) {
            $orderProcessed = $order->getOrderProcesseds()->last();

            $workflow->apply($order, 'out_for_delivery');
            $order->setUpdatedAt(new \DateTime());
            $orderProcessed->setOutForDeliveryAt(new \DateTime());

            $this->entityManager->persist($orderProcessed);
            $this->entityManager->flush();

            return $orderProcessed;
        } else {
            throw new \LogicException('order_cannot_be_marked_out_for_delivery');
        }
    }

    /**
     * Completes a driver's run once the parcel changes hands: checks the number the driver
     * typed or scanned on the parcel, the pin the recipient gives, and records who signed.
     *
     * - delivery: the number is the order uid (`orderUid`); the order moves to `delivered`.
     * - return pickup: the number is the return uid (`returnUid`); the return moves to `collected`.
     * - redelivery of a rejected return item: the number is the return uid (`returnUid`); the
     *   return keeps its status, the item's send-back state comes from this assignment.
     *
     * @param array<string, mixed> $data
     */
    public function completeDelivery(AssignDelivery $assignDelivery, array $data): AssignDelivery
    {
        if (!$assignDelivery->isStarted()) {
            throw new \LogicException('delivery_not_started');
        }

        if ($assignDelivery->isCompleted()) {
            throw new \LogicException('delivery_already_completed');
        }

        $order = null;
        $productReturn = null;
        switch ($assignDelivery->getType()) {
            case AssignDelivery::TYPE_DELIVERY:
                $order = $assignDelivery->getAssignOrder();
                if (!$order instanceof Order) {
                    throw new \LogicException('assign_delivery_has_no_order');
                }
                $this->assertSameUid($data['orderUid'] ?? null, $order->getUid(), 'order_uid_mismatch');
                break;
            case AssignDelivery::TYPE_RETURN_COLLECTION:
            case AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM:
                $productReturn = $assignDelivery->getProductReturn();
                if (!$productReturn instanceof ProductReturn) {
                    throw new \LogicException('assign_delivery_has_no_return');
                }
                $this->assertSameUid($data['returnUid'] ?? null, $productReturn->getUid(), 'return_uid_mismatch');
                break;
            default:
                throw new \InvalidArgumentException('unsupported_assign_delivery_type');
        }

        $isReturnPickup = $productReturn instanceof ProductReturn && AssignDelivery::TYPE_RETURN_COLLECTION === $assignDelivery->getType();
        $denied = true === ($data['denied'] ?? false);
        if ($denied && !$isReturnPickup) {
            throw new \InvalidArgumentException('collection_denial_not_allowed');
        }

        $collectionChecks = null;
        if ($isReturnPickup) {
            $collectionChecks = $this->readCollectionChecks($productReturn, $data['itemChecks'] ?? null, $denied);
        }

        $signedName = null;
        $collectedBy = null;
        $deniedReason = null;
        if ($denied) {
            // Nothing is handed over, so no PIN, name or collector: the driver says why instead.
            $deniedReason = is_string($data['deniedReason'] ?? null) ? trim($data['deniedReason']) : '';
            if (mb_strlen($deniedReason) < self::MIN_DENIED_REASON_LENGTH) {
                throw new \InvalidArgumentException('denied_reason_is_required');
            }
        } else {
            $deliveryPin = $data['deliveryPin'] ?? null;
            if (!is_string($deliveryPin) || '' === $deliveryPin || $deliveryPin !== $assignDelivery->getDeliveryPin()) {
                throw new \InvalidArgumentException('invalid_delivery_pin');
            }

            $signedName = $data['signedName'] ?? null;
            if (!is_string($signedName) || '' === trim($signedName)) {
                throw new \InvalidArgumentException('signedName_is_required');
            }
            $signedName = trim($signedName);

            $collectedBy = $this->normalizeCollectedBy($data['collectedBy'] ?? null);
        }

        $orderWorkflow = null;
        if ($order instanceof Order) {
            $orderWorkflow = $this->workflowRegistry->get($order, 'order');
            if (!$orderWorkflow->can($order, 'deliver_order')) {
                throw new \LogicException('order_cannot_be_marked_delivered');
            }
        }

        $returnWorkflow = null;
        if ($isReturnPickup) {
            // Checked even for a refusal: a return that was already collected cannot be refused.
            $returnWorkflow = $this->workflowRegistry->get($productReturn, 'product_return');
            if (!$returnWorkflow->can($productReturn, 'collect_return')) {
                throw new \LogicException('return_cannot_be_marked_collected');
            }
        }

        $assignDelivery->setSignedName($signedName);
        $assignDelivery->setCollectedBy($collectedBy);
        $assignDelivery->setCollectionChecks($collectionChecks);
        if ($denied) {
            $assignDelivery->setIsReturnDenied(true);
            $assignDelivery->setDeniedReason($deniedReason);
        }
        $assignDelivery->setIsCompleted(true);
        $assignDelivery->setCompletedAt(new \DateTime());
        $this->entityManager->persist($assignDelivery);

        if ($order instanceof Order) {
            $orderWorkflow->apply($order, 'deliver_order');
            $order->setUpdatedAt(new \DateTime());
            $order->setDeliveredAt(new \DateTime());
            $this->entityManager->persist($order);
        }

        if ($isReturnPickup) {
            if ($denied) {
                // The return stays initiated so a new pickup can be scheduled.
                $productReturn->setIsDeniedCollection(true);
            } else {
                $returnWorkflow->apply($productReturn, 'collect_return');
            }
            $this->entityManager->persist($productReturn);
        }

        $this->entityManager->flush();

        return $assignDelivery;
    }

    /**
     * At a return pickup the driver answers every point on every returned item. A collection needs
     * every point verified and answered; a refusal records the answers as they are. A damaged
     * answer is recorded, not refused.
     *
     * @return list<array{returnItemId: int, quantityVerified: bool, serialVerified: ?bool, reasonVerified: bool, packaging: ?string, condition: ?string}>
     */
    private function readCollectionChecks(ProductReturn $productReturn, mixed $itemChecks, bool $denied): array
    {
        $checksById = [];
        foreach (is_array($itemChecks) ? $itemChecks : [] as $check) {
            $id = is_array($check) ? ($check['id'] ?? null) : null;
            if (!is_int($id) || isset($checksById[$id])) {
                throw new \InvalidArgumentException('return_items_check_required');
            }
            $checksById[$id] = $check;
        }

        $returnItems = $productReturn->getReturnItems();
        if (count($checksById) !== count($returnItems)) {
            throw new \InvalidArgumentException('return_items_check_required');
        }

        $collectionChecks = [];
        foreach ($returnItems as $returnItem) {
            $check = $checksById[(int) $returnItem->getId()] ?? null;
            if (null === $check) {
                throw new \InvalidArgumentException('return_items_check_required');
            }

            $hasSerial = null !== $returnItem->getOrderItem()?->getProductSerialNumber();
            $quantityVerified = $check['quantityVerified'] ?? null;
            $serialVerified = $check['serialVerified'] ?? null;
            $reasonVerified = $check['reasonVerified'] ?? null;
            $packaging = $check['packaging'] ?? null;
            $condition = $check['condition'] ?? null;

            if (!is_bool($quantityVerified) || !is_bool($reasonVerified)
                || ($hasSerial ? !is_bool($serialVerified) : null !== $serialVerified)
                || (null !== $packaging && !in_array($packaging, AssignDelivery::COLLECTION_PACKAGING_VALUES, true))
                || (null !== $condition && !in_array($condition, AssignDelivery::COLLECTION_CONDITION_VALUES, true))) {
                throw new \InvalidArgumentException('invalid_return_item_check');
            }

            $allVerified = $quantityVerified && $reasonVerified && (!$hasSerial || $serialVerified) && null !== $packaging && null !== $condition;
            if (!$denied && !$allVerified) {
                throw new \InvalidArgumentException('return_items_not_verified');
            }

            $collectionChecks[] = [
                'returnItemId' => (int) $returnItem->getId(),
                'quantityVerified' => $quantityVerified,
                'serialVerified' => $serialVerified,
                'reasonVerified' => $reasonVerified,
                'packaging' => $packaging,
                'condition' => $condition,
            ];
        }

        return $collectionChecks;
    }

    /**
     * The driver types or scans the number on the parcel: it must be the expected uid,
     * ignoring case and surrounding spaces.
     */
    private function assertSameUid(mixed $given, ?string $expected, string $error): void
    {
        if (!is_string($given) || null === $expected || 0 !== strcasecmp(trim($given), $expected)) {
            throw new \InvalidArgumentException($error);
        }
    }

    private function normalizeCollectedBy(mixed $collectedBy): string
    {
        if (!is_string($collectedBy)) {
            throw new \InvalidArgumentException('collectedBy_is_required');
        }

        $normalized = strtolower(str_replace([' ', '_'], '', trim($collectedBy)));

        return match ($normalized) {
            'customer', 'self' => AssignDelivery::COLLECTED_BY_SELF,
            'someoneelse', 'other' => AssignDelivery::COLLECTED_BY_SOMEONE_ELSE,
            default => throw new \InvalidArgumentException('invalid_collectedBy_value'),
        };
    }

    public function getAdminSummary(): array
    {
        // 5 minutes, the shortest of the figures inside: each figure keeps its own cache (some for
        // hours), so this only bounds how stale the quick-moving counts can get. The key is versioned
        // so a copy cached with older fields isn't served.
        return $this->cache->get('admin_summary_v4', function (ItemInterface $item) {
            $item->expiresAfter(5 * 60);

            return $this->computeAdminSummary();
        });
    }

    private function computeAdminSummary(): array
    {
        $yesterday = new \DateTime('yesterday');
        // cache the yesterday orders count for 5 hours
        $yesterdayOrdersCount = $this->cache->get('yesterday_orders_count', function (ItemInterface $item) use ($yesterday) {
            $item->expiresAfter(5 * 3600);

            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->where('o.createdAt >= :yesterday')
                ->andWhere('o.createdAt < :today')
                ->setParameter('yesterday', $yesterday->format('Y-m-d 00:00:00'))
                ->setParameter('today', (new \DateTime())->format('Y-m-d 00:00:00'))
                ->getQuery()
                ->getSingleScalarResult();
        });

        // day before yesterday orders count for 5 hours
        $dayBeforeYesterday = new \DateTime('2 days ago');
        $dayBeforeYesterdayOrdersCount = $this->cache->get('day_before_yesterday_orders_count', function (ItemInterface $item) use ($dayBeforeYesterday) {
            $item->expiresAfter(5 * 3600);

            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->where('o.createdAt >= :dayBeforeYesterday')
                ->andWhere('o.createdAt < :yesterday')
                ->setParameter('dayBeforeYesterday', $dayBeforeYesterday->format('Y-m-d 00:00:00'))
                ->setParameter('yesterday', (new \DateTime('yesterday'))->format('Y-m-d 00:00:00'))
                ->getQuery()
                ->getSingleScalarResult();
        });

        // cache the priority orders awaiting count for 5 min
        $priorityOrdersAwaitingCount = $this->cache->get('priority_orders_awaiting_count', function (ItemInterface $item) {
            $item->expiresAfter(5 * 60);

            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.isPriority = :priority')
                ->andWhere('o.status = :status')
                ->setParameter('status', 'placed')
                ->setParameter('priority', 1)
                ->getQuery()
                ->getSingleScalarResult();
        });

        // cache the orders in transit count for 5 min
        $ordersInTransitCount = $this->cache->get('orders_in_transit_count', function (ItemInterface $item) {
            $item->expiresAfter(5 * 60);

            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.status = :status')
                ->setParameter('status', 'in_transit')
                ->getQuery()
                ->getSingleScalarResult();
        });

        // cache the new placed orders count for 5 min
        $newPlacedOrdersCount = $this->cache->get('new_placed_orders_count', function (ItemInterface $item) {
            $item->expiresAfter(5 * 60);

            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.status = :status')
                ->setParameter('status', 'placed')
                ->getQuery()
                ->getSingleScalarResult();
        });

        // Every order except delivered and cancelled ones (shown on the sidebar), cached for 5 min.
        $notDeliveredOrdersCount = $this->cache->get('not_delivered_orders_count_v2', function (ItemInterface $item) {
            $item->expiresAfter(5 * 60);

            return (int) $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.status IS NULL OR o.status NOT IN (:closed)')
                ->setParameter('closed', [OrderStatusEnum::DELIVERED->value, OrderStatusEnum::CANCELLED->value])
                ->getQuery()
                ->getSingleScalarResult();
        });

        // Orders per status, for the counts on the orders page's status filters. Every status is
        // listed, with 0 when none. Cached for 5 min.
        $statusCounts = $this->cache->get('order_status_counts', function (ItemInterface $item): array {
            $item->expiresAfter(5 * 60);

            $counts = array_fill_keys(array_map(static fn (OrderStatusEnum $s): string => $s->value, OrderStatusEnum::cases()), 0);
            $rows = $this->orderRepository->createQueryBuilder('o')
                ->select('o.status AS status', 'COUNT(o.id) AS total')
                ->andWhere('o.status IS NOT NULL')
                ->groupBy('o.status')
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $counts[(string) $row['status']] = (int) $row['total'];
            }

            return $counts;
        });

        // cache the orders awaiting delivery count for 5 min
        $ordersAwaitingDeliveryCount = $this->cache->get('orders_awaiting_delivery_count', function (ItemInterface $item) {
            $item->expiresAfter(5 * 60);

            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.status = :status')
                ->setParameter('status', 'out_for_delivery')
                ->getQuery()
                ->getSingleScalarResult();
        });

        // cache the lifetime orders count for 2 hours
        $lifetimeOrders = $this->cache->get('lifetime_orders', function (ItemInterface $item) {
            $item->expiresAfter(2 * 3600);
            return $this->orderRepository->count();
        });

        $lifetimeDeliveredOrders = $this->cache->get('lifetime_delivered_orders', function (ItemInterface $item) {
            $item->expiresAfter(5 * 3600);
            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.status = :status')
                ->setParameter('status', 'delivered')
                ->getQuery()
                ->getSingleScalarResult();
        });

        $yesterdayDeliveredOrders = $this->cache->get('yesterday_delivered_orders', function (ItemInterface $item) {
            $item->expiresAfter(5 * 3600);
            $yesterday = new \DateTime('yesterday');
            return $this->orderRepository->createQueryBuilder('o')
                ->select('COUNT(o.id)')
                ->andWhere('o.status = :status')
                ->andWhere('o.createdAt >= :yesterday')
                ->andWhere('o.createdAt < :today')
                ->setParameter('status', 'delivered')
                ->setParameter('yesterday', $yesterday->format('Y-m-d 00:00:00'))
                ->setParameter('today', (new \DateTime('today'))->format('Y-m-d 00:00:00'))
                ->getQuery()
                ->getSingleScalarResult();
        });

        return ['yesterdayOrders' => $yesterdayOrdersCount, 'priorityOrdersAwaiting' => $priorityOrdersAwaitingCount, 'ordersInTransit' => $ordersInTransitCount, 'ordersAwaitingDelivery' => $ordersAwaitingDeliveryCount, 'lifetimeOrders' => $lifetimeOrders, 'dayBeforeYesterdayOrders' => $dayBeforeYesterdayOrdersCount, 'lifetimeDeliveredOrders' => $lifetimeDeliveredOrders, 'yesterdayDeliveredOrders' => $yesterdayDeliveredOrders, 'newPlacedOrders' => $newPlacedOrdersCount, 'notDeliveredOrders' => $notDeliveredOrdersCount, 'statusCounts' => $statusCounts];
    }

    public function batchAssignDelivery(array $orders, User $deliveryPerson, \DateTime $scheduledDeliveryAt): int
    {
        $processed = 0;
        $assigned = [];
        foreach ($orders as $orderData) {
            $order = $this->orderRepository->findOneBy(['uid' => $orderData['uid']]);
            if ($order && $order->getStatus() === OrderStatusEnum::OUT_FOR_DELIVERY->value) {
                $pin = random_int(100000, 999999);
                $orderAssign = new AssignDelivery();
                $orderAssign->setAssignOrder($order);
                $orderAssign->setDriver($deliveryPerson);
                $orderAssign->setIsStarted(false);
                $orderAssign->setIsCompleted(false);
                $orderAssign->setDeliveryPin((string) $pin);
                $orderAssign->setScheduledFor($scheduledDeliveryAt);

                $this->entityManager->persist($orderAssign);
                $this->entityManager->persist($order);
                $assigned[] = ['order' => $order, 'pin' => (string) $pin];
                $processed++;
            }
        }
        $this->entityManager->flush();

        foreach ($assigned as $entry) {
            $this->sendOrderDeliveryScheduledMessage($entry['order'], $entry['pin'], $scheduledDeliveryAt);
        }

        if ($processed > 0) {
            $this->messageBusInterface->dispatch(new DriverDeliveryScheduledMessage(
                $deliveryPerson->getEmail(),
                $deliveryPerson->getFullName(),
                $processed,
                $scheduledDeliveryAt->format('d-m-Y'),
            ));
        }

        return $processed;
    }

    /**
     * Dispatches the "delivery scheduled" email once an order is handed to a driver, with the
     * scheduled date and the delivery pin the driver will ask for before handing the order over.
     */
    private function sendOrderDeliveryScheduledMessage(Order $order, string $pin, \DateTime $scheduledDeliveryAt): void
    {
        $items = [];
        foreach ($order->getProducts() as $item) {
            $product = $item->getProduct();
            $items[] = [
                'IMAGE' => $this->resolveItemImageUrl($product, $item->getVariant()),
                'TITLE' => $product?->getTitle(),
                'VARIANT' => $item->getVariantAndSizeLabel(),
                'QUANTITY' => $item->getQuantity(),
            ];
        }

        $this->messageBusInterface->dispatch(
            new OrderDeliveryScheduledMessage(
                $order->getUid(),
                $order->getEmail(),
                $order->getFullName(),
                $scheduledDeliveryAt->format('d-m-Y'),
                $pin,
                $items,
            )
        );
    }
}
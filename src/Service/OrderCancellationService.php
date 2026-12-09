<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;
use App\Entity\Payment;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use Exception;
use Psr\Log\LoggerInterface;
use Throwable;

use function implode;
use function in_array;
use function sprintf;

/**
 * Admin-initiated order cancellation. When the customer paid anything, the admin must choose how
 * they get it back: a refund to their payment method or store credit. Kept out of OrderService:
 * RefundService depends on PaystackService, which depends on OrderService, so OrderService
 * depending on RefundService directly would create a circular service reference.
 */
final class OrderCancellationService
{
    public const RESOLUTION_REFUND = 'refund';
    public const RESOLUTION_CREDIT = 'credit';

    private const CURRENCY = 'XOF';
    private const SETTLED_PAYMENT_STATUSES = [Payment::STATUS_SUCCESS, Payment::STATUS_COMPLETED];

    public function __construct(
        private OrderService $orderService,
        private RefundService $refundService,
        private StoreCreditService $storeCreditService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What the customer paid and how the admin can give it back, for the cancel dialog:
     * - gatewayAmount: refundable through Paystack (card / mobile money), the only part a refund can send back
     * - creditAmount: paid otherwise (store credit spent on the order, or a payment method without
     *   automated refund); it always goes back as store credit, whichever resolution is chosen
     * - resolutions: what the admin may choose; resolutionRequired: whether they must (anything was paid).
     *
     * @return array{gatewayAmount: int, creditAmount: int, totalAmount: int, currency: string, resolutions: list<string>, resolutionRequired: bool}
     */
    public function options(Order $order): array
    {
        $payment = $this->refundService->findRefundablePayment($order);
        $gateway = null !== $payment ? $this->refundService->getRefundableAmount($payment) : 0;

        $credit = 0;
        if ($order->isPaidSuccessfully()) {
            // Store credit spent on a paid order (an unpaid order's is only reserved: released on cancellation).
            $credit += $order->getStoreCreditUsed();
            // Settled payments with no automated refund path (e.g. older wave-money / card records).
            foreach ($order->getPayments() as $other) {
                if ('paystack' !== $other->getPaymentProvider()
                    && Payment::PAYMENT_METHOD_STORE_CREDIT !== $other->getPaymentMethod()
                    && in_array($other->getStatus(), self::SETTLED_PAYMENT_STATUSES, true)) {
                    $credit += (int) floor((float) $other->getAmount());
                }
            }
        }

        $isRegistered = $order->getCustomer() instanceof User;
        $resolutions = [];
        // A refund sends the gateway part back; any other part still needs an account to credit.
        if ($gateway > 0 && (0 === $credit || $isRegistered)) {
            $resolutions[] = self::RESOLUTION_REFUND;
        }
        if ($gateway + $credit > 0 && $isRegistered) {
            $resolutions[] = self::RESOLUTION_CREDIT;
        }

        return [
            'gatewayAmount' => $gateway,
            'creditAmount' => $credit,
            'totalAmount' => $gateway + $credit,
            'currency' => self::CURRENCY,
            'resolutions' => $resolutions,
            'resolutionRequired' => $gateway + $credit > 0,
        ];
    }

    /**
     * Unlike OrderService::cancelOrder() (customer self-cancel), this isn't restricted to the
     * order's own customer. $resolution is required when the customer paid anything (see options()):
     * - RESOLUTION_REFUND: the Paystack part goes back to the payment method, any other part as store credit.
     * - RESOLUTION_CREDIT: everything paid goes back as store credit.
     * Store credit only reserved on an unpaid order is given back in any case.
     *
     * The cancellation email comes last: once the order is cancelled (and refunded / credited),
     * a failure to send it is logged and reported, never thrown, so the admin is not told the
     * cancellation failed and does not retry it.
     *
     * @return bool whether the customer was sent the cancellation email
     *
     * @throws Exception when the order can't be cancelled, or $resolution is missing, invalid or
     *                   not possible for this order; nothing is refunded or credited then
     */
    public function cancelOrderAsAdmin(Order $order, User $admin, ?string $resolution): bool
    {
        if (OrderStatusEnum::CANCELLED->value === $order->getStatus()) {
            throw new Exception('order_already_cancelled');
        }
        // Checked before any money moves: a refund must not go out for an order that then fails to cancel.
        if (!$this->orderService->canCancel($order)) {
            throw new Exception('order_cannot_be_cancelled');
        }
        if (null !== $resolution && !in_array($resolution, [self::RESOLUTION_REFUND, self::RESOLUTION_CREDIT], true)) {
            throw new Exception('invalid_cancellation_resolution');
        }

        $options = $this->options($order);
        if ($options['resolutionRequired'] && null === $resolution) {
            throw new Exception('cancellation_resolution_required');
        }
        if (!$options['resolutionRequired'] && null !== $resolution) {
            throw new Exception('nothing_to_refund');
        }
        if (null !== $resolution && !in_array($resolution, $options['resolutions'], true)) {
            throw new Exception(self::RESOLUTION_REFUND === $resolution && 0 === $options['gatewayAmount']
                ? 'refund_unavailable'
                : 'credit_requires_registered_customer');
        }

        $customerInfo = [];
        $creditAmount = $options['creditAmount'];
        if (self::RESOLUTION_REFUND === $resolution) {
            $payment = $this->refundService->findRefundablePayment($order);
            if (null === $payment) {
                throw new Exception('refund_unavailable');
            }
            $refund = $this->refundService->refundOrderCancellation($order, $payment, $admin);
            $customerInfo[] = sprintf(
                'Un remboursement de %d %s a été initié vers votre moyen de paiement. Il sera visible sous quelques jours ouvrés.',
                $refund->getAmount(),
                $refund->getCurrency(),
            );
        } elseif (self::RESOLUTION_CREDIT === $resolution) {
            $creditAmount += $options['gatewayAmount'];
        }

        $customer = $order->getCustomer();
        if ($creditAmount > 0 && $customer instanceof User) {
            $this->storeCreditService->addStoreCredit($customer, $creditAmount, $admin, null, $order->getUid());
            $customerInfo[] = sprintf(
                'Un crédit de %d %s a été ajouté à votre compte, utilisable sur votre prochaine commande.',
                $creditAmount,
                self::CURRENCY,
            );
        }
        if (!$order->isPaidSuccessfully()) {
            // Credit only reserved for an order that was never paid: back to the balance.
            $this->storeCreditService->releaseFromOrder($order);
        }

        $this->orderService->applyCancellation($order);

        try {
            $this->orderService->sendOrderCancelledMessage($order, [] === $customerInfo ? null : implode(' ', $customerInfo));
        } catch (Throwable $e) {
            $this->logger->error('Order {uid} cancelled, but the cancellation email failed: {message}', [
                'uid' => $order->getUid(),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            return false;
        }

        return true;
    }
}

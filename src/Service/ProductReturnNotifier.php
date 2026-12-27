<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ProductReturn;
use App\Message\NewReturnRequestMessage;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sends the customer the "return request received" email (items, resolution and the QR code the
 * driver scans at pickup), whether the return was opened on the storefront or by an admin.
 */
final class ProductReturnNotifier
{
    public function __construct(
        private readonly QrcodeGeneratorService $qrcodeGeneratorService,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return list<array{title: string, image: string, variant: string, quantity: int, reason: string}> the returned lines, as shown in the email
     */
    public function notifyInitiated(ProductReturn $return): array
    {
        $items = [];
        foreach ($return->getReturnItems() as $returnItem) {
            $orderItem = $returnItem->getOrderItem();
            $variant = $orderItem?->getVariant();
            $variantImage = (is_array($variant) && !empty($variant['image']) && is_string($variant['image']))
                ? $variant['image']
                : null;

            $items[] = [
                'title' => $orderItem?->getProduct()?->getTitle() ?? '',
                // Prefer the selected variant's image so the thumbnail matches what was bought.
                'image' => $variantImage ?? $orderItem?->getProduct()?->getCoverImage() ?? '',
                'variant' => $orderItem?->getVariantAndSizeLabel() ?? '',
                'quantity' => (int) $returnItem->getQuantity(),
                'reason' => (string) $returnItem->getReason(),
            ];
        }

        $codeQr = $this->qrcodeGeneratorService->generateHostedQrCode((string) $return->getUid());
        $this->messageBus->dispatch(new NewReturnRequestMessage(
            $return->getEmail(),
            $return->getUid(),
            $return->getReturnOrder()->getFullName(),
            $return->getReturnOrder()->getUid(),
            $return->getCreatedAt()->format('d-m-Y H:i'),
            $items,
            $return->getRefundType(),
            $return->getStatus(),
            $codeQr,
            $return->getAdditionalDetails() ?? null,
        ));

        return $items;
    }
}

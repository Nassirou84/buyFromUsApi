<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\BasketItem;
use App\Entity\User;
use App\Message\CartPriceDropMessage;
use App\Repository\BasketItemRepository;
use App\Service\MarketingEmailService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

use function max;
use function round;
use function sprintf;

/**
 * Emails users whose basket holds an item whose product has dropped below the price they added it at,
 * respecting their cart-price-drop opt-in and the type's cooldown (MarketingEmailService). Each notified
 * BasketItem is stamped so the same drop is never re-notified, independently of the per-user cooldown.
 */
#[AsCommand(name: 'app:marketing:cart-price-drop', description: 'Email users whose basket item price dropped')]
final class CartPriceDropCommand extends Command
{
    public function __construct(
        private readonly BasketItemRepository $basketItemRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $items = $this->basketItemRepository->findWithUnnotifiedPriceDrop();

        /** @var array<int, array{user: User, items: list<BasketItem>}> $groups */
        $groups = [];
        foreach ($items as $item) {
            $user = $item->getBasket()?->getUser();
            if (null === $user) {
                continue;
            }
            $userId = (int) $user->getId();
            $groups[$userId]['user'] ??= $user;
            $groups[$userId]['items'][] = $item;
        }

        $count = 0;
        foreach ($groups as $group) {
            $user = $group['user'];
            $profile = $user->getUserProfile();
            if (null === $profile) {
                continue;
            }
            if (!$profile->isCartPriceDrop()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_CART_PRICE_DROP)) {
                continue;
            }

            $maxDiscountPercent = 0;
            $payload = [];
            foreach ($group['items'] as $basketItem) {
                if ($basketItem->isPriceLocked()) {
                    // Checkout still charges priceAtAdd while the lock holds, regardless of the product's
                    // current price, so notifying now would promise a price that isn't actually applied yet.
                    continue;
                }

                $product = $basketItem->getProduct();
                $oldPrice = (float) $basketItem->getPriceAtAdd();
                $newPrice = $product?->getEffectivePriceForVariant($basketItem->getVariant(), (int) $basketItem->getQuantity());
                if (null === $newPrice || $newPrice >= $oldPrice) {
                    // No comparable price, or no real drop: skip without notifying.
                    continue;
                }

                $discountPercent = $oldPrice > 0 ? (int) round((($oldPrice - $newPrice) / $oldPrice) * 100) : 0;
                $maxDiscountPercent = max($maxDiscountPercent, $discountPercent);

                $payload[] = [
                    'title' => (string) $product->getTitle(),
                    'image' => $product->getCoverImage(),
                    'oldPrice' => $oldPrice,
                    'newPrice' => $newPrice,
                    'discountPercent' => $discountPercent,
                    'variant' => $basketItem->getVariantLabel(),
                ];

                $basketItem->setPriceDropNotifiedAt(new DateTime());
            }

            if ([] === $payload) {
                continue;
            }

            $this->em->flush();

            $this->bus->dispatch(new CartPriceDropMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                $payload,
                $maxDiscountPercent,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_CART_PRICE_DROP);
            ++$count;
        }

        $io->success(sprintf('%d cart price-drop email(s) queued.', $count));

        return Command::SUCCESS;
    }
}

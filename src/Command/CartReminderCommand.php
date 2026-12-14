<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\BasketItem;
use App\Entity\User;
use App\Message\CartReminderMessage;
use App\Repository\BasketItemRepository;
use App\Service\MarketingEmailService;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

use function sprintf;

/**
 * Emails users who left items in their basket at least 24h ago and never checked out, respecting their
 * cart-reminder opt-in and the type's cooldown (MarketingEmailService).
 */
#[AsCommand(name: 'app:marketing:cart-reminder', description: 'Email users with an abandoned basket')]
final class CartReminderCommand extends Command
{
    public function __construct(
        private readonly BasketItemRepository $basketItemRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $items = $this->basketItemRepository->findAbandonedSince(new DateTimeImmutable('-24 hours'));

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
            if (!$profile->isCartReminder()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_CART_REMINDER)) {
                continue;
            }

            $subtotal = 0.0;
            $payload = [];
            foreach ($group['items'] as $basketItem) {
                $product = $basketItem->getProduct();
                $price = $basketItem->getUnitPrice();
                $quantity = (int) $basketItem->getQuantity();
                $subtotal += $price * $quantity;
                $payload[] = [
                    'title' => (string) $product?->getTitle(),
                    'image' => $product?->getCoverImage(),
                    'price' => $price,
                    'quantity' => $quantity,
                    'variant' => $basketItem->getVariantLabel(),
                ];
            }

            $this->bus->dispatch(new CartReminderMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                $payload,
                $subtotal,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_CART_REMINDER);
            ++$count;
        }

        $io->success(sprintf('%d cart reminder(s) queued.', $count));

        return Command::SUCCESS;
    }
}

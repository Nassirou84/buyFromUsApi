<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Product;
use App\Entity\User;
use App\Entity\Wishlist;
use App\Message\WishlistReminderMessage;
use App\Repository\WishlistRepository;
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
 * Emails users whose wishlist items have sat there for at least 7 days and are still available, respecting
 * their wishlist-reminder opt-in and the type's cooldown (MarketingEmailService).
 */
#[AsCommand(name: 'app:marketing:wishlist-reminder', description: 'Email users with a stale wishlist')]
final class WishlistReminderCommand extends Command
{
    public function __construct(
        private readonly WishlistRepository $wishlistRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $wishlists = $this->wishlistRepository->findStaleSince(new DateTimeImmutable('-7 days'));

        /** @var array<int, array{user: User, items: list<Wishlist>}> $groups */
        $groups = [];
        foreach ($wishlists as $wishlist) {
            // Wishlist.user is a non-nullable join column (unlike Basket.user): every row has a real user.
            /** @var User $user */
            $user = $wishlist->getUser();
            $userId = (int) $user->getId();
            $groups[$userId]['user'] ??= $user;
            $groups[$userId]['items'][] = $wishlist;
        }

        $count = 0;
        foreach ($groups as $group) {
            $user = $group['user'];
            $profile = $user->getUserProfile();
            if (null === $profile) {
                continue;
            }
            if (!$profile->isWishlistReminder()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_WISHLIST_REMINDER)) {
                continue;
            }

            $payload = [];
            foreach ($group['items'] as $wishlistItem) {
                /** @var Product|null $product */
                $product = $wishlistItem->getProduct();
                $variant = $wishlistItem->getVariant();
                $payload[] = [
                    'title' => (string) $product?->getTitle(),
                    'image' => $product?->getCoverImage(),
                    'price' => $product?->getActualPriceForVariant($variant) ?? $wishlistItem->getPriceAtAdd(),
                    'variant' => Product::getVariantLabel($variant),
                ];
            }

            $this->bus->dispatch(new WishlistReminderMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                $payload,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_WISHLIST_REMINDER);
            ++$count;
        }

        $io->success(sprintf('%d wishlist reminder(s) queued.', $count));

        return Command::SUCCESS;
    }
}

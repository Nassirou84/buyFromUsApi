<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\Wishlist;
use App\Message\PersonalizedRecommendationsMessage;
use App\Repository\OrderRepository;
use App\Repository\UserRepository;
use App\Repository\WishlistRepository;
use App\Service\MarketingEmailService;
use App\Service\ProductSearchService;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function array_slice;
use function sprintf;

/**
 * Emails users active in the last 30 days with products similar to their most recent order item or
 * wishlist addition (whichever is newer), respecting their personalized-recommendations opt-in and the
 * type's cooldown (MarketingEmailService). Elasticsearch failures or empty results silently skip the user.
 */
#[AsCommand(name: 'app:marketing:personalized-recommendations', description: 'Email active users personalized product recommendations')]
final class PersonalizedRecommendationsCommand extends Command
{
    private const MAX_ITEMS = 4;

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly OrderRepository $orderRepository,
        private readonly WishlistRepository $wishlistRepository,
        private readonly ProductSearchService $productSearchService,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $users = $this->userRepository->findActiveSince(new DateTimeImmutable('-30 days'));

        $count = 0;
        foreach ($users as $user) {
            $profile = $user->getUserProfile();
            if (null === $profile) {
                continue;
            }
            if (!$profile->isPersonalizedRecommendations()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_PERSONALIZED_RECOMMENDATIONS)) {
                continue;
            }

            $orderItem = $this->orderRepository->findMostRecentItem($user);
            $wishlist = $this->wishlistRepository->findMostRecent($user);

            $seed = self::seedProduct($orderItem, $wishlist);
            if (null === $seed) {
                continue;
            }

            try {
                $result = $this->productSearchService->similar((int) $seed->getId(), $seed->getKeywords());
            } catch (Throwable $exception) {
                $this->logger->debug('Personalized recommendations: similar() failed.', [
                    'exception' => $exception,
                    'productId' => $seed->getId(),
                ]);
                continue;
            }

            $member = $result['member'];
            if ([] === $member) {
                continue;
            }

            $items = [];
            foreach (array_slice($member, 0, self::MAX_ITEMS) as $card) {
                $items[] = [
                    'title' => (string) ($card['title'] ?? ''),
                    'image' => $card['coverImage'] ?? null,
                    'price' => $card['dealPrice'] ?? $card['actualPrice'] ?? null,
                    'variant' => null,
                ];
            }

            $this->bus->dispatch(new PersonalizedRecommendationsMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                $items,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_PERSONALIZED_RECOMMENDATIONS);
            ++$count;
        }

        $io->success(sprintf('%d personalized recommendation email(s) queued.', $count));

        return Command::SUCCESS;
    }

    /**
     * The product to seed recommendations from: the one of whichever of the order item's order or the
     * wishlist row is newer, or the only one that exists, or null when neither does.
     */
    private static function seedProduct(?OrderItem $orderItem, ?Wishlist $wishlist): ?Product
    {
        if (null === $orderItem && null === $wishlist) {
            return null;
        }
        if (null === $orderItem) {
            return $wishlist->getProduct();
        }
        if (null === $wishlist) {
            return $orderItem->getProduct();
        }

        $orderCreatedAt = $orderItem->getCurrentOrder()?->getCreatedAt();
        $wishlistCreatedAt = $wishlist->getCreatedAt();

        if (null === $orderCreatedAt) {
            return $wishlist->getProduct();
        }
        if (null === $wishlistCreatedAt) {
            return $orderItem->getProduct();
        }

        return $wishlistCreatedAt > $orderCreatedAt ? $wishlist->getProduct() : $orderItem->getProduct();
    }
}

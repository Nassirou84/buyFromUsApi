<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Message\DealStartedMessage;
use App\Repository\BasketItemRepository;
use App\Repository\DealCampaignRepository;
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
 * Emails users who have a just-started deal's product in their basket or wishlist, respecting their
 * deal-started opt-in and the type's 1-day cooldown (MarketingEmailService). Basket wins over wishlist
 * when a user has the product in both. A user matching several distinct just-started deal products in
 * the same run gets one email per product: the per-user cooldown is only decided once per run (cached),
 * so dispatching and marking the first email sent does not wrongly block a later one for a different
 * product in the same invocation.
 */
#[AsCommand(name: 'app:marketing:deal-started', description: "Email users with a just-started deal's product in their cart or wishlist")]
final class DealStartedCommand extends Command
{
    public function __construct(
        private readonly DealCampaignRepository $dealCampaignRepository,
        private readonly BasketItemRepository $basketItemRepository,
        private readonly WishlistRepository $wishlistRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
        private readonly string $frontendURL,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $now = new DateTimeImmutable();
        $from = $now->modify('-15 minutes');
        $campaigns = $this->dealCampaignRepository->findWithBoundaryBetween($from, $now);

        // Whether a user can receive a deal-started email in this run, decided once (and cached) on first
        // encounter: markSent() stamps "now" as soon as the first dispatch happens, so re-checking canSend()
        // for a second, distinct product match a moment later in the same run would wrongly see that stamp
        // and block it under the 1-day cooldown. The cache sidesteps that self-inflicted block.
        /** @var array<int, bool> $canSendThisRun */
        $canSendThisRun = [];

        $count = 0;
        foreach ($campaigns as $campaign) {
            $startsAt = $campaign->getStartsAt();
            if (null === $startsAt || !($startsAt > $from && $startsAt <= $now)) {
                continue;
            }

            foreach ($campaign->getItems() as $dealItem) {
                $product = $dealItem->getProduct();

                if (!$dealItem->isAvailableFor(1, $now)) {
                    // The campaign isn't actually live anymore, or this item is already sold out: don't
                    // announce a deal price nobody will actually get.
                    continue;
                }

                /** @var array<int, array{user: User, sourceLabel: string}> $tagged */
                $tagged = [];
                foreach ($this->basketItemRepository->findUsersWithProductInBasket($product) as $user) {
                    $tagged[(int) $user->getId()] = ['user' => $user, 'sourceLabel' => 'cart'];
                }
                foreach ($this->wishlistRepository->findUsersWithProduct($product) as $user) {
                    $userId = (int) $user->getId();
                    if (!isset($tagged[$userId])) {
                        $tagged[$userId] = ['user' => $user, 'sourceLabel' => 'wishlist'];
                    }
                }

                foreach ($tagged as $userId => $entry) {
                    $user = $entry['user'];
                    $profile = $user->getUserProfile();
                    if (null === $profile) {
                        continue;
                    }
                    if (!$profile->isDealStarted()) {
                        continue;
                    }

                    if (!isset($canSendThisRun[$userId])) {
                        $canSendThisRun[$userId] = $this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_DEAL_STARTED);
                    }
                    if (!$canSendThisRun[$userId]) {
                        continue;
                    }

                    $oldPrice = $product->getActualPrice() ?? 0.0;
                    $newPrice = $dealItem->apply($oldPrice);

                    $this->bus->dispatch(new DealStartedMessage(
                        (string) $user->getEmail(),
                        $user->getFullName(),
                        (string) $product->getTitle(),
                        $product->getCoverImage(),
                        $oldPrice,
                        $newPrice,
                        $dealItem->getDiscountPercent(),
                        $campaign->getEndsAt()?->format('d/m/Y'),
                        $this->frontendURL . '/products/' . $product->getSlug(),
                        $entry['sourceLabel'],
                    ));
                    $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_DEAL_STARTED);
                    ++$count;
                }
            }
        }

        $io->success(sprintf('%d deal-started email(s) queued.', $count));

        return Command::SUCCESS;
    }
}

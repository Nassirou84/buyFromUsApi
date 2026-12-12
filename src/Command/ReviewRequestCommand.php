<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Order;
use App\Entity\User;
use App\Message\ReviewRequestMessage;
use App\Repository\OrderRepository;
use App\Repository\RatingRepository;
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
 * Emails customers whose order was delivered at least 5 days ago, asking them to review the
 * products they haven't rated yet, respecting their review-request opt-in and the type's cooldown
 * (MarketingEmailService). One email per user per run, for their oldest qualifying order.
 */
#[AsCommand(name: 'app:marketing:review-request', description: 'Email customers to review products from a delivered order')]
final class ReviewRequestCommand extends Command
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly RatingRepository $ratingRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly MessageBusInterface $bus,
        private readonly string $frontendURL,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $orders = $this->orderRepository->findDeliveredBefore(new DateTimeImmutable('-5 days'));

        /** @var array<int, array{user: User, order: Order}> $oldestByUser */
        $oldestByUser = [];
        foreach ($orders as $order) {
            $customer = $order->getCustomer();
            if (null === $customer) {
                continue;
            }
            $userId = (int) $customer->getId();
            $deliveredAt = $order->getDeliveredAt();
            if (!isset($oldestByUser[$userId]) || $deliveredAt < $oldestByUser[$userId]['order']->getDeliveredAt()) {
                $oldestByUser[$userId] = ['user' => $customer, 'order' => $order];
            }
        }

        $count = 0;
        foreach ($oldestByUser as $group) {
            $user = $group['user'];
            $order = $group['order'];

            $profile = $user->getUserProfile();
            if (null === $profile) {
                continue;
            }
            if (!$profile->isReviewRequest()) {
                continue;
            }
            if (!$this->marketingEmailService->canSend($profile, MarketingEmailService::TYPE_REVIEW_REQUEST)) {
                continue;
            }

            $orderRef = (string) $order->getUid();
            $items = [];
            foreach ($order->getProducts() as $orderItem) {
                $product = $orderItem->getProduct();
                if (null === $product) {
                    continue;
                }
                if ($this->ratingRepository->isRatedByCustomer($order, $product, $user)) {
                    continue;
                }
                $items[] = [
                    'title' => (string) $product->getTitle(),
                    'image' => $product->getCoverImage(),
                    'reviewUrl' => $this->frontendURL . '/user/orders/' . $orderRef . '/review?product=' . $product->getId(),
                ];
            }

            if ([] === $items) {
                continue;
            }

            $this->bus->dispatch(new ReviewRequestMessage(
                (string) $user->getEmail(),
                $user->getFullName(),
                $orderRef,
                $items,
            ));
            $this->marketingEmailService->markSent($profile, MarketingEmailService::TYPE_REVIEW_REQUEST);
            ++$count;
        }

        $io->success(sprintf('%d review request email(s) queued.', $count));

        return Command::SUCCESS;
    }
}

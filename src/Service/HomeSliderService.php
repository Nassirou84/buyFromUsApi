<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\DealCampaign;
use App\Entity\HomeSlider;
use App\Entity\Product;
use App\Entity\ProductCollection;
use App\Entity\User;
use App\Repository\DealCampaignRepository;
use App\Repository\HomeSliderRepository;
use App\Repository\ProductCollectionRepository;
use App\Repository\ProductRepository;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;

use function array_diff;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_strlen;
use function trim;

/**
 * The homepage sliders of the storefront and the mobile app: their settings, saved from the manager, and the
 * slides they show. A slider showcases products, deal campaigns or collections, picked and ordered by the admin;
 * the deals showcase with nothing picked shows every live deal.
 */
class HomeSliderService
{
    public const MAX_ITEMS = 12;
    public const MIN_INTERVAL_SECONDS = 3;
    public const MAX_INTERVAL_SECONDS = 15;
    public const MAX_TITLE_LENGTH = 120;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HomeSliderRepository $sliderRepository,
        private readonly ProductRepository $productRepository,
        private readonly DealCampaignRepository $dealRepository,
        private readonly ProductCollectionRepository $collectionRepository,
    ) {
    }

    /** The platform's slider; a new, inactive one (not saved) until the admin sets it up. */
    public function get(string $platform): HomeSlider
    {
        return $this->sliderRepository->findOneByPlatform($platform) ?? new HomeSlider($platform);
    }

    /**
     * Validates and saves the settings sent by the manager.
     *
     * @param array<string, mixed> $data {mode, isActive, title, intervalSeconds, itemIds}
     *
     * @return array{error: string, ids?: list<int>}|null the reason it was refused, or null once saved
     */
    public function save(HomeSlider $slider, array $data, ?User $by): ?array
    {
        $mode = $data['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, HomeSlider::MODES, true)) {
            return ['error' => 'invalid_mode'];
        }

        $isActive = $data['isActive'] ?? false;
        if (!is_bool($isActive)) {
            return ['error' => 'invalid_is_active'];
        }

        $title = $data['title'] ?? null;
        if (null !== $title && !is_string($title)) {
            return ['error' => 'invalid_title'];
        }
        $title = null === $title ? null : trim($title);
        if (null !== $title && mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            return ['error' => 'title_too_long'];
        }

        $interval = $data['intervalSeconds'] ?? HomeSlider::DEFAULT_INTERVAL_SECONDS;
        if (!is_int($interval) || $interval < self::MIN_INTERVAL_SECONDS || $interval > self::MAX_INTERVAL_SECONDS) {
            return ['error' => 'invalid_interval'];
        }

        $itemIds = $data['itemIds'] ?? [];
        if (!is_array($itemIds) || !array_is_list($itemIds)) {
            return ['error' => 'invalid_items'];
        }
        foreach ($itemIds as $id) {
            if (!is_int($id) || $id <= 0) {
                return ['error' => 'invalid_items'];
            }
        }
        /** @var list<int> $itemIds */
        $itemIds = array_values(array_unique($itemIds));
        if (count($itemIds) > self::MAX_ITEMS) {
            return ['error' => 'too_many_items'];
        }
        $unknown = array_values(array_diff($itemIds, array_keys($this->findItems($mode, $itemIds))));
        if ([] !== $unknown) {
            return ['error' => 'unknown_items', 'ids' => $unknown];
        }
        // Only the deals showcase can fill itself (every live deal); the others need something to show.
        if ($isActive && [] === $itemIds && HomeSlider::MODE_DEALS !== $mode) {
            return ['error' => 'items_required'];
        }

        $slider
            ->setMode($mode)
            ->setIsActive($isActive)
            ->setTitle('' === $title ? null : $title)
            ->setIntervalSeconds($interval)
            ->setItemIds($itemIds)
            ->touch($by);
        $this->entityManager->persist($slider);
        $this->entityManager->flush();

        return null;
    }

    /**
     * The settings and every picked item, for the manager. Items the storefront would skip are kept with
     * `visible: false` and the reason, so the admin sees why.
     *
     * @return array<string, mixed>
     */
    public function adminView(HomeSlider $slider): array
    {
        $items = [];
        $found = $this->findItems($slider->getMode(), $slider->getItemIds());
        foreach ($slider->getItemIds() as $id) {
            if (isset($found[$id])) {
                $hiddenReason = $this->hiddenReason($found[$id]);
                $items[] = $this->slide($found[$id]) + ['visible' => null === $hiddenReason, 'hiddenReason' => $hiddenReason];
            }
        }

        return [
            'platform' => $slider->getPlatform(),
            'mode' => $slider->getMode(),
            'isActive' => $slider->isActive(),
            'title' => $slider->getTitle(),
            'intervalSeconds' => $slider->getIntervalSeconds(),
            'itemIds' => $slider->getItemIds(),
            'items' => $items,
            'updatedAt' => null === $slider->getId() ? null : $slider->getUpdatedAt()->format(DateTimeInterface::ATOM),
            'updatedBy' => $slider->getUpdatedBy() ? trim($slider->getUpdatedBy()->getFirstName() . ' ' . $slider->getUpdatedBy()->getLastName()) : null,
        ];
    }

    /**
     * What the storefront or app shows: the visible slides in order, none while the slider is off.
     *
     * @return array<string, mixed>
     */
    public function publicView(HomeSlider $slider): array
    {
        $slides = [];
        if ($slider->isActive()) {
            if (HomeSlider::MODE_DEALS === $slider->getMode() && [] === $slider->getItemIds()) {
                $entities = $this->dealRepository->findLive();
            } else {
                $found = $this->findItems($slider->getMode(), $slider->getItemIds());
                $entities = [];
                foreach ($slider->getItemIds() as $id) {
                    if (isset($found[$id])) {
                        $entities[] = $found[$id];
                    }
                }
            }
            foreach ($entities as $entity) {
                if (null === $this->hiddenReason($entity) && count($slides) < self::MAX_ITEMS) {
                    $slides[] = $this->slide($entity);
                }
            }
        }

        return [
            'platform' => $slider->getPlatform(),
            'mode' => $slider->getMode(),
            'title' => $slider->getTitle(),
            'intervalSeconds' => $slider->getIntervalSeconds(),
            'slides' => $slides,
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, Product|DealCampaign|ProductCollection> keyed by id
     */
    private function findItems(string $mode, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $entities = match ($mode) {
            HomeSlider::MODE_PRODUCTS => $this->productRepository->findBy(['id' => $ids]),
            HomeSlider::MODE_DEALS => $this->dealRepository->findBy(['id' => $ids]),
            HomeSlider::MODE_COLLECTIONS => $this->collectionRepository->findBy(['id' => $ids]),
            default => [],
        };
        $byId = [];
        foreach ($entities as $entity) {
            $byId[(int) $entity->getId()] = $entity;
        }

        return $byId;
    }

    /** Why the storefront would skip the item (delisted product, deal not live, inactive collection), or null. */
    private function hiddenReason(Product|DealCampaign|ProductCollection $entity): ?string
    {
        return match (true) {
            $entity instanceof Product => false === $entity->isAvailable() ? 'product_unavailable' : null,
            $entity instanceof DealCampaign => $entity->isLiveAt() ? null : 'deal_' . $entity->getStatus(),
            default => $entity->isActive() ? null : 'collection_inactive',
        };
    }

    /** @return array<string, mixed> */
    private function slide(Product|DealCampaign|ProductCollection $entity): array
    {
        if ($entity instanceof Product) {
            return [
                'type' => 'product',
                'id' => $entity->getId(),
                'uid' => $entity->getUid(),
                'slug' => $entity->getSlug(),
                'title' => $entity->getTitle(),
                'imageUrl' => $entity->getCoverImage(),
                'price' => $entity->getEffectivePriceForVariant(null),
                'regularPrice' => $entity->getActualPrice(),
                'deal' => $entity->getDeal(),
            ];
        }
        if ($entity instanceof DealCampaign) {
            return [
                'type' => 'deal',
                'id' => $entity->getId(),
                'slug' => $entity->getSlug(),
                'title' => $entity->getTitle(),
                'description' => $entity->getDescription(),
                'imageUrl' => $entity->getImageUrl(),
                'color' => $entity->getColor(),
                'endsAt' => $entity->getEndsAt()?->format(DateTimeInterface::ATOM),
                'productCount' => $entity->getProductCount(),
            ];
        }

        return [
            'type' => 'collection',
            'id' => $entity->getId(),
            'slug' => $entity->getSlug(),
            'title' => $entity->getTitle(),
            'description' => $entity->getDescription(),
            'imageUrl' => $entity->getImageUrl(),
            'color' => $entity->getColor(),
            'productCount' => $entity->getProductCount(),
        ];
    }
}

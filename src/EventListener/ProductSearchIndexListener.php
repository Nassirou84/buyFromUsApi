<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Doctrine\AfterCommit;
use App\Entity\CarCompatibility;
use App\Entity\Category;
use App\Entity\DealCampaign;
use App\Entity\DealItem;
use App\Entity\Photo;
use App\Entity\Product;
use App\Entity\Subcategory;
use App\Message\IndexProductMessage;
use App\Message\RemoveProductFromIndexMessage;
use App\Repository\ProductRepository;
use App\Service\ElasticsearchService;
use App\Service\ProductSearchDocumentBuilder;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Service\ResetInterface;

use function array_diff_key;
use function array_intersect;
use function array_keys;
use function is_string;

/**
 * Keeps the Elasticsearch product index in sync through Messenger: once a flush is committed, every product it
 * created, changed (in a field of its search document) or deleted is queued for (re)indexing or removal. Photos,
 * car compatibilities and category / subcategory titles are part of the document too, so they re-index their
 * products. Messages are sent once the data is committed, so the worker never reads a product not saved yet: in
 * postFlush, or, when the flush runs inside a transaction (wrapInTransaction flushes before it commits), after that
 * transaction's commit (AfterCommit); nothing is sent if it is rolled back.
 *
 * Deals change a product's document (its deal price) when they are edited, and also when they start and end, which
 * no write marks: saving an active deal also queues delayed re-indexes for those moments (app:deals:sync-index
 * catches up any that went missing).
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ProductSearchIndexListener implements ResetInterface
{
    /** @var array<string, true> uids to (re)index */
    private array $toIndex = [];

    /** @var array<string, true> uids to remove */
    private array $toRemove = [];

    /** @var array<string, true> uids to (re)index once the open transaction is committed */
    private array $toIndexAfterCommit = [];

    /** @var array<string, true> uids to remove once the open transaction is committed */
    private array $toRemoveAfterCommit = [];

    /** @var array<string, array<int, true>> uids to re-index at these timestamps (a deal starts or ends) */
    private array $toIndexLater = [];

    /** @var array<string, array<int, true>> */
    private array $toIndexLaterAfterCommit = [];

    /** Whether the after-commit dispatch is registered for the open transaction. */
    private bool $waitingForCommit = false;

    /** @var array<int, true> */
    private array $renamedCategories = [];

    /** @var array<int, true> */
    private array $renamedSubcategories = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ElasticsearchService $elasticsearch,
        private readonly ProductRepository $productRepository,
        private readonly AfterCommit $afterCommit,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!$this->elasticsearch->isEnabled()) {
            return;
        }
        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            $this->collect($entity, $uow, true);
        }
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            $this->collect($entity, $uow, false);
        }
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Product) {
                $this->remove($entity->getUid());
            } elseif ($entity instanceof Photo || $entity instanceof CarCompatibility) {
                $this->indexProductsOf($entity, $uow);
            } elseif ($entity instanceof DealItem) {
                $this->index($entity->getProduct()->getUid());
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->toIndex && [] === $this->toRemove && [] === $this->renamedCategories && [] === $this->renamedSubcategories && [] === $this->toIndexLater) {
            return;
        }

        $toIndex = $this->toIndex;
        $toRemove = $this->toRemove;
        $toIndexLater = $this->toIndexLater;
        $categories = array_keys($this->renamedCategories);
        $subcategories = array_keys($this->renamedSubcategories);
        // Reset first: dispatching or the query below must not see this flush's state again.
        $this->toIndex = $this->toRemove = $this->renamedCategories = $this->renamedSubcategories = $this->toIndexLater = [];

        foreach ($this->productRepository->findUidsInCategories($categories, $subcategories) as $uid) {
            $toIndex[$uid] = true;
        }

        foreach (array_keys($toRemove) as $uid) {
            unset($toIndex[$uid], $toIndexLater[$uid]);
        }

        if (!$args->getObjectManager()->getConnection()->isTransactionActive()) {
            $this->dispatch($toIndex, $toRemove, $toIndexLater);

            return;
        }

        // Every flush of the transaction adds up: one message per product, sent once it is committed.
        $this->toRemoveAfterCommit += $toRemove;
        $this->toIndexAfterCommit = array_diff_key($this->toIndexAfterCommit + $toIndex, $this->toRemoveAfterCommit);
        foreach ($toIndexLater as $uid => $timestamps) {
            $this->toIndexLaterAfterCommit[$uid] = ($this->toIndexLaterAfterCommit[$uid] ?? []) + $timestamps;
        }
        $this->toIndexLaterAfterCommit = array_diff_key($this->toIndexLaterAfterCommit, $this->toRemoveAfterCommit);
        if (!$this->waitingForCommit) {
            $this->waitingForCommit = true;
            $this->afterCommit->defer(
                function (): void {
                    [$toIndex, $toRemove, $toIndexLater] = [$this->toIndexAfterCommit, $this->toRemoveAfterCommit, $this->toIndexLaterAfterCommit];
                    $this->forgetAfterCommit();
                    $this->dispatch($toIndex, $toRemove, $toIndexLater);
                },
                $this->forgetAfterCommit(...),
            );
        }
    }

    /** Between two worker messages or requests: nothing carries over. */
    public function reset(): void
    {
        $this->toIndex = $this->toRemove = $this->renamedCategories = $this->renamedSubcategories = $this->toIndexLater = [];
        $this->forgetAfterCommit();
    }

    private function forgetAfterCommit(): void
    {
        $this->toIndexAfterCommit = $this->toRemoveAfterCommit = $this->toIndexLaterAfterCommit = [];
        $this->waitingForCommit = false;
    }

    /**
     * @param array<string, true>             $toIndex
     * @param array<string, true>             $toRemove
     * @param array<string, array<int, true>> $toIndexLater
     */
    private function dispatch(array $toIndex, array $toRemove, array $toIndexLater = []): void
    {
        foreach (array_keys($toRemove) as $uid) {
            $this->bus->dispatch(new RemoveProductFromIndexMessage((string) $uid));
        }
        foreach (array_keys($toIndex) as $uid) {
            $this->bus->dispatch(new IndexProductMessage((string) $uid));
        }
        $now = time();
        foreach ($toIndexLater as $uid => $timestamps) {
            foreach (array_keys($timestamps) as $timestamp) {
                if ($timestamp > $now) {
                    $this->bus->dispatch(new IndexProductMessage((string) $uid), [new DelayStamp(($timestamp - $now) * 1000)]);
                }
            }
        }
    }

    private function collect(object $entity, UnitOfWork $uow, bool $inserted): void
    {
        if ($entity instanceof Product) {
            if ($inserted) {
                $this->index($entity->getUid());

                return;
            }
            $changes = $uow->getEntityChangeSet($entity);
            if ([] === array_intersect(array_keys($changes), ProductSearchDocumentBuilder::INDEXED_FIELDS)) {
                return;
            }
            // A new uid is a new document id: drop the document under the old one.
            $previousUid = $changes['uid'][0] ?? null;
            if (is_string($previousUid) && $previousUid !== $entity->getUid()) {
                $this->remove($previousUid);
            }
            $this->index($entity->getUid());
        } elseif ($entity instanceof Photo || $entity instanceof CarCompatibility) {
            $this->indexProductsOf($entity, $uow);
        } elseif ($entity instanceof DealItem) {
            $this->indexForDeal($entity->getProduct(), $entity->getCampaign());
        } elseif (!$inserted && $entity instanceof DealCampaign) {
            foreach ($entity->getItems() as $item) {
                $this->indexForDeal($item->getProduct(), $entity);
            }
        } elseif (!$inserted && $entity instanceof Category && isset($uow->getEntityChangeSet($entity)['title'])) {
            $this->renamedCategories[(int) $entity->getId()] = true;
        } elseif (!$inserted && $entity instanceof Subcategory && isset($uow->getEntityChangeSet($entity)['title'])) {
            $this->renamedSubcategories[(int) $entity->getId()] = true;
        }
    }

    /**
     * The product a photo or car compatibility belongs to, and the one it belonged to when loaded: Product::removePhoto()
     * unlinks a photo before it is deleted (the cover can change, or no photo be left), and one can move to another
     * product. Both documents change.
     */
    private function indexProductsOf(Photo|CarCompatibility $entity, UnitOfWork $uow): void
    {
        $this->index($entity->getProduct()?->getUid());
        $loadedWith = $uow->getOriginalEntityData($entity)['product'] ?? null;
        if ($loadedWith instanceof Product) {
            $this->index($loadedWith->getUid());
        }
    }

    /**
     * The product's deal changed: re-index it now, and when an active deal starts and ends (a second after, so the
     * boundary is passed; a deal ends at endsAt exactly).
     */
    private function indexForDeal(Product $product, DealCampaign $campaign): void
    {
        $uid = $product->getUid();
        $this->index($uid);
        if (null === $uid || '' === $uid || !$campaign->isActive()) {
            return;
        }
        foreach ([$campaign->getStartsAt(), $campaign->getEndsAt()] as $moment) {
            if (null !== $moment) {
                $this->toIndexLater[$uid][$moment->getTimestamp() + 1] = true;
            }
        }
    }

    private function index(?string $uid): void
    {
        if (null !== $uid && '' !== $uid) {
            $this->toIndex[$uid] = true;
        }
    }

    private function remove(?string $uid): void
    {
        if (null !== $uid && '' !== $uid) {
            $this->toRemove[$uid] = true;
        }
    }
}

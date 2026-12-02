<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\CarCompatibility;
use App\Entity\Category;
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

use function array_intersect;
use function array_keys;
use function is_string;

/**
 * Keeps the Elasticsearch product index in sync through Messenger: once a flush is committed, every product it
 * created, changed (in a field of its search document) or deleted is queued for (re)indexing or removal. Photos,
 * car compatibilities and category / subcategory titles are part of the document too, so they re-index their
 * products. Messages are sent in postFlush, after the commit, so the worker never reads a product not saved yet.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ProductSearchIndexListener
{
    /** @var array<string, true> uids to (re)index */
    private array $toIndex = [];

    /** @var array<string, true> uids to remove */
    private array $toRemove = [];

    /** @var array<int, true> */
    private array $renamedCategories = [];

    /** @var array<int, true> */
    private array $renamedSubcategories = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ElasticsearchService $elasticsearch,
        private readonly ProductRepository $productRepository,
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
                $this->index($entity->getProduct()?->getUid());
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->toIndex && [] === $this->toRemove && [] === $this->renamedCategories && [] === $this->renamedSubcategories) {
            return;
        }

        $toIndex = $this->toIndex;
        $toRemove = $this->toRemove;
        $categories = array_keys($this->renamedCategories);
        $subcategories = array_keys($this->renamedSubcategories);
        // Reset first: dispatching or the query below must not see this flush's state again.
        $this->toIndex = $this->toRemove = $this->renamedCategories = $this->renamedSubcategories = [];

        foreach ($this->productRepository->findUidsInCategories($categories, $subcategories) as $uid) {
            $toIndex[$uid] = true;
        }

        foreach (array_keys($toRemove) as $uid) {
            unset($toIndex[$uid]);
            $this->bus->dispatch(new RemoveProductFromIndexMessage((string) $uid));
        }
        foreach (array_keys($toIndex) as $uid) {
            $this->bus->dispatch(new IndexProductMessage((string) $uid));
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
            $this->index($entity->getProduct()?->getUid());
        } elseif (!$inserted && $entity instanceof Category && isset($uow->getEntityChangeSet($entity)['title'])) {
            $this->renamedCategories[(int) $entity->getId()] = true;
        } elseif (!$inserted && $entity instanceof Subcategory && isset($uow->getEntityChangeSet($entity)['title'])) {
            $this->renamedSubcategories[(int) $entity->getId()] = true;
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

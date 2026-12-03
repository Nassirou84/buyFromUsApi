<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\DealCampaign;
use App\Entity\DealItem;
use App\Entity\Photo;
use App\Entity\Product;
use App\Entity\Subcategory;
use App\Message\IndexProductMessage;
use App\Message\RemoveProductFromIndexMessage;
use App\MessageHandler\IndexProductMessageHandler;
use App\MessageHandler\RemoveProductFromIndexMessageHandler;
use App\Repository\ProductRepository;
use App\Service\ElasticsearchService;
use App\Service\GcsUploaderService;
use App\Service\ProductSearchDocumentBuilder;
use App\Service\ProductService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function sprintf;

/**
 * Saving products queues their (re)indexing in Elasticsearch through Messenger, and the handlers send them.
 */
final class ProductSearchIndexSyncTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private InMemoryTransport $transport;
    private Category $category;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->transport = static::getContainer()->get('messenger.transport.async_default');
        $this->em->persist($this->category = (new Category())->setTitle('Informatique'));
        $this->em->flush();
        $this->transport->reset();
    }

    /** @return list<string> e.g. ["index P-1", "remove P-2"] */
    private function queued(): array
    {
        $queued = array_map(static function ($envelope): string {
            $message = $envelope->getMessage();
            // A delayed re-index shows its delay rounded to the hour, e.g. "index P-1 in 48h".
            $delay = $envelope->last(DelayStamp::class)?->getDelay();
            if (null !== $delay && $message instanceof IndexProductMessage) {
                return sprintf('index %s in %dh', $message->uid, (int) round($delay / 3600000));
            }

            return match (true) {
                $message instanceof IndexProductMessage => 'index ' . $message->uid,
                $message instanceof RemoveProductFromIndexMessage => 'remove ' . $message->uid,
                default => $message::class,
            };
        }, $this->transport->getSent());
        $this->transport->reset();

        return $queued;
    }

    private function product(string $uid, ?Subcategory $subcategory = null): Product
    {
        return (new Product())
            ->setUid($uid)
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('Brand')
            ->setUsdPrice(10.0)
            ->setFullPrice(12.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setSlug('product-' . $uid)
            ->setCategory($this->category)
            ->setSubcategory($subcategory);
    }

    public function testAddingAProductQueuesItsDocument(): void
    {
        $this->em->persist($this->product('P-1'));
        $this->em->flush();

        self::assertSame(['index P-1'], $this->queued());
    }

    public function testOnlyChangesToIndexedFieldsReindex(): void
    {
        $this->em->persist($product = $this->product('P-1'));
        $this->em->flush();
        $this->queued();

        $product->setNumberOfView(42);
        $this->em->flush();
        self::assertSame([], $this->queued(), 'a page view does not touch the document');

        $product->setUsdPrice(15.0)->setTitle('Renamed');
        $this->em->flush();
        self::assertSame(['index P-1'], $this->queued(), 'one message per product and flush');
    }

    public function testAPhotoChangeReindexesItsProduct(): void
    {
        $this->em->persist($product = $this->product('P-1'));
        $this->em->flush();
        $this->queued();

        $this->em->persist((new Photo())->setUrl('https://cdn.test/a.jpg')->setProduct($product));
        $this->em->flush();

        self::assertSame(['index P-1'], $this->queued());
    }

    /**
     * A product with photos A (cover) and B, edited from the manager with $images (the first is the cover). Returns
     * what was queued and the cover the re-built document holds.
     *
     * @param list<string> $images
     *
     * @return array{0: list<string>, 1: ?string}
     */
    private function editImages(array $images): array
    {
        // Removed photos are deleted from the bucket: no Cloud Storage in tests.
        static::getContainer()->set(GcsUploaderService::class, $this->createStub(GcsUploaderService::class));

        // A valid slug: editProduct validates the product.
        $this->em->persist($product = $this->product('P-1')->setSlug('product-p-1'));
        $this->em->persist((new Photo())->setUrl('https://cdn.test/a.jpg')->setIsCover(true)->setProduct($product));
        $this->em->persist((new Photo())->setUrl('https://cdn.test/b.jpg')->setIsCover(false)->setProduct($product));
        $this->em->flush();
        $this->em->clear();
        $this->queued();

        $product = $this->em->getRepository(Product::class)->findOneBy(['uid' => 'P-1']);
        static::getContainer()->get(ProductService::class)->editProduct($product, ['images' => $images]);
        $queued = $this->queued();

        // What the worker sends: the document built from the saved product.
        $this->em->clear();
        $saved = $this->em->getRepository(Product::class)->findOneBy(['uid' => 'P-1']);

        return [$queued, (new ProductSearchDocumentBuilder())->build($saved)['coverImage']];
    }

    public function testChoosingAnotherCoverReindexesTheProduct(): void
    {
        self::assertSame([['index P-1'], 'https://cdn.test/b.jpg'], $this->editImages(['https://cdn.test/b.jpg', 'https://cdn.test/a.jpg']));
    }

    public function testRemovingTheCoverReindexesTheProduct(): void
    {
        self::assertSame([['index P-1'], 'https://cdn.test/b.jpg'], $this->editImages(['https://cdn.test/b.jpg']));
    }

    public function testANewCoverImageReindexesTheProduct(): void
    {
        self::assertSame([['index P-1'], 'https://cdn.test/new.jpg'], $this->editImages(['https://cdn.test/new.jpg', 'https://cdn.test/a.jpg']));
    }

    public function testRemovingEveryPhotoReindexesTheProduct(): void
    {
        self::assertSame([['index P-1'], null], $this->editImages([]), 'the old cover must not stay in the index');
    }

    public function testInsideATransactionTheReindexIsQueuedOnlyOnceCommitted(): void
    {
        $queuedBeforeCommit = null;
        $this->em->wrapInTransaction(function () use (&$queuedBeforeCommit): void {
            $this->em->persist($product = $this->product('P-1'));
            $this->em->flush();
            $this->em->persist((new Photo())->setUrl('https://cdn.test/a.jpg')->setProduct($product));
            $this->em->flush();
            $queuedBeforeCommit = $this->queued();
        });

        self::assertSame([], $queuedBeforeCommit, 'a worker would not find the product yet');
        self::assertSame(['index P-1'], $this->queued(), 'once, after the commit');
    }

    public function testARolledBackTransactionQueuesNothing(): void
    {
        try {
            $this->em->wrapInTransaction(function (): void {
                $this->em->persist($this->product('P-1'));
                $this->em->flush();
                throw new RuntimeException('publish failed');
            });
        } catch (RuntimeException) {
        }
        self::assertSame([], $this->queued());

        // Nothing of the rolled-back transaction leaks into the next one (same listener; the failure closed the manager).
        $categoryId = $this->category->getId();
        $this->em = static::getContainer()->get('doctrine')->resetManager();
        $this->category = $this->em->find(Category::class, $categoryId);
        $this->em->wrapInTransaction(function (): void {
            $this->em->persist($this->product('P-2'));
        });
        self::assertSame(['index P-2'], $this->queued());
    }

    public function testANestedTransactionWaitsForTheOuterCommit(): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $this->em->wrapInTransaction(function (): void {
            $this->em->persist($this->product('P-1'));
        });
        self::assertSame([], $this->queued(), 'the inner commit is only a savepoint');

        $connection->commit();
        self::assertSame(['index P-1'], $this->queued());
    }

    public function testADealReindexesItsProductNowAndWhenItStartsAndEnds(): void
    {
        $this->em->persist($product = $this->product('P-1'));
        $campaign = (new DealCampaign())->setTitle('Soldes')->setSlug('soldes')
            ->setStartsAt(new DateTimeImmutable('+24 hours'))->setEndsAt(new DateTimeImmutable('+72 hours'));
        $this->em->persist($campaign);
        $this->em->flush();
        $this->queued();

        $item = new DealItem($campaign, $product, 20);
        $campaign->getItems()->add($item);
        $this->em->persist($item);
        $this->em->flush();
        self::assertSame(['index P-1', 'index P-1 in 24h', 'index P-1 in 72h'], $this->queued());

        // New dates: re-index now and at the new boundaries (the old delayed ones only re-index for nothing).
        $campaign->setEndsAt(new DateTimeImmutable('+96 hours'));
        $this->em->flush();
        self::assertSame(['index P-1', 'index P-1 in 24h', 'index P-1 in 96h'], $this->queued());

        // Deactivated: its price changes now, nothing to schedule.
        $campaign->setIsActive(false);
        $this->em->flush();
        self::assertSame(['index P-1'], $this->queued());

        $campaign->getItems()->removeElement($item);
        $this->em->remove($item);
        $this->em->flush();
        self::assertSame(['index P-1'], $this->queued());
    }

    public function testDeletingAProductRemovesItsDocument(): void
    {
        $this->em->persist($product = $this->product('P-1'));
        $this->em->persist((new Photo())->setUrl('https://cdn.test/a.jpg')->setProduct($product));
        $this->em->flush();
        $this->queued();

        foreach ($product->getPhotos() as $photo) {
            $this->em->remove($photo);
        }
        $this->em->remove($product);
        $this->em->flush();

        self::assertSame(['remove P-1'], $this->queued());
    }

    public function testANewUidMovesTheDocument(): void
    {
        $this->em->persist($product = $this->product('P-OLD'));
        $this->em->flush();
        $this->queued();

        $product->setUid('P-NEW');
        $this->em->flush();

        self::assertSame(['remove P-OLD', 'index P-NEW'], $this->queued());
    }

    public function testRenamingASubcategoryReindexesItsProducts(): void
    {
        $subcategory = (new Subcategory())->setTitle('Ordinateurs')->setCategory($this->category)->setMarkup(30);
        $this->em->persist($subcategory);
        $this->em->persist($this->product('P-1', $subcategory));
        $this->em->persist($this->product('P-2', $subcategory));
        $this->em->persist($this->product('P-3'));
        $this->em->flush();
        $this->queued();

        $subcategory->setTitle('Ordinateurs de bureau');
        $this->em->flush();

        $queued = $this->queued();
        sort($queued);
        self::assertSame(['index P-1', 'index P-2'], $queued);

        // The category holds all three.
        $this->category->setTitle('High-tech');
        $this->em->flush();
        $queued = $this->queued();
        sort($queued);
        self::assertSame(['index P-1', 'index P-2', 'index P-3'], $queued);
    }

    public function testTheHandlerSendsTheCurrentDocumentOrDeletesAGoneProduct(): void
    {
        $this->em->persist($this->product('P-1'));
        $this->em->flush();

        $elasticsearch = $this->createMock(ElasticsearchService::class);
        $elasticsearch->method('isEnabled')->willReturn(true);
        $elasticsearch->expects(self::once())->method('indexDocument')
            ->with('P-1', self::callback(static fn (array $doc): bool => 'P-1' === $doc['uid'] && 'Product P-1' === $doc['title']));
        $elasticsearch->expects(self::once())->method('deleteDocument')->with('P-GONE');
        $handler = new IndexProductMessageHandler(
            static::getContainer()->get(ProductRepository::class),
            $elasticsearch,
            new ProductSearchDocumentBuilder(),
        );

        $handler(new IndexProductMessage('P-1'));
        $handler(new IndexProductMessage('P-GONE'));
    }

    public function testTheRemoveHandlerDeletesTheDocument(): void
    {
        $elasticsearch = $this->createMock(ElasticsearchService::class);
        $elasticsearch->method('isEnabled')->willReturn(true);
        $elasticsearch->expects(self::once())->method('deleteDocument')->with('P-1');

        (new RemoveProductFromIndexMessageHandler($elasticsearch))(new RemoveProductFromIndexMessage('P-1'));
    }
}

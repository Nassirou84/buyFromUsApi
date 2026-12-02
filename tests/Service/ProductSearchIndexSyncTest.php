<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Photo;
use App\Entity\Product;
use App\Entity\Subcategory;
use App\Message\IndexProductMessage;
use App\Message\RemoveProductFromIndexMessage;
use App\MessageHandler\IndexProductMessageHandler;
use App\MessageHandler\RemoveProductFromIndexMessageHandler;
use App\Repository\ProductRepository;
use App\Service\ElasticsearchService;
use App\Service\ProductSearchDocumentBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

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

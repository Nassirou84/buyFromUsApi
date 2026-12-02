<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\RelatedProduct;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * POST /api/basket/add as a guest: without a guest_basket_uid cookie (or with a
 * stale one) a basket is created and its cookie returned, so the item isn't lost.
 */
final class GuestBasketAddTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $productId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Cat');
        $this->em->persist($category);
        $product = (new Product())
            ->setTitle('Product')
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice(1000.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setUid('P-GUEST');
        $this->em->persist($product);
        $this->em->flush();
        $this->productId = (int) $product->getId();
    }

    public function testFirstAddWithoutCookieCreatesTheBasketAndSetsTheCookie(): void
    {
        $this->add();
        self::assertResponseIsSuccessful();

        $uid = $this->client->getCookieJar()->get('guest_basket_uid')?->getValue();
        self::assertNotNull($uid, 'the new basket uid must be sent back');
        self::assertSame(1, $this->itemCount($uid));

        // The next add (cookie sent back by the browser) goes to the same basket.
        $this->add();
        self::assertResponseIsSuccessful();
        self::assertSame($uid, $this->client->getCookieJar()->get('guest_basket_uid')?->getValue());
        self::assertSame(1, $this->em->getRepository(Basket::class)->count([]));
    }

    public function testStaleCookieGetsANewBasketAndCookie(): void
    {
        $this->client->getCookieJar()->set(new Cookie('guest_basket_uid', 'B-DOES-NOT-EXIST'));
        $this->add();
        self::assertResponseIsSuccessful();

        $uid = $this->client->getCookieJar()->get('guest_basket_uid')?->getValue();
        self::assertNotSame('B-DOES-NOT-EXIST', $uid);
        self::assertSame(1, $this->itemCount((string) $uid));
    }

    public function testExistingBasketIsReusedWithoutResettingTheCookie(): void
    {
        $this->client->request('GET', '/api/guest/basket');
        $uid = $this->client->getCookieJar()->get('guest_basket_uid')?->getValue();
        self::assertNotNull($uid);

        $this->add();
        self::assertResponseIsSuccessful();
        self::assertNull($this->client->getResponse()->headers->getCookies()[0] ?? null, 'cookie already set: no need to resend it');
        self::assertSame(1, $this->itemCount($uid));
    }

    public function testCreatingABasketThroughAddCountsAgainstTheCreationLimit(): void
    {
        // First request on this kernel, so the in-memory limiter state is kept.
        $factory = static::getContainer()->get('limiter.guest_basket_create');
        self::assertTrue($factory->create('ip_127.0.0.1')->consume(30)->isAccepted());

        $this->add();

        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, $this->em->getRepository(Basket::class)->count([]));
    }

    public function testItemAddedFromRelatedModalIsFlagged(): void
    {
        $this->add(['isFromRelated' => true]);
        self::assertResponseIsSuccessful();

        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($body['basketItem']['isFromRelated'] ?? null, 'the flag is returned as isFromRelated');

        $this->em->clear();
        $item = $this->em->getRepository(BasketItem::class)->findOneBy([]);
        self::assertNotNull($item);
        self::assertTrue($item->isFromRelated(), 'the flag is persisted');
    }

    public function testPlainAddIsNotFlagged(): void
    {
        $this->add(['isFromRelated' => 'yes']); // only a real boolean true counts
        self::assertResponseIsSuccessful();

        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertFalse($body['basketItem']['isFromRelated'] ?? null);

        $this->em->clear();
        self::assertFalse($this->em->getRepository(BasketItem::class)->findOneBy([])?->isFromRelated());
    }

    public function testGuestAddReturnsTheRelatedItems(): void
    {
        $product = $this->em->getRepository(Product::class)->find($this->productId);
        $related = (new Product())
            ->setTitle('Related')
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(5.0)
            ->setFullPrice(500.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($product->getCategory())
            ->setUid('P-RELATED');
        $this->em->persist($related);
        $this->em->persist((new RelatedProduct())
            ->setProduct($product)
            ->setRelated($related)
            ->setRelationType(RelatedProduct::RELATION_TYPE_COMPLEMENTARY)
            ->setCreatedAt(new \DateTime()));
        $this->em->flush();

        $this->add();
        self::assertResponseIsSuccessful();

        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertCount(1, $body['relatedItems'] ?? []);
        self::assertSame('P-RELATED', $body['relatedItems'][0]['uid']);
        self::assertSame(RelatedProduct::RELATION_TYPE_COMPLEMENTARY, $body['relatedItems'][0]['relationType']);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function add(array $extra = []): void
    {
        $this->client->request('POST', '/api/basket/add', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'productId' => $this->productId,
            'quantity' => 1,
        ] + $extra));
    }

    private function itemCount(string $basketUid): int
    {
        $this->em->clear();
        $basket = $this->em->getRepository(Basket::class)->findOneBy(['uid' => $basketUid]);
        self::assertNotNull($basket);

        return $basket->getBasketItems()->count();
    }
}

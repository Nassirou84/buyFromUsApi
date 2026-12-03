<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Product;
use App\Enumeration\SizeTypeEnum;
use App\Exception\ProductEditException;
use App\Service\ProductService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use function strlen;

/**
 * Size selection for products the admin marked as sold by size (Product::sizeSupport + sizeType).
 */
final class BasketSizeTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $shirtId;
    private int $plainId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Fashion');
        $this->em->persist($category);
        $shirt = $this->product($category, 'P-SHIRT')->setSizeSupport(true)->setSizeType(SizeTypeEnum::CLOTHING->value);
        $plain = $this->product($category, 'P-PLAIN');
        $this->em->flush();
        $this->shirtId = (int) $shirt->getId();
        $this->plainId = (int) $plain->getId();
    }

    public function testSizedProductRequiresASize(): void
    {
        $this->add($this->shirtId);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('size_required', $this->body()['code']);

        $this->add($this->shirtId, ['size' => '42']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('size_invalid', $this->body()['code']);

        self::assertSame(0, $this->em->getRepository(BasketItem::class)->count([]));
    }

    public function testSizeIsStoredCanonicallyAndEachSizeIsItsOwnLine(): void
    {
        $this->add($this->shirtId, ['size' => ' m ']);
        self::assertResponseIsSuccessful();
        self::assertSame('M', $this->body()['basketItem']['size']);

        $this->add($this->shirtId, ['size' => 'M']);
        $this->add($this->shirtId, ['size' => 'L']);

        $this->em->clear();
        $items = $this->em->getRepository(BasketItem::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $items);
        self::assertSame(['M', 2], [$items[0]->getSize(), $items[0]->getQuantity()]);
        self::assertSame(['L', 1], [$items[1]->getSize(), $items[1]->getQuantity()]);
        self::assertSame('Taille L', $items[1]->getVariantAndSizeLabel());
    }

    public function testProductNotSoldBySizeIgnoresTheSize(): void
    {
        $this->add($this->plainId, ['size' => 'M']);
        self::assertResponseIsSuccessful();
        self::assertNull($this->body()['basketItem']['size']);
    }

    public function testUpdateSizeSetsTheSizeAndMergesWithAnExistingLine(): void
    {
        $this->add($this->shirtId, ['size' => 'M']);
        $itemM = (int) $this->body()['basketItem']['id'];
        $this->add($this->shirtId, ['size' => 'L']);
        $itemL = (int) $this->body()['basketItem']['id'];

        $this->updateSize($itemL, 'XXL');
        self::assertResponseIsSuccessful();
        self::assertSame('XXL', $this->body()['basketItem']['size']);

        $this->updateSize($itemL, 'nope');
        self::assertResponseStatusCodeSame(400);

        // Changing to a size already in the basket merges the two lines.
        $this->updateSize($itemL, 'M');
        self::assertResponseIsSuccessful();
        self::assertSame($itemM, $this->body()['basketItem']['id']);
        self::assertSame(2, $this->body()['basketItem']['quantity']);
        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(BasketItem::class)->count([]));
    }

    public function testUpdateSizeOnSomeoneElsesBasketIsNotFound(): void
    {
        $this->add($this->shirtId, ['size' => 'M']);
        $itemId = (int) $this->body()['basketItem']['id'];

        $this->client->getCookieJar()->clear();
        $this->updateSize($itemId, 'L');
        self::assertResponseStatusCodeSame(404);
    }

    public function testCheckoutIsRefusedWhileASizedLineHasNoSize(): void
    {
        // E.g. moved from the wishlist, or added before the admin turned size support on.
        $this->add($this->plainId);
        $basketUid = (string) $this->client->getCookieJar()->get('guest_basket_uid')?->getValue();
        $basket = $this->em->getRepository(Basket::class)->findOneBy(['uid' => $basketUid]);
        $shirt = $this->em->getRepository(Product::class)->find($this->shirtId);
        $item = (new BasketItem())->setProduct($shirt)->setBasket($basket)->setPriceAtAdd(1.0);
        $this->em->persist($item);
        $this->em->flush();

        $this->client->request('POST', '/api/paystack/initialize-payment', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'basketUid' => $basketUid,
            'shippingAddress' => ['email' => 'guest@example.com'],
        ]));
        self::assertResponseStatusCodeSame(400);
        self::assertSame('size_required', $this->body()['message']);
        self::assertSame([$item->getId()], $this->body()['basketItemIds']);
    }

    public function testAdminEditRejectsSizeSupportWithoutAValidType(): void
    {
        $service = static::getContainer()->get(ProductService::class);
        $plain = $this->em->getRepository(Product::class)->find($this->plainId);

        foreach ([['sizeSupport' => 'true'], ['sizeSupport' => 'true', 'sizeType' => 'hat']] as $data) {
            try {
                $service->editProduct($plain, $data);
                self::fail('expected a validation error');
            } catch (ProductEditException $e) {
                self::assertSame(422, $e->getStatusCode());
                self::assertArrayHasKey('sizeType', $e->getViolations());
            }
        }

        $service->editProduct($plain, ['sizeSupport' => 'true', 'sizeType' => 'shoe']);
        self::assertTrue($plain->requiresSize());
        self::assertContains('38EU/5.5US', $plain->getSizeOptions());
        self::assertSame('43EU/10US', $plain->resolveSize('43 eu / 10 us'));
        self::assertNull($plain->resolveSize(10), 'a bare size is ambiguous between EU and US');
    }

    public function testSizeTypeOptions(): void
    {
        self::assertSame('36EU/4US', SizeTypeEnum::SHOE->sizes()[0]);
        self::assertSame('49EU/16US', SizeTypeEnum::SHOE->sizes()[array_key_last(SizeTypeEnum::SHOE->sizes())]);
        self::assertSame('32', SizeTypeEnum::PANTS->normalizeSize(32));
        self::assertSame('3XL', SizeTypeEnum::CLOTHING->normalizeSize('3xl'));
        self::assertNull(SizeTypeEnum::CLOTHING->normalizeSize(['M']));
    }

    public function testChildrenAndBabySizeTypes(): void
    {
        self::assertSame(['NB', '0-3M', '3-6M', '6-9M', '9-12M', '12-18M', '18-24M'], SizeTypeEnum::BABY_CLOTHING->sizes());
        self::assertSame('0-3M', SizeTypeEnum::BABY_CLOTHING->normalizeSize(' 0-3m '));
        self::assertSame('2T', SizeTypeEnum::KIDS_CLOTHING->sizes()[0]);
        self::assertSame('10', SizeTypeEnum::KIDS_CLOTHING->normalizeSize(10));
        self::assertNull(SizeTypeEnum::KIDS_CLOTHING->normalizeSize('XL'), 'adult sizes are not kids sizes');

        $shoes = SizeTypeEnum::KIDS_SHOE->sizes();
        self::assertSame(['16EU/1C', '35EU/3.5Y'], [$shoes[0], $shoes[array_key_last($shoes)]]);
        self::assertSame('28EU/11C', SizeTypeEnum::KIDS_SHOE->normalizeSize('28 eu / 11c'));

        foreach (SizeTypeEnum::values() as $value) {
            self::assertLessThanOrEqual(20, strlen($value), 'fits Product::sizeType');
        }
    }

    public function testAdminSellsAProductInChildrenSizes(): void
    {
        $category = (new Category())->setTitle('Enfants');
        $this->em->persist($category);
        $product = $this->product($category, 'P-KIDS');
        $this->em->flush();

        static::getContainer()->get(ProductService::class)->editProduct($product, ['sizeSupport' => 'true', 'sizeType' => 'kids_shoe']);

        self::assertTrue($product->requiresSize());
        self::assertSame('kids_shoe', $product->getSizeType());
        self::assertSame('30EU/12.5C', $product->resolveSize('30EU/12.5C'));
    }

    private function product(Category $category, string $uid): Product
    {
        $product = (new Product())
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice(1000.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setSlug(strtolower($uid))
            ->setUid($uid);
        $this->em->persist($product);

        return $product;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function add(int $productId, array $extra = []): void
    {
        $this->client->request('POST', '/api/basket/add', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'productId' => $productId,
            'quantity' => 1,
        ] + $extra));
    }

    private function updateSize(int $basketItemId, string $size): void
    {
        $this->client->request('POST', '/api/basket/update-size/' . $basketItemId, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['size' => $size]));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\Service\OrderService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The delivery point the storefront sends in shippingAddress (lat/lng) is stored on
 * the pending order created at initialize-payment; invalid values are dropped.
 */
final class OrderCoordinatesTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private OrderService $orderService;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->orderService = static::getContainer()->get(OrderService::class);

        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testCoordinatesAreSavedOnTheOrder(): void
    {
        $order = $this->orderService->createPendingOrder(
            $this->address(['lat' => 5.3599517, 'lng' => -4.0082563]),
            $this->basket(),
        );

        $this->em->clear();
        $saved = $this->em->getRepository(Order::class)->findOneBy(['uid' => $order->getUid()]);
        self::assertEqualsWithDelta(5.3599517, (float) $saved->getLat(), 1e-8);
        self::assertEqualsWithDelta(-4.0082563, (float) $saved->getLng(), 1e-8);
    }

    public function testFullLongitudeRangeFits(): void
    {
        $order = $this->orderService->createPendingOrder($this->address(['lat' => '-33.9', 'lng' => '151.2093']), $this->basket());

        $this->em->clear();
        $saved = $this->em->getRepository(Order::class)->findOneBy(['uid' => $order->getUid()]);
        self::assertEqualsWithDelta(-33.9, (float) $saved->getLat(), 1e-8);
        self::assertEqualsWithDelta(151.2093, (float) $saved->getLng(), 1e-8);
    }

    public function testMissingOrInvalidCoordinatesAreNull(): void
    {
        $missing = $this->orderService->createPendingOrder($this->address([]), $this->basket('B-2'));
        self::assertNull($missing->getLat());
        self::assertNull($missing->getLng());

        $invalid = $this->orderService->createPendingOrder($this->address(['lat' => 'abc', 'lng' => 200]), $this->basket('B-3'));
        self::assertNull($invalid->getLat());
        self::assertNull($invalid->getLng());
    }

    /**
     * @param array<string, mixed> $coordinates
     *
     * @return array<string, mixed>
     */
    private function address(array $coordinates): array
    {
        return [
            'fullName' => 'Test Buyer',
            'email' => 'buyer@test.com',
            'phone' => '+2250700000000',
            'street' => 'Rue des Jardins',
            'city' => 'Cocody',
            'state' => 'Abidjan',
            'shippingOption' => 'free',
        ] + $coordinates;
    }

    private function basket(string $uid = 'B-1'): Basket
    {
        $category = (new Category())->setTitle('Cat ' . $uid);
        $this->em->persist($category);

        $product = (new Product())
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice(1000.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setUid('P-' . $uid);
        $this->em->persist($product);

        $basket = (new Basket())->setUid($uid);
        $this->em->persist($basket);

        $item = (new BasketItem())->setProduct($product)->setQuantity(1)->setPriceAtAdd(1000.0)->setBasket($basket);
        $basket->addBasketItem($item);
        $this->em->persist($item);
        $this->em->flush();

        return $basket;
    }
}

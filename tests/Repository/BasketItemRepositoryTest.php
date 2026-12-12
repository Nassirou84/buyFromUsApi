<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * BasketItemRepository::findAbandonedSince feeds the cart reminder marketing email (app:marketing:cart-reminder):
 * old enough, owned baskets whose user has not since placed an order.
 */
final class BasketItemRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Category $category;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->persist($this->category = (new Category())->setTitle('Informatique'));
        $this->em->flush();
    }

    private function user(string $email): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User');
        $this->em->persist($user);

        return $user;
    }

    private function product(string $uid): Product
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
            ->setCategory($this->category);
    }

    private function basketItem(?User $user, DateTime $createdAt, string $productUid): BasketItem
    {
        $basket = (new Basket())->setUid('basket-' . $productUid);
        if (null !== $user) {
            $basket->setUser($user);
        }
        $this->em->persist($basket);

        $product = $this->product($productUid);
        $this->em->persist($product);

        $item = (new BasketItem())
            ->setProduct($product)
            ->setBasket($basket)
            ->setPriceAtAdd(10.0)
            ->setQuantity(1)
            ->setCreatedAt($createdAt);
        $this->em->persist($item);

        return $item;
    }

    public function testFindAbandonedSinceExcludesGuestCartsAndConvertedOnes(): void
    {
        $u1 = $this->user('owned@example.test');
        $u2 = $this->user('recent@example.test');
        $u3 = $this->user('converted@example.test');

        $this->basketItem($u1, new DateTime('-2 days'), 'owned');
        $this->basketItem($u2, new DateTime('-1 hour'), 'recent');
        $this->basketItem(null, new DateTime('-2 days'), 'guest');
        $this->basketItem($u3, new DateTime('-2 days'), 'converted');

        $order = (new Order())
            ->setCustomer($u3)
            ->setOrderPrice(10.0)
            ->setFullName('Test User')
            ->setStreet('Street')
            ->setCity('City')
            ->setState('State')
            ->setUid('order-converted')
            ->setAccessToken('token-converted')
            ->setCreatedAt(new DateTime('-1 day'));
        $this->em->persist($order);
        $this->em->flush();

        $repo = $this->em->getRepository(BasketItem::class);
        $results = $repo->findAbandonedSince(new DateTimeImmutable('-24 hours'));

        self::assertSame(['owned'], array_map(static fn (BasketItem $i) => $i->getProduct()->getUid(), $results));
    }
}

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

    private function priceDropItem(
        ?User $user,
        string $productUid,
        float $priceAtAdd,
        ?float $latestPrice,
        DateTime $createdAt,
        ?DateTime $priceDropNotifiedAt = null,
    ): BasketItem {
        $basket = (new Basket())->setUid('basket-' . $productUid);
        if (null !== $user) {
            $basket->setUser($user);
        }
        $this->em->persist($basket);

        $product = $this->product($productUid)->setLatestPrice($latestPrice);
        $this->em->persist($product);

        $item = (new BasketItem())
            ->setProduct($product)
            ->setBasket($basket)
            ->setPriceAtAdd($priceAtAdd)
            ->setQuantity(1)
            ->setCreatedAt($createdAt)
            ->setPriceDropNotifiedAt($priceDropNotifiedAt ?? $createdAt);
        $this->em->persist($item);

        return $item;
    }

    /**
     * BasketItemRepository::findWithUnnotifiedPriceDrop feeds the cart price-drop marketing email
     * (app:marketing:cart-price-drop): a broad candidate set of owned-basket lines not yet flagged for the
     * current drop. It excludes guest baskets and already-notified lines, but — unlike before — does NOT
     * filter by price itself: Product::$latestPrice is a decoy "was" price for display, not comparable to
     * BasketItem::$priceAtAdd, so whether a line is a real drop is decided by the Command
     * (Product::getEffectivePriceForVariant() vs. priceAtAdd), not by this query.
     */
    public function testFindWithUnnotifiedPriceDropExcludesGuestCartsAndAlreadyNotified(): void
    {
        $u1 = $this->user('dropped@example.test');
        $u2 = $this->user('nodrop@example.test');
        $u3 = $this->user('notified@example.test');

        $now = new DateTime();

        // Owned basket, never notified for this drop -> included (regardless of latestPrice).
        $this->priceDropItem($u1, 'dropped', 20.0, 15.0, $now);

        // Same shape, but guest basket -> excluded.
        $this->priceDropItem(null, 'guest-drop', 20.0, 15.0, $now);

        // Owned basket, latestPrice >= priceAtAdd -> still included here: that comparison is no longer made
        // by this query, only by the Command's real price check.
        $this->priceDropItem($u2, 'nodrop', 20.0, 20.0, $now);

        // Already notified for this drop (priceDropNotifiedAt bumped past createdAt) -> excluded.
        $this->priceDropItem($u3, 'notified', 20.0, 15.0, $now, (new DateTime())->modify('+1 minute'));

        $this->em->flush();

        $repo = $this->em->getRepository(BasketItem::class);
        $results = $repo->findWithUnnotifiedPriceDrop();

        self::assertSame(
            ['dropped', 'nodrop'],
            array_map(static fn (BasketItem $i) => $i->getProduct()->getUid(), $results),
        );
    }
}

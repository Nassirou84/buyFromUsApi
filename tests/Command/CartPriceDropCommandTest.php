<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Message\CartPriceDropMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:cart-price-drop emails users whose basket item's product has really dropped below the
 * price the line was added at, respecting their cart-price-drop opt-in, the 3-day cooldown
 * (MarketingEmailService), per-item dedup (BasketItem::priceDropNotifiedAt) and an active price lock
 * (BasketItem::isPriceLocked(), since checkout still charges priceAtAdd while the lock holds). The real
 * current price comes from Product::getEffectivePriceForVariant(), not the decoy Product::$latestPrice
 * field, which is a "was" price for display, not the current one.
 */
final class CartPriceDropCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Category $category;
    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->persist($this->category = (new Category())->setTitle('Informatique'));
        $this->em->flush();
        $this->transport = static::getContainer()->get('messenger.transport.async_priority_low');
        $this->transport->reset();
    }

    /**
     * fullPrice is in USD; Product::getActualPrice()/getEffectivePriceForVariant() convert it to the
     * storefront currency at the live rate (>= 1), so a tiny fullPrice always yields a small converted
     * price and a huge fullPrice always yields a converted price far above any realistic priceAtAdd.
     */
    private function product(string $uid, float $fullPrice): Product
    {
        return (new Product())
            ->setUid($uid)
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('Brand')
            ->setUsdPrice(10.0)
            ->setFullPrice($fullPrice)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setSlug('product-' . $uid)
            ->setCategory($this->category);
    }

    private function user(string $email, ?UserProfile $profile): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User');
        $this->em->persist($user);

        if (null !== $profile) {
            $profile->setUser($user);
            $user->setUserProfile($profile);
            $this->em->persist($profile);
        }

        return $user;
    }

    private function basketItem(
        User $user,
        Product $product,
        float $priceAtAdd,
        ?DateTime $createdAt = null,
        ?DateTime $priceDropNotifiedAt = null,
        ?DateTime $priceLockedUntil = null,
    ): BasketItem {
        $basket = (new Basket())->setUid('basket-' . $product->getUid())->setUser($user);
        $this->em->persist($basket);

        $createdAt ??= new DateTime('-2 days');
        $item = (new BasketItem())
            ->setProduct($product)
            ->setBasket($basket)
            ->setPriceAtAdd($priceAtAdd)
            ->setQuantity(1)
            ->setCreatedAt($createdAt)
            ->setPriceDropNotifiedAt($priceDropNotifiedAt ?? $createdAt)
            ->setPriceLockedUntil($priceLockedUntil);
        $this->em->persist($item);

        return $item;
    }

    private function execCommand(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:cart-price-drop'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
    }

    public function testQueuesOneEmailPerPriceDropAndRespectsOptOutCooldownAndPerItemDedup(): void
    {
        // User A: opted in, never emailed, a real drop (tiny fullPrice vs. a huge priceAtAdd) -> queued.
        $userA = $this->user('a@example.test', new UserProfile());
        $productA = $this->product('a', 1.0);
        $this->em->persist($productA);
        $this->basketItem($userA, $productA, 1_000_000.0);

        // User B: opted out -> not queued.
        $userB = $this->user('b@example.test', (new UserProfile())->setCartPriceDrop(false));
        $productB = $this->product('b', 1.0);
        $this->em->persist($productB);
        $this->basketItem($userB, $productB, 1_000_000.0);

        // User C: opted in, but emailed 1 day ago (3d cooldown) -> not queued.
        $userC = $this->user(
            'c@example.test',
            (new UserProfile())->setCartPriceDropLastSentAt(new DateTimeImmutable('-1 day')),
        );
        $productC = $this->product('c', 1.0);
        $this->em->persist($productC);
        $this->basketItem($userC, $productC, 1_000_000.0);

        // User D: has no UserProfile row at all -> not queued, no error.
        $userD = $this->user('d@example.test', null);
        $productD = $this->product('d', 1.0);
        $this->em->persist($productD);
        $this->basketItem($userD, $productD, 1_000_000.0);

        // User E: opted in, cooldown lapsed long ago, but this specific item was already notified for this
        // drop (priceDropNotifiedAt bumped past createdAt) -> not queued, even though the per-user cooldown
        // has lapsed.
        $userE = $this->user(
            'e@example.test',
            (new UserProfile())->setCartPriceDropLastSentAt(new DateTimeImmutable('-10 days')),
        );
        $productE = $this->product('e', 1.0);
        $this->em->persist($productE);
        $createdAtE = new DateTime('-10 days');
        $this->basketItem($userE, $productE, 1_000_000.0, $createdAtE, (clone $createdAtE)->modify('+1 minute'));

        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(CartPriceDropMessage::class, $message);
        self::assertSame('a@example.test', $message->email);

        $expectedNewPrice = $productA->getEffectivePriceForVariant(null, 1);
        self::assertNotNull($expectedNewPrice);
        self::assertLessThan(1_000_000.0, $expectedNewPrice, 'the computed current price is really below priceAtAdd');
        $expectedDiscount = (int) round(((1_000_000.0 - $expectedNewPrice) / 1_000_000.0) * 100);
        self::assertSame($expectedDiscount, $message->maxDiscountPercent);
        self::assertSame($expectedNewPrice, $message->items[0]['newPrice']);

        $this->em->clear();

        $userAReloaded = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userAReloaded->getUserProfile()->getCartPriceDropLastSentAt(), 'the per-user cooldown is stamped');

        $basketA = $this->em->getRepository(Basket::class)->findOneBy(['uid' => 'basket-a']);
        $itemA = $basketA->getBasketItems()->first();
        self::assertNotFalse($itemA);
        self::assertGreaterThan($itemA->getCreatedAt(), $itemA->getPriceDropNotifiedAt(), 'the per-item dedup stamp is persisted');
    }

    public function testPriceLockedItemIsSkippedEvenWithARealDrop(): void
    {
        $user = $this->user('locked@example.test', new UserProfile());
        $product = $this->product('locked', 1.0);
        $this->em->persist($product);
        // Would be a huge real drop if not locked: checkout still charges priceAtAdd while locked, so no
        // email should promise a price that isn't actually applied yet.
        $item = $this->basketItem($user, $product, 1_000_000.0, null, null, new DateTime('+5 days'));
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());

        $this->em->clear();
        $userReloaded = $this->em->getRepository(User::class)->findOneBy(['email' => 'locked@example.test']);
        self::assertNull($userReloaded->getUserProfile()->getCartPriceDropLastSentAt(), 'nothing dispatched means nothing marked sent');

        $basket = $this->em->getRepository(Basket::class)->findOneBy(['uid' => 'basket-locked']);
        $reloadedItem = $basket->getBasketItems()->first();
        self::assertNotFalse($reloadedItem);
        self::assertSame($item->getCreatedAt()?->getTimestamp(), $reloadedItem->getPriceDropNotifiedAt()?->getTimestamp(), 'the dedup stamp is untouched since nothing was notified');
    }

    public function testNoActualPriceDropIsCorrectlyExcluded(): void
    {
        $user = $this->user('nodrop@example.test', new UserProfile());
        // A normal fullPrice converts to a much higher current price than this tiny priceAtAdd, so there is
        // no real drop: Product::$latestPrice (the old, decoy comparison) is never even read here.
        $product = $this->product('nodrop', 12.0);
        $this->em->persist($product);
        $this->basketItem($user, $product, 0.01);
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());

        $this->em->clear();
        $userReloaded = $this->em->getRepository(User::class)->findOneBy(['email' => 'nodrop@example.test']);
        self::assertNull($userReloaded->getUserProfile()->getCartPriceDropLastSentAt(), 'nothing dispatched means nothing marked sent');
    }
}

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
 * app:marketing:cart-price-drop emails users whose basket item price dropped, respecting their
 * cart-price-drop opt-in, the 3-day cooldown (MarketingEmailService), and per-item dedup
 * (BasketItem::priceDropNotifiedAt).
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

    private function product(string $uid, float $latestPrice): Product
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
            ->setLatestPrice($latestPrice);
    }

    private function userWithPriceDrop(
        string $email,
        ?UserProfile $profile,
        string $productUid,
        float $priceAtAdd = 20.0,
        float $latestPrice = 15.0,
        ?DateTime $createdAt = null,
        ?DateTime $priceDropNotifiedAt = null,
    ): User {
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

        $basket = (new Basket())->setUid('basket-' . $productUid)->setUser($user);
        $this->em->persist($basket);

        $product = $this->product($productUid, $latestPrice);
        $this->em->persist($product);

        $createdAt ??= new DateTime('-2 days');
        $item = (new BasketItem())
            ->setProduct($product)
            ->setBasket($basket)
            ->setPriceAtAdd($priceAtAdd)
            ->setQuantity(1)
            ->setCreatedAt($createdAt)
            ->setPriceDropNotifiedAt($priceDropNotifiedAt ?? $createdAt);
        $this->em->persist($item);

        return $user;
    }

    public function testQueuesOneEmailPerPriceDropAndRespectsOptOutCooldownAndPerItemDedup(): void
    {
        // User A: opted in, never emailed, price dropped -> queued.
        $this->userWithPriceDrop('a@example.test', new UserProfile(), 'a');

        // User B: opted out -> not queued.
        $this->userWithPriceDrop('b@example.test', (new UserProfile())->setCartPriceDrop(false), 'b');

        // User C: opted in, but emailed 1 day ago (3d cooldown) -> not queued.
        $this->userWithPriceDrop(
            'c@example.test',
            (new UserProfile())->setCartPriceDropLastSentAt(new DateTimeImmutable('-1 day')),
            'c',
        );

        // User D: has no UserProfile row at all -> not queued, no error.
        $this->userWithPriceDrop('d@example.test', null, 'd');

        // User E: opted in, cooldown lapsed long ago, but this specific item was already notified for this
        // drop (priceDropNotifiedAt bumped past createdAt) -> not queued, even though the per-user cooldown
        // has lapsed.
        $createdAtE = new DateTime('-10 days');
        $this->userWithPriceDrop(
            'e@example.test',
            (new UserProfile())->setCartPriceDropLastSentAt(new DateTimeImmutable('-10 days')),
            'e',
            20.0,
            15.0,
            $createdAtE,
            (clone $createdAtE)->modify('+1 minute'),
        );

        $this->em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:cart-price-drop'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(CartPriceDropMessage::class, $message);
        self::assertSame('a@example.test', $message->email);
        self::assertSame(25, $message->maxDiscountPercent);

        $this->em->clear();

        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getCartPriceDropLastSentAt(), 'the per-user cooldown is stamped');

        $basketA = $this->em->getRepository(Basket::class)->findOneBy(['uid' => 'basket-a']);
        $itemA = $basketA->getBasketItems()->first();
        self::assertNotFalse($itemA);
        self::assertGreaterThan($itemA->getCreatedAt(), $itemA->getPriceDropNotifiedAt(), 'the per-item dedup stamp is persisted');
    }
}

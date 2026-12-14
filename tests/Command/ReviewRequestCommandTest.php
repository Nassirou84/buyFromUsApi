<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\Rating;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Enumeration\OrderStatusEnum;
use App\Message\ReviewRequestMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:review-request emails customers whose order was delivered at least 5 days (and at most
 * 60 days) ago, asking them to review the products they haven't rated yet, respecting their
 * review-request opt-in and the 7-day cooldown (MarketingEmailService). Among a user's qualifying
 * orders, the oldest one that still has an unrated item is used — an older, already fully-rated order
 * does not block a newer one.
 */
final class ReviewRequestCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Category $category;
    private InMemoryTransport $transport;
    private int $productSeq = 0;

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

    private function product(): Product
    {
        $uid = 'P-' . (++$this->productSeq);

        return (new Product())
            ->setUid($uid)
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('Brand')
            ->setUsdPrice(10.0)
            ->setFullPrice(12.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setSlug('product-' . strtolower($uid))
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

    private function orderDeliveredAt(User $customer, string $uid, string $deliveredAt): Order
    {
        $order = (new Order())
            ->setUid($uid)
            ->setStatus(OrderStatusEnum::DELIVERED->value)
            ->setIsPaidSuccessfully(true)
            ->setOrderPrice(100.0)
            ->setFullName($customer->getFullName())
            ->setEmail((string) $customer->getEmail())
            ->setStreet('1 Rue du Test')
            ->setCity('Abidjan')
            ->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))
            ->setCustomer($customer)
            ->setDeliveredAt(new DateTime($deliveredAt));
        $this->em->persist($order);

        return $order;
    }

    private function orderItem(Order $order, Product $product): OrderItem
    {
        $item = (new OrderItem())
            ->setProduct($product)
            ->setQuantity(1)
            ->setUnitPrice(10.0);
        $order->addProduct($item);
        $this->em->persist($item);

        return $item;
    }

    private function rating(Order $order, Product $product, User $ratedBy): void
    {
        $rating = (new Rating())
            ->setUid(substr(bin2hex(random_bytes(6)), 0, 12))
            ->setRate(5)
            ->setIsLive(true)
            ->setProduct($product)
            ->setRatedBy($ratedBy)
            ->setCurrentOrder($order)
            ->setCreatedAt(new DateTime());
        $this->em->persist($rating);
    }

    private function execCommand(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:review-request'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
    }

    public function testQueuesReviewRequestForDeliveredOrderWithUnratedItem(): void
    {
        $user = $this->user('a@example.test', new UserProfile());
        $order = $this->orderDeliveredAt($user, 'ORD-A', '-6 days');
        $product = $this->product();
        $this->em->persist($product);
        $this->orderItem($order, $product);
        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(ReviewRequestMessage::class, $message);
        self::assertSame('a@example.test', $message->email);
        self::assertSame('Test User', $message->fullName);
        self::assertSame('ORD-A', $message->orderRef);
        self::assertCount(1, $message->items);
        self::assertSame('Product ' . $product->getUid(), $message->items[0]['title']);
        self::assertStringContainsString('/review-product/ORD-A', $message->items[0]['reviewUrl']);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getReviewRequestLastSentAt(), 'the cooldown is stamped');
    }

    public function testOptedOutUserIsNotQueued(): void
    {
        $user = $this->user('b@example.test', (new UserProfile())->setReviewRequest(false));
        $order = $this->orderDeliveredAt($user, 'ORD-B', '-6 days');
        $product = $this->product();
        $this->em->persist($product);
        $this->orderItem($order, $product);
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testInsideCooldownIsNotQueued(): void
    {
        $user = $this->user(
            'c@example.test',
            (new UserProfile())->setReviewRequestLastSentAt(new DateTimeImmutable('-1 day')),
        );
        $order = $this->orderDeliveredAt($user, 'ORD-C', '-6 days');
        $product = $this->product();
        $this->em->persist($product);
        $this->orderItem($order, $product);
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testUserWithoutProfileDoesNotCrashAndIsNotQueued(): void
    {
        $user = $this->user('d@example.test', null);
        $order = $this->orderDeliveredAt($user, 'ORD-D', '-6 days');
        $product = $this->product();
        $this->em->persist($product);
        $this->orderItem($order, $product);
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testOrderWithOnlyAlreadyRatedItemsIsExcluded(): void
    {
        $user = $this->user('e@example.test', new UserProfile());
        $order = $this->orderDeliveredAt($user, 'ORD-E', '-6 days');
        $product = $this->product();
        $this->em->persist($product);
        $this->orderItem($order, $product);
        $this->em->flush();
        $this->rating($order, $product, $user);
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());

        $this->em->clear();
        $userE = $this->em->getRepository(User::class)->findOneBy(['email' => 'e@example.test']);
        self::assertNull($userE->getUserProfile()->getReviewRequestLastSentAt(), 'nothing dispatched means nothing marked sent either');
    }

    public function testOnlyTheOldestOfTwoQualifyingOrdersIsUsed(): void
    {
        $user = $this->user('f@example.test', new UserProfile());
        $olderOrder = $this->orderDeliveredAt($user, 'ORD-F-OLD', '-10 days');
        $olderProduct = $this->product();
        $this->em->persist($olderProduct);
        $this->orderItem($olderOrder, $olderProduct);

        $newerOrder = $this->orderDeliveredAt($user, 'ORD-F-NEW', '-6 days');
        $newerProduct = $this->product();
        $this->em->persist($newerProduct);
        $this->orderItem($newerOrder, $newerProduct);

        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(ReviewRequestMessage::class, $message);
        self::assertSame('ORD-F-OLD', $message->orderRef);
        self::assertCount(1, $message->items);
        self::assertSame('Product ' . $olderProduct->getUid(), $message->items[0]['title']);
    }

    public function testFullyRatedOlderOrderDoesNotBlockANewerOrderWithAnUnratedItem(): void
    {
        $user = $this->user('g@example.test', new UserProfile());

        $olderOrder = $this->orderDeliveredAt($user, 'ORD-G-OLD', '-10 days');
        $olderProduct = $this->product();
        $this->em->persist($olderProduct);
        $this->orderItem($olderOrder, $olderProduct);

        $newerOrder = $this->orderDeliveredAt($user, 'ORD-G-NEW', '-6 days');
        $newerProduct = $this->product();
        $this->em->persist($newerProduct);
        $this->orderItem($newerOrder, $newerProduct);

        $this->em->flush();
        // The older order is already fully rated; only the newer one still has an unrated item.
        $this->rating($olderOrder, $olderProduct, $user);
        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(ReviewRequestMessage::class, $message);
        self::assertSame('ORD-G-NEW', $message->orderRef, 'the fully-rated older order is skipped in favor of the newer one');
        self::assertCount(1, $message->items);
        self::assertSame('Product ' . $newerProduct->getUid(), $message->items[0]['title']);
    }
}

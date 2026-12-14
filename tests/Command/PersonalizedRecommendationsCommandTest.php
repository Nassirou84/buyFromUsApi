<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Entity\Wishlist;
use App\Exception\ElasticsearchException;
use App\Message\PersonalizedRecommendationsMessage;
use App\Service\ProductSearchService;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:personalized-recommendations emails users active in the last 30 days with products similar
 * to their most recent order or wishlist addition (whichever is newer), respecting their opt-in and the
 * 14-day cooldown (MarketingEmailService).
 */
final class PersonalizedRecommendationsCommandTest extends KernelTestCase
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

    /** @param list<string> $keywords */
    private function product(array $keywords = ['default-keyword']): Product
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
            ->setCategory($this->category)
            ->setKeywords($keywords);
    }

    private function activeUser(string $email, ?UserProfile $profile, string $lastLoginAt = '-1 day'): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User')
            ->setLastLoginAt(new DateTime($lastLoginAt));
        $this->em->persist($user);

        if (null !== $profile) {
            $profile->setUser($user);
            $user->setUserProfile($profile);
            $this->em->persist($profile);
        }

        return $user;
    }

    private function orderWithItem(User $customer, string $uid, Product $product, string $createdAt): OrderItem
    {
        $order = (new Order())
            ->setUid($uid)
            ->setStatus('pending')
            ->setIsPaidSuccessfully(true)
            ->setOrderPrice(100.0)
            ->setFullName($customer->getFullName())
            ->setEmail((string) $customer->getEmail())
            ->setStreet('1 Rue du Test')
            ->setCity('Abidjan')
            ->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))
            ->setCustomer($customer)
            ->setCreatedAt(new DateTime($createdAt));
        $this->em->persist($order);

        $item = (new OrderItem())
            ->setProduct($product)
            ->setQuantity(1)
            ->setUnitPrice(10.0);
        $order->addProduct($item);
        $this->em->persist($item);

        return $item;
    }

    private function wishlist(User $user, Product $product, string $createdAt): Wishlist
    {
        $wishlist = (new Wishlist())
            ->setUser($user)
            ->setProduct($product)
            ->setPriceAtAdd(10.0)
            ->setCreatedAt(new DateTime($createdAt));
        $this->em->persist($wishlist);

        return $wishlist;
    }

    /** @return \PHPUnit\Framework\MockObject\MockObject&ProductSearchService */
    private function mockSearch(): ProductSearchService
    {
        $search = $this->createMock(ProductSearchService::class);
        static::getContainer()->set(ProductSearchService::class, $search);

        return $search;
    }

    private function execCommand(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:personalized-recommendations'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
    }

    public function testQueuesEmailFromOrderHistorySeedAndStampsCooldown(): void
    {
        $user = $this->activeUser('a@example.test', new UserProfile());
        $product = $this->product(['laptop']);
        $this->em->persist($product);
        $this->orderWithItem($user, 'ORD-A', $product, '-10 days');
        $this->em->flush();

        $recommended = [
            ['title' => 'Recommended 1', 'coverImage' => 'img-1.jpg', 'actualPrice' => 19.99],
            ['title' => 'Recommended 2', 'coverImage' => 'img-2.jpg', 'actualPrice' => 29.99],
            ['title' => 'Recommended 3', 'coverImage' => 'img-3.jpg', 'actualPrice' => 39.99],
            ['title' => 'Recommended 4', 'coverImage' => 'img-4.jpg', 'actualPrice' => 49.99],
            ['title' => 'Recommended 5', 'coverImage' => 'img-5.jpg', 'actualPrice' => 59.99],
        ];
        $this->mockSearch()->expects(self::once())->method('similar')
            ->with($product->getId(), ['laptop'])
            ->willReturn(['totalItems' => 5, 'member' => $recommended]);

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(PersonalizedRecommendationsMessage::class, $message);
        self::assertSame('a@example.test', $message->email);
        self::assertSame('Test User', $message->fullName);
        self::assertCount(4, $message->items, 'at most 4 items are taken');
        self::assertSame([
            'title' => 'Recommended 1',
            'image' => 'img-1.jpg',
            'price' => 19.99,
            'variant' => null,
        ], $message->items[0]);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getPersonalizedRecommendationsLastSentAt(), 'the cooldown is stamped');
    }

    public function testDealPriceTakesPrecedenceOverActualPriceWhenBothAreSet(): void
    {
        $user = $this->activeUser('deal@example.test', new UserProfile());
        $product = $this->product(['laptop']);
        $this->em->persist($product);
        $this->orderWithItem($user, 'ORD-DEAL', $product, '-10 days');
        $this->em->flush();

        $this->mockSearch()->expects(self::once())->method('similar')
            ->with($product->getId(), ['laptop'])
            ->willReturn(['totalItems' => 1, 'member' => [
                ['title' => 'On deal', 'coverImage' => 'img.jpg', 'actualPrice' => 29.99, 'dealPrice' => 19.99],
            ]]);

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(PersonalizedRecommendationsMessage::class, $message);
        self::assertSame(19.99, $message->items[0]['price'], 'dealPrice wins over actualPrice when the card is on a deal');
    }

    public function testOptedOutUserIsNotQueued(): void
    {
        $user = $this->activeUser('b@example.test', (new UserProfile())->setPersonalizedRecommendations(false));
        $product = $this->product(['laptop']);
        $this->em->persist($product);
        $this->orderWithItem($user, 'ORD-B', $product, '-10 days');
        $this->em->flush();

        $this->mockSearch()->expects(self::never())->method('similar');

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testInsideCooldownIsNotQueued(): void
    {
        $user = $this->activeUser(
            'c@example.test',
            (new UserProfile())->setPersonalizedRecommendationsLastSentAt(new DateTimeImmutable('-1 day')),
        );
        $product = $this->product(['laptop']);
        $this->em->persist($product);
        $this->orderWithItem($user, 'ORD-C', $product, '-10 days');
        $this->em->flush();

        $this->mockSearch()->expects(self::never())->method('similar');

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testUserWithoutProfileDoesNotCrashAndIsNotQueued(): void
    {
        $user = $this->activeUser('d@example.test', null);
        $product = $this->product(['laptop']);
        $this->em->persist($product);
        $this->orderWithItem($user, 'ORD-D', $product, '-10 days');
        $this->em->flush();

        $this->mockSearch()->expects(self::never())->method('similar');

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testWishlistOnlyHistorySeedsFromWishlistProduct(): void
    {
        $user = $this->activeUser('e@example.test', new UserProfile());
        $product = $this->product(['headphones']);
        $this->em->persist($product);
        $this->wishlist($user, $product, '-5 days');
        $this->em->flush();

        $this->mockSearch()->expects(self::once())->method('similar')
            ->with($product->getId(), ['headphones'])
            ->willReturn(['totalItems' => 1, 'member' => [
                ['title' => 'Rec', 'coverImage' => 'img.jpg', 'actualPrice' => 9.99],
            ]]);

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(PersonalizedRecommendationsMessage::class, $message);
        self::assertCount(1, $message->items);
        self::assertSame('Rec', $message->items[0]['title']);
    }

    public function testBothHistoriesPickTheNewerOneAsSeed(): void
    {
        $user = $this->activeUser('f@example.test', new UserProfile());

        $orderProduct = $this->product(['keyboard']);
        $this->em->persist($orderProduct);
        $this->orderWithItem($user, 'ORD-F', $orderProduct, '-20 days');

        $wishlistProduct = $this->product(['mouse']);
        $this->em->persist($wishlistProduct);
        $this->wishlist($user, $wishlistProduct, '-2 days');

        $this->em->flush();

        $this->mockSearch()->expects(self::once())->method('similar')
            ->with($wishlistProduct->getId(), ['mouse'])
            ->willReturn(['totalItems' => 1, 'member' => [
                ['title' => 'Rec', 'coverImage' => 'img.jpg', 'actualPrice' => 9.99],
            ]]);

        $this->execCommand();

        self::assertCount(1, $this->transport->getSent());
    }

    public function testEmptySimilarResultsSkipsUserButContinuesToTheNextOne(): void
    {
        $userWithNoResults = $this->activeUser('g@example.test', new UserProfile());
        $emptyProduct = $this->product(['nothing-similar']);
        $this->em->persist($emptyProduct);
        $this->orderWithItem($userWithNoResults, 'ORD-G', $emptyProduct, '-10 days');

        $userWithResults = $this->activeUser('h@example.test', new UserProfile());
        $normalProduct = $this->product(['normal']);
        $this->em->persist($normalProduct);
        $this->orderWithItem($userWithResults, 'ORD-H', $normalProduct, '-10 days');

        $this->em->flush();

        $emptyProductId = $emptyProduct->getId();
        $search = $this->mockSearch();
        $search->method('similar')->willReturnCallback(
            static function (int $productId) use ($emptyProductId): array {
                if ($productId === $emptyProductId) {
                    return ['totalItems' => 0, 'member' => []];
                }

                return ['totalItems' => 1, 'member' => [
                    ['title' => 'Rec', 'coverImage' => 'img.jpg', 'actualPrice' => 9.99],
                ]];
            },
        );

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent, 'only the user whose similar() call returned results is queued');
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(PersonalizedRecommendationsMessage::class, $message);
        self::assertSame('h@example.test', $message->email);
    }

    public function testSimilarThrowingSkipsUserWithoutCrashing(): void
    {
        $user = $this->activeUser('i@example.test', new UserProfile());
        $product = $this->product(['laptop']);
        $this->em->persist($product);
        $this->orderWithItem($user, 'ORD-I', $product, '-10 days');
        $this->em->flush();

        $this->mockSearch()->method('similar')->willThrowException(new ElasticsearchException('down'));

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\Rating;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Service\RatingSummaryService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * GET /api/admin/ratings/summary: the figures shown above the admin ratings list.
 */
final class AdminRatingSummaryTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        foreach (['admin' => [User::ROLE_ADMIN], 'customer' => []] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $users[$name] = $user;
        }
        $category = (new Category())->setTitle('Mode');
        $em->persist($category);
        $product = (new Product())->setUid('P-1')->setTitle('Robe')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
            ->setCategory($category)->setSlug('robe');
        $em->persist($product);
        $order = (new Order())->setUid('O-1')->setStatus(OrderStatusEnum::DELIVERED->value)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('customer@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setCustomer($users['customer']);
        $em->persist($order);
        $em->flush();

        $this->ids = ['admin' => (int) $users['admin']->getId(), 'customer' => (int) $users['customer']->getId(), 'product' => (int) $product->getId(), 'order' => (int) $order->getId()];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function rating(int $rate, bool $live, string $createdAt, ?string $content = null): void
    {
        $em = $this->em();
        $rating = (new Rating())->setUid(substr(bin2hex(random_bytes(6)), 0, 12))->setRate($rate)->setIsLive($live)
            ->setContent($content)->setCreatedAt(new DateTime($createdAt))
            ->setProduct($em->find(Product::class, $this->ids['product']))
            ->setRatedBy($em->find(User::class, $this->ids['customer']))
            ->setCurrentOrder($em->find(Order::class, $this->ids['order']));
        $em->persist($rating);
        $em->flush();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(?string $as): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->ids[$as]), 'api');
        }
        $client->request('GET', '/api/admin/ratings/summary', [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    public function testOnlyAdminsCanReadTheSummary(): void
    {
        self::assertSame(401, $this->request(null)[0]);
        self::assertSame(403, $this->request('customer')[0]);
    }

    public function testTheSummaryAddsUpTheRatings(): void
    {
        $this->rating(5, true, '-1 day', 'Super produit');
        $this->rating(4, true, '-2 days', '');
        $this->rating(1, true, '-10 days', '   ');
        $this->rating(5, true, '-40 days', 'Bien');
        $this->rating(3, false, '-3 days', 'Correct');
        $this->rating(2, false, '-50 days');

        [$status, $summary] = $this->request('admin');

        self::assertSame(200, $status);
        // Live ratings only: (5 + 4 + 1 + 5) / 4, and (5 + 4 + 1) / 3 over the last 30 days.
        self::assertEquals(['rating' => 3.75, 'liveCount' => 4, 'recentRating' => 3.33, 'recentCount' => 3, 'periodDays' => 30], $summary['average']);
        self::assertSame(2, $summary['pending']['count']);
        self::assertSame((new DateTime('-50 days'))->format('Y-m-d'), substr((string) $summary['pending']['oldestCreatedAt'], 0, 10));
        // Blank comments do not count as comments.
        self::assertSame(['count' => 4, 'previousCount' => 2, 'withComment' => 2, 'periodDays' => 30], $summary['newRatings']);
        self::assertEquals([
            'stars' => ['5' => 2, '4' => 1, '3' => 0, '2' => 0, '1' => 1],
            'positiveShare' => 75.0,
            'negativeShare' => 25.0,
        ], $summary['distribution']);
    }

    public function testNoLiveRatingsMeansNoAverage(): void
    {
        $this->rating(4, false, '-1 day');

        [, $summary] = $this->request('admin');

        self::assertNull($summary['average']['rating']);
        self::assertNull($summary['distribution']['positiveShare']);
        self::assertSame(1, $summary['pending']['count']);
    }

    public function testTheSummaryIsCachedForFiveMinutes(): void
    {
        $clock = new MockClock();
        $service = new RatingSummaryService($this->em(), new ArrayAdapter(0, false, 0, 0, $clock));

        self::assertSame(0, $service->getSummary()['pending']['count']);
        $this->rating(3, false, 'now');

        $clock->sleep(RatingSummaryService::CACHE_TTL - 1);
        self::assertSame(0, $service->getSummary()['pending']['count'], 'Still the cached figures within five minutes.');

        $clock->sleep(2);
        self::assertSame(1, $service->getSummary()['pending']['count'], 'Recomputed once the five minutes are over.');
    }

    public function testPublishingARatingRefreshesTheSummary(): void
    {
        $cache = new ArrayAdapter();
        $service = new RatingSummaryService($this->em(), $cache);
        $this->rating(4, false, '-1 day');
        self::assertSame(1, $service->getSummary()['pending']['count']);

        // What PATCH /api/admin/ratings/{uid}/live does once the rating is published.
        $rating = $this->em()->getRepository(Rating::class)->findOneBy([]);
        $rating->setIsLive(true);
        $this->em()->flush();
        $service->invalidate();

        self::assertSame(0, $service->getSummary()['pending']['count']);
        self::assertSame(1, $service->getSummary()['average']['liveCount']);
    }

    public function testThePublishEndpointStillAnswers(): void
    {
        $this->rating(4, false, '-1 day');
        $uid = (string) $this->em()->getRepository(Rating::class)->findOneBy([])?->getUid();

        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($this->em()->find(User::class, $this->ids['admin']), 'api');
        $client->request('PATCH', '/api/admin/ratings/' . $uid . '/live', [], [], ['CONTENT_TYPE' => 'application/json'], '{"isLive": true}');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->request('admin')[1]['pending']['count']);
    }
}

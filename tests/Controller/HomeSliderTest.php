<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\DealCampaign;
use App\Entity\Product;
use App\Entity\ProductCollection;
use App\Entity\User;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The homepage sliders: set up per platform (web, mobile) by admins, read by anyone.
 */
final class HomeSliderTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $userIds = [];

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $users = [];
        foreach (['admin' => [User::ROLE_ADMIN], 'customer' => []] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $users[$name] = $user;
        }

        $category = (new Category())->setTitle('Mode');
        $em->persist($category);
        $entities = [];
        foreach (['Chemise' => true, 'Veste' => true, 'Ancien' => false] as $title => $available) {
            $entities[$title] = (new Product())->setUid('P-' . $title)->setTitle($title)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(20.0)->setFullPrice(20.0)->setIsAvailable($available)->setProductCondition('new')
                ->setCategory($category)->setSlug(strtolower($title));
        }
        $entities['live-deal'] = (new DealCampaign())->setTitle('Soldes')->setSlug('soldes')
            ->setStartsAt(new DateTimeImmutable('-1 day'))->setEndsAt(new DateTimeImmutable('+1 day'))->setIsActive(true);
        $entities['ended-deal'] = (new DealCampaign())->setTitle('Noel')->setSlug('noel')
            ->setStartsAt(new DateTimeImmutable('-5 days'))->setEndsAt(new DateTimeImmutable('-1 day'))->setIsActive(true);
        $entities['summer'] = (new ProductCollection())->setTitle('Ete')->setColor('#004AC6')->setIsActive(true);
        $entities['hidden'] = (new ProductCollection())->setTitle('Brouillon')->setColor('#004AC6')->setIsActive(false);
        foreach ($entities as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $this->userIds = array_map(static fn (User $u): int => (int) $u->getId(), $users);
        $this->ids = array_map(static fn (object $e): int => (int) $e->getId(), $entities);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(?string $as, string $method, string $uri, ?array $body = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->userIds[$as]), 'api');
        }
        $client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    /**
     * @return list<mixed> the titles of the slides the platform shows
     *
     * @phpstan-impure
     */
    private function slideTitles(string $platform): array
    {
        $slides = $this->request(null, 'GET', '/api/home-slider/' . $platform)[1]['slides'] ?? [];

        return array_column(is_array($slides) ? $slides : [], 'title');
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function save(string $platform, array $settings): array
    {
        return $this->request('admin', 'PUT', '/api/admin/home-sliders/' . $platform, $settings + ['isActive' => true, 'intervalSeconds' => 5]);
    }

    public function testOnlyAdminsSetUpTheSliders(): void
    {
        foreach ([[null, 401], ['customer', 403]] as [$as, $status]) {
            self::assertSame($status, $this->request($as, 'GET', '/api/admin/home-sliders')[0]);
            self::assertSame($status, $this->request($as, 'PUT', '/api/admin/home-sliders/web', ['mode' => 'deals'])[0]);
        }
    }

    public function testEachPlatformStartsOffAndIsSavedOnItsOwn(): void
    {
        [$status, $body] = $this->request('admin', 'GET', '/api/admin/home-sliders');
        self::assertSame(200, $status);
        self::assertSame(['web', 'mobile'], array_column($body['sliders'], 'platform'));
        self::assertFalse($body['sliders'][0]['isActive']);
        self::assertSame([], $this->request(null, 'GET', '/api/home-slider/web')[1]['slides']);

        [$status] = $this->save('web', ['mode' => 'products', 'title' => 'Nouveautés', 'itemIds' => [$this->ids['Veste'], $this->ids['Chemise']]]);
        self::assertSame(200, $status);
        [$status] = $this->save('mobile', ['mode' => 'collections', 'itemIds' => [$this->ids['summer']]]);
        self::assertSame(200, $status);

        $web = $this->request(null, 'GET', '/api/home-slider/web')[1];
        self::assertSame(['products', 'Nouveautés'], [$web['mode'], $web['title']]);
        // In the order the admin picked.
        self::assertSame(['Veste', 'Chemise'], array_column($web['slides'], 'title'));
        self::assertSame('product', $web['slides'][0]['type']);
        self::assertSame('veste', $web['slides'][0]['slug']);

        $mobile = $this->request(null, 'GET', '/api/home-slider/mobile')[1];
        self::assertSame(['collection'], array_column($mobile['slides'], 'type'));
    }

    public function testHiddenItemsStayListedForTheAdminButAreNotShown(): void
    {
        $this->save('web', ['mode' => 'products', 'itemIds' => [$this->ids['Ancien'], $this->ids['Chemise']]]);

        self::assertSame(['Chemise'], $this->slideTitles('web'));
        $admin = $this->request('admin', 'GET', '/api/admin/home-sliders')[1]['sliders'][0];
        self::assertSame([false, true], array_column($admin['items'], 'visible'));
        self::assertSame('product_unavailable', $admin['items'][0]['hiddenReason']);
    }

    public function testTheDealsShowcaseShowsEveryLiveDealWhenNoneIsPicked(): void
    {
        [$status] = $this->save('mobile', ['mode' => 'deals', 'itemIds' => []]);
        self::assertSame(200, $status);

        self::assertSame(['Soldes'], $this->slideTitles('mobile'));

        $this->save('mobile', ['mode' => 'deals', 'itemIds' => [$this->ids['ended-deal'], $this->ids['live-deal']]]);
        self::assertSame(['Soldes'], $this->slideTitles('mobile'));
        $admin = $this->request('admin', 'GET', '/api/admin/home-sliders')[1]['sliders'][1];
        self::assertSame('deal_ended', $admin['items'][0]['hiddenReason']);
    }

    public function testATurnedOffSliderShowsNothing(): void
    {
        $this->save('web', ['mode' => 'collections', 'itemIds' => [$this->ids['summer']], 'isActive' => false]);

        self::assertSame([], $this->request(null, 'GET', '/api/home-slider/web')[1]['slides']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSettings(): iterable
    {
        yield 'unknown mode' => [['mode' => 'banners', 'itemIds' => []], 'invalid_mode'];
        yield 'interval too short' => [['mode' => 'deals', 'itemIds' => [], 'intervalSeconds' => 1], 'invalid_interval'];
        yield 'items not ids' => [['mode' => 'products', 'itemIds' => ['a']], 'invalid_items'];
        yield 'nothing to show' => [['mode' => 'products', 'itemIds' => []], 'items_required'];
        yield 'title too long' => [['mode' => 'deals', 'itemIds' => [], 'title' => str_repeat('a', 121)], 'title_too_long'];
        yield 'too many items' => [['mode' => 'products', 'itemIds' => range(1, 13)], 'too_many_items'];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('invalidSettings')]
    public function testRefusesInvalidSettings(array $settings, string $error): void
    {
        [$status, $body] = $this->request('admin', 'PUT', '/api/admin/home-sliders/web', $settings + ['isActive' => true, 'intervalSeconds' => 5]);

        self::assertSame([422, $error], [$status, $body['error'] ?? null]);
    }

    public function testRefusesIdsOfAnotherKind(): void
    {
        // A collection id is not a product.
        [$status, $body] = $this->save('web', ['mode' => 'products', 'itemIds' => [$this->ids['Chemise'], 999]]);

        self::assertSame([422, 'unknown_items', [999]], [$status, $body['error'], $body['ids']]);
    }

    public function testUnknownPlatformIsNotFound(): void
    {
        self::assertSame(404, $this->request(null, 'GET', '/api/home-slider/tablet')[0]);
    }
}

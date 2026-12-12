<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Command\FillCollectionSlugsCommand;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\ProductCollection;
use App\Entity\ProductCollectionItem;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

use const JSON_THROW_ON_ERROR;

/**
 * Collection types (standard, or gift for the app's Discover > Gifts section, embedded with their products) and
 * slugs (the public collection pages are found by them).
 */
final class CollectionTypeAndSlugTest extends WebTestCase
{
    private int $adminId;

    /** @var array<string, int> product ids by title */
    private array $productIds = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $admin = (new User())->setEmail('admin@test.com')->setFirstName('Test')->setLastName('Admin')->setRoles([User::ROLE_ADMIN])->setPassword('x');
        $em->persist($admin);
        $category = (new Category())->setTitle('Cadeaux');
        $em->persist($category);
        $products = [];
        foreach (['Montre' => true, 'Parfum' => true, 'Ancien' => false, 'Bougie' => true] as $title => $available) {
            $products[$title] = (new Product())->setUid('P-' . $title)->setTitle($title)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable($available)->setProductCondition('new')
                ->setCategory($category)->setSlug(strtolower($title));
            $em->persist($products[$title]);
        }
        $em->flush();
        $this->adminId = (int) $admin->getId();
        $this->productIds = array_map(static fn (Product $p): int => (int) $p->getId(), $products);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(bool $asAdmin, string $method, string $uri, ?array $body = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if ($asAdmin) {
            $client->loginUser($this->em()->find(User::class, $this->adminId), 'api');
        }
        $client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    /**
     * Creates a collection from the manager and adds these products to it, in order.
     *
     * @param array<string, mixed> $fields
     * @param list<string>         $products titles
     *
     * @return array<string, mixed> the created collection
     */
    private function create(array $fields, array $products = []): array
    {
        [$status, $collection] = $this->request(true, 'POST', '/api/admin/collections', $fields + ['color' => '#004AC6']);
        self::assertSame(201, $status, json_encode($collection, JSON_THROW_ON_ERROR));
        foreach ($products as $title) {
            $this->request(true, 'POST', '/api/admin/collections/' . $collection['id'] . '/products', ['productId' => $this->productIds[$title]]);
        }

        return $collection;
    }

    public function testCollectionsAreStandardUnlessMadeGifts(): void
    {
        self::assertSame('standard', $this->create(['title' => 'Été'])['type']);
        $gift = $this->create(['title' => 'Pour elle', 'type' => 'gift']);
        self::assertSame('gift', $gift['type']);

        [$status, $body] = $this->request(true, 'POST', '/api/admin/collections', ['title' => 'X', 'color' => '#004AC6', 'type' => 'banner']);
        self::assertSame(422, $status);
        self::assertSame('type', $body['violations'][0]['propertyPath'] ?? null);

        [, $edited] = $this->request(true, 'PATCH', '/api/admin/collections/' . $gift['id'], ['type' => 'standard']);
        self::assertSame('standard', $edited['type']);
    }

    public function testASlugIsMadeFromTheTitleAndKept(): void
    {
        $first = $this->create(['title' => 'Idées cadeaux Noël']);
        self::assertSame('idees-cadeaux-noel', $first['slug']);
        self::assertSame('idees-cadeaux-noel-2', $this->create(['title' => 'Idées Cadeaux, Noël !'])['slug'], 'unique');
        // Not taken for an id, nor for the /gifts and /homepage routes.
        self::assertSame('collection-2027', $this->create(['title' => '2027'])['slug']);
        self::assertSame('collection-gifts', $this->create(['title' => 'Gifts'])['slug']);

        // Links keep working when the title changes; the slug itself is not writable.
        [, $edited] = $this->request(true, 'PATCH', '/api/admin/collections/' . $first['id'], ['title' => 'Noël 2027', 'slug' => 'hack']);
        self::assertSame(['Noël 2027', 'idees-cadeaux-noel'], [$edited['title'], $edited['slug']]);
    }

    public function testGiftCollectionsAreListedApartWithTheirProducts(): void
    {
        $this->create(['title' => 'Été'], ['Montre']);
        $gift = $this->create(['title' => 'Pour lui', 'type' => 'gift'], ['Parfum', 'Ancien', 'Montre', 'Bougie']);
        $this->create(['title' => 'Vide', 'type' => 'gift']);
        $this->create(['title' => 'Brouillon', 'type' => 'gift', 'isActive' => false], ['Montre']);

        self::assertSame(['Été'], array_column($this->request(false, 'GET', '/api/collections')[1]['member'], 'title'));

        [$status, $body] = $this->request(false, 'GET', '/api/collections/gifts');
        self::assertSame(200, $status);
        self::assertSame(['Pour lui'], array_column($body['member'], 'title'));
        $listed = $body['member'][0];
        self::assertSame([$gift['slug'], 'gift', 4], [$listed['slug'], $listed['type'], $listed['productCount']]);
        // In the collection's order, delisted ones left out, as product cards.
        self::assertSame(['Parfum', 'Montre', 'Bougie'], array_column($listed['products'], 'title'));
        self::assertSame('/api/products/' . $this->productIds['Parfum'], $listed['products'][0]['@id']);
        self::assertSame('parfum', $listed['products'][0]['slug']);
        self::assertArrayNotHasKey('description', $listed['products'][0]);

        $two = $this->request(false, 'GET', '/api/collections/gifts?products=2')[1]['member'][0]['products'];
        self::assertSame(['Parfum', 'Montre'], array_column($two, 'title'));
    }

    public function testACollectionIsFoundBySlugOrId(): void
    {
        $gift = $this->create(['title' => 'Pour elle', 'type' => 'gift'], ['Bougie', 'Parfum']);
        $inactive = $this->create(['title' => 'Ancienne', 'isActive' => false], ['Bougie']);

        [$status, $bySlug] = $this->request(false, 'GET', '/api/collections/pour-elle');
        self::assertSame(200, $status);
        self::assertSame(['Pour elle', ['Bougie', 'Parfum']], [$bySlug['title'], array_column($bySlug['products'], 'title')]);
        self::assertSame($bySlug, $this->request(false, 'GET', '/api/collections/' . $gift['id'])[1]);

        self::assertSame(404, $this->request(false, 'GET', '/api/collections/inconnue')[0]);
        self::assertSame(404, $this->request(false, 'GET', '/api/collections/' . $inactive['slug'])[0]);

        self::assertSame(204, $this->request(false, 'POST', '/api/collections/pour-elle/click')[0]);
        // Counted in SQL: read it afresh.
        $this->em()->clear();
        self::assertSame(1, $this->em()->find(ProductCollection::class, $gift['id'])?->getClickCount());
    }

    public function testCollectionsCreatedBeforeSlugsGetOne(): void
    {
        $em = $this->em();
        $old = (new ProductCollection())->setTitle('Rentrée');
        $em->persist($old);
        $em->persist(new ProductCollectionItem($old, $em->find(Product::class, $this->productIds['Montre']), 1));
        $em->flush();
        self::assertNull($old->getSlug());

        $tester = new CommandTester(static::getContainer()->get(FillCollectionSlugsCommand::class));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 collection(s)', $tester->getDisplay());

        self::assertSame('Rentrée', $this->request(false, 'GET', '/api/collections/rentree')[1]['title'] ?? null);
    }
}

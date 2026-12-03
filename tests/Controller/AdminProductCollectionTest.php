<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Collections in the manager: admin only, created / edited / deactivated through /api/admin/collections, products
 * added and removed one at a time through /api/admin/collections/{id}/products.
 */
final class AdminProductCollectionTest extends WebTestCase
{
    /** @var array<string, int> user ids by role name */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Mode');
        $em->persist($category);
        foreach (['admin' => [User::ROLE_ADMIN], 'customer' => []] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $users[$name] = $user;
        }
        foreach (['Robe', 'Jean', 'Basket'] as $i => $title) {
            $product = (new Product())->setUid('P-C' . $i)->setTitle($title)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
                ->setCategory($category)->setSlug('product-c' . $i);
            $em->persist($product);
            $products[] = $product;
        }
        $em->flush();
        $this->userIds = array_map(static fn (User $u): int => (int) $u->getId(), $users);
        $this->productIds = array_map(static fn (Product $p): int => (int) $p->getId(), $products);
    }

    /**
     * One request on a fresh client (the api firewall is stateless).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function request(?string $as, string $method, string $uri, ?array $body = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser(static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $this->userIds[$as]), 'api');
        }
        $client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    private function createCollection(): int
    {
        [$status, $collection] = $this->request('admin', 'POST', '/api/admin/collections', [
            'title' => '  Été 2027 ',
            'description' => 'Les essentiels de la saison',
            'imageUrl' => 'https://storage.googleapis.com/bucket/ete.jpg',
            'color' => '#ff8800',
        ]);
        self::assertSame(201, $status);

        return (int) $collection['id'];
    }

    /** @return list<string> product titles of the collection, in order */
    private function titles(array $body): array
    {
        return array_column($body['products'] ?? [], 'title');
    }

    public function testOnlyAdminsManageCollections(): void
    {
        $id = $this->createCollection();

        foreach ([null, 'customer'] as $as) {
            $expected = null === $as ? 401 : 403;
            self::assertSame($expected, $this->request($as, 'GET', '/api/admin/collections')[0]);
            self::assertSame($expected, $this->request($as, 'POST', '/api/admin/collections', ['title' => 'X', 'color' => '#000000'])[0]);
            self::assertSame($expected, $this->request($as, 'PATCH', '/api/admin/collections/' . $id, ['isActive' => false])[0]);
            self::assertSame($expected, $this->request($as, 'GET', "/api/admin/collections/$id/products")[0]);
            self::assertSame($expected, $this->request($as, 'POST', "/api/admin/collections/$id/products", ['productId' => $this->productIds[0]])[0]);
            self::assertSame($expected, $this->request($as, 'DELETE', "/api/admin/collections/$id/products/" . $this->productIds[0])[0]);
            self::assertSame($expected, $this->request($as, 'POST', '/api/admin/collection/upload-image')[0]);
        }
    }

    public function testAdminCreatesACollectionWithItsDetails(): void
    {
        $id = $this->createCollection();

        [$status, $collection] = $this->request('admin', 'GET', '/api/admin/collections/' . $id);
        self::assertSame(200, $status);
        self::assertSame(['Été 2027', 'Les essentiels de la saison', 'https://storage.googleapis.com/bucket/ete.jpg', '#FF8800', true, 0], [
            $collection['title'], $collection['description'], $collection['imageUrl'], $collection['color'], $collection['isActive'], $collection['productCount'],
        ]);
    }

    public function testTitleAndColorAreValidated(): void
    {
        self::assertSame(422, $this->request('admin', 'POST', '/api/admin/collections', ['title' => ' ', 'color' => '#000000'])[0]);
        self::assertSame(422, $this->request('admin', 'POST', '/api/admin/collections', ['title' => 'Soldes', 'color' => 'red'])[0]);
        self::assertSame(422, $this->request('admin', 'POST', '/api/admin/collections', ['title' => 'Soldes', 'color' => '#000000', 'imageUrl' => 'not a url'])[0]);
    }

    public function testProductsAreAddedOneByOneInOrderAndOnlyOnce(): void
    {
        $id = $this->createCollection();
        [$robe, $jean, $basket] = $this->productIds;

        self::assertSame([201, ['Jean']], $this->addAndTitles($id, $jean));
        self::assertSame([201, ['Jean', 'Robe']], $this->addAndTitles($id, $robe));
        self::assertSame([201, ['Jean', 'Robe', 'Basket']], $this->addAndTitles($id, $basket));

        [$status, $body] = $this->request('admin', 'POST', "/api/admin/collections/$id/products", ['productId' => $robe]);
        self::assertSame([409, 'product_already_in_collection'], [$status, $body['error'] ?? null]);
        self::assertSame(404, $this->request('admin', 'POST', "/api/admin/collections/$id/products", ['productId' => 999999])[0]);
        self::assertSame(400, $this->request('admin', 'POST', "/api/admin/collections/$id/products", ['productIds' => [$robe]])[0], 'one product at a time');
        self::assertSame(404, $this->request('admin', 'POST', '/api/admin/collections/999999/products', ['productId' => $robe])[0]);

        [$status, $body] = $this->request('admin', 'DELETE', "/api/admin/collections/$id/products/$robe");
        self::assertSame([200, ['Jean', 'Basket']], [$status, $this->titles($body)]);
        self::assertSame(404, $this->request('admin', 'DELETE', "/api/admin/collections/$id/products/$robe")[0], 'no longer in it');

        [, $listed] = $this->request('admin', 'GET', "/api/admin/collections/$id/products");
        self::assertSame(['Jean', 'Basket'], $this->titles($listed));
        self::assertSame('Mode', $listed['products'][0]['category']);
        self::assertSame(2, $this->request('admin', 'GET', '/api/admin/collections/' . $id)[1]['productCount']);
    }

    /** @return array{0: int, 1: list<string>} */
    private function addAndTitles(int $id, int $productId): array
    {
        [$status, $body] = $this->request('admin', 'POST', "/api/admin/collections/$id/products", ['productId' => $productId]);

        return [$status, $this->titles($body)];
    }

    public function testAdminEditsAndDeactivatesACollectionWithoutLosingItsProducts(): void
    {
        $id = $this->createCollection();
        $this->addAndTitles($id, $this->productIds[0]);

        [$status, $collection] = $this->request('admin', 'PATCH', '/api/admin/collections/' . $id, ['title' => 'Hiver', 'color' => '#123abc', 'isActive' => false]);

        self::assertSame(200, $status);
        self::assertSame(['Hiver', '#123ABC', false, 1], [$collection['title'], $collection['color'], $collection['isActive'], $collection['productCount']]);
        self::assertSame(405, $this->request('admin', 'DELETE', '/api/admin/collections/' . $id)[0], 'deactivated, never deleted');
    }
}

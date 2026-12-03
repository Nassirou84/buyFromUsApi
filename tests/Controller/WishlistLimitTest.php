<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Wishlist;
use App\Service\WishlistService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * POST /api/wishlists: a customer's wishlist holds at most WishlistService::MAX_ITEMS products.
 */
final class WishlistLimitTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private int $userId;

    /** @var list<int> product ids, MAX_ITEMS + 1 of them */
    private array $productIds = [];

    protected function setUp(): void
    {
        static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Cat');
        $this->em->persist($category);
        $user = (new User())->setEmail('customer@test.com')->setFirstName('Test')->setLastName('Customer')->setPassword('x');
        $this->em->persist($user);
        for ($i = 1; $i <= WishlistService::MAX_ITEMS + 1; ++$i) {
            $product = (new Product())
                ->setUid('P-W' . $i)
                ->setTitle('Product ' . $i)
                ->setSeller('amazon')
                ->setBrand('Brand')
                ->setUsdPrice(10.0)
                ->setFullPrice(1000.0)
                ->setIsAvailable(true)
                ->setProductCondition('new')
                ->setCategory($category)
                ->setSlug('product-w' . $i);
            $this->em->persist($product);
            $products[] = $product;
        }
        $this->em->flush();
        $this->userId = (int) $user->getId();
        $this->productIds = array_map(static fn (Product $p): int => (int) $p->getId(), $products);
    }

    /** Puts the first $count products in the customer's wishlist directly. */
    private function fill(int $count): void
    {
        $user = $this->em->find(User::class, $this->userId);
        foreach (array_slice($this->productIds, 0, $count) as $productId) {
            $this->em->persist((new Wishlist())
                ->setUser($user)
                ->setProduct($this->em->find(Product::class, $productId))
                ->setCreatedAt(new DateTime())
                ->setUpdatedAt(new DateTime())
                ->setPriceAtAdd(1000.0));
        }
        $this->em->flush();
    }

    /** @return array{0: int, 1: array<string, mixed>} status and body of adding product number $index */
    private function add(int $index): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $client->loginUser($em->find(User::class, $this->userId), 'api');
        $client->request('POST', '/api/wishlists', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ], json_encode(['product' => '/api/products/' . $this->productIds[$index - 1]], JSON_THROW_ON_ERROR));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    private function wishlistSize(): int
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getRepository(Wishlist::class)->count(['user' => $this->userId]);
    }

    public function testTheLastFreePlaceCanBeTaken(): void
    {
        $this->fill(WishlistService::MAX_ITEMS - 1);

        [$status] = $this->add(WishlistService::MAX_ITEMS);

        self::assertSame(201, $status);
        self::assertSame(WishlistService::MAX_ITEMS, $this->wishlistSize());
    }

    public function testAFullWishlistRefusesAnotherProduct(): void
    {
        $this->fill(WishlistService::MAX_ITEMS);

        [$status, $body] = $this->add(WishlistService::MAX_ITEMS + 1);

        self::assertSame(422, $status);
        self::assertStringContainsString('20 produits maximum', (string) ($body['detail'] ?? ''), 'the storefront shows the detail');
        self::assertSame(WishlistService::MAX_ITEMS, $this->wishlistSize());
    }
}

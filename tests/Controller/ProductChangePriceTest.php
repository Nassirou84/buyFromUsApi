<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/product/change-price: the manager's price modal sets the retail price and, optionally, the source cost.
 */
final class ProductChangePriceTest extends WebTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $admin = (new User())->setEmail('admin@test.com')->setFirstName('Awa')->setLastName('Admin')->setRoles([User::ROLE_ADMIN])->setPassword('x');
        $em->persist($admin);
        $category = (new Category())->setTitle('Audio');
        $em->persist($category);
        $product = (new Product())->setUid('P-1')->setTitle('Casque')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(40.0)->setFullPrice(60.0)->setIsAvailable(true)->setProductCondition('new')
            ->setCategory($category)->setSlug('casque');
        $em->persist($product);
        $em->flush();
        $this->adminId = (int) $admin->getId();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): int
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($this->em()->find(User::class, $this->adminId), 'api');
        $client->request('POST', '/api/product/change-price', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));

        return $client->getResponse()->getStatusCode();
    }

    private function product(): Product
    {
        $product = $this->em()->getRepository(Product::class)->findOneBy(['uid' => 'P-1']);
        self::assertNotNull($product);

        return $product;
    }

    public function testTheRetailPriceAloneKeepsTheSourceCost(): void
    {
        self::assertSame(200, $this->post(['uid' => 'P-1', 'newPrice' => 75]));
        self::assertSame(75.0, $this->product()->getFullPrice());
        self::assertSame(40.0, $this->product()->getUsdPrice());
    }

    public function testTheSourceCostIsSavedWithTheRetailPrice(): void
    {
        self::assertSame(200, $this->post(['uid' => 'P-1', 'newPrice' => 80, 'usdPrice' => 52]));
        self::assertSame(80.0, $this->product()->getFullPrice());
        self::assertSame(52.0, $this->product()->getUsdPrice());
    }

    public function testAnInvalidSourceCostChangesNothing(): void
    {
        foreach ([0, -3, 'abc'] as $usdPrice) {
            self::assertSame(400, $this->post(['uid' => 'P-1', 'newPrice' => 80, 'usdPrice' => $usdPrice]), (string) $usdPrice);
        }
        self::assertSame(60.0, $this->product()->getFullPrice());
        self::assertSame(40.0, $this->product()->getUsdPrice());
    }
}

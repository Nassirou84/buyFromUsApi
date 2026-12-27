<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * GET /api/admin/orders-summary: notDeliveredOrders (the sidebar counter) counts every order but delivered and cancelled ones.
 */
final class AdminOrdersSummaryTest extends WebTestCase
{
    private KernelBrowser $client;

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $tool = new SchemaTool($this->em());
        $tool->dropDatabase();
        $tool->createSchema($this->em()->getMetadataFactory()->getAllMetadata());
        $cache = static::getContainer()->get(CacheInterface::class);
        $cache->delete('admin_summary_v4');
        $cache->delete('order_status_counts');
        $cache->delete('not_delivered_orders_count_v2');
    }

    private function order(string $uid, string $status): void
    {
        $order = (new Order())->setUid($uid)->setStatus($status)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $this->em()->persist($order);
    }

    public function testNotDeliveredOrdersExcludesDeliveredAndCancelledOnes(): void
    {
        foreach (['pending', 'placed', 'processed', 'in_transit', 'arrived_in_facility', 'out_for_delivery', 'cancelled', 'cancelled', 'delivered', 'delivered'] as $i => $status) {
            $this->order('O-' . $i, $status);
        }
        $admin = (new User())->setEmail('admin@test.com')->setPassword('x')->setFirstName('Ama')->setLastName('Boateng')->setRoles(['ROLE_ADMIN']);
        $this->em()->persist($admin);
        $this->em()->flush();

        $this->client->loginUser($admin, 'api');
        $this->client->request('GET', '/api/admin/orders-summary', [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(6, $data['notDeliveredOrders']);
        self::assertSame(1, $data['newPlacedOrders']);
        self::assertSame([
            'pending' => 1, 'placed' => 1, 'processed' => 1, 'in_transit' => 1, 'arrived_in_facility' => 1,
            'out_for_delivery' => 1, 'delivered' => 2, 'cancelled' => 2,
        ], $data['statusCounts']);
    }
}

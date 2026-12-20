<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\ProductReturn;
use App\Entity\User;
use App\Enumeration\ProductReturnStatusEnum;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/admin/batch-assign-return-collection: scheduling must match batch-assign-delivery's
 * delivery_date handling, so the driver's "today"/"upcoming" lists can pick these runs up too.
 */
final class OrderControllerBatchAssignTest extends WebTestCase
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
    }

    private function superAdmin(): User
    {
        $user = (new User())->setEmail('super-admin@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_SUPER_ADMIN']);
        $this->em()->persist($user);

        return $user;
    }

    private function driver(): User
    {
        $user = (new User())->setEmail('driver@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em()->persist($user);

        return $user;
    }

    private function initiatedReturn(string $uid): ProductReturn
    {
        $order = (new Order())->setUid('O-' . $uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $this->em()->persist($order);
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $this->em()->persist($return);

        return $return;
    }

    /** @return array{0: int, 1: mixed} */
    private function post(User $as, array $body): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request('POST', '/api/admin/batch-assign-return-collection', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testRequiresCollectionDate(): void
    {
        $this->initiatedReturn('R-1');
        $driver = $this->driver();
        $admin = $this->superAdmin();
        $this->em()->flush();

        [$status, $data] = $this->post($admin, ['returns' => [['uid' => 'R-1']], 'driver_id' => $driver->getId()]);

        self::assertSame(400, $status);
        self::assertSame('collection_date_is_required', $data['error']);
    }

    public function testRejectsInvalidCollectionDate(): void
    {
        $this->initiatedReturn('R-1');
        $driver = $this->driver();
        $admin = $this->superAdmin();
        $this->em()->flush();

        [$status, $data] = $this->post($admin, ['returns' => [['uid' => 'R-1']], 'driver_id' => $driver->getId(), 'collection_date' => 'not-a-date']);

        self::assertSame(400, $status);
        self::assertSame('invalid_collection_date', $data['error']);
    }

    public function testSchedulesTheCollectionRun(): void
    {
        $this->initiatedReturn('R-1');
        $driver = $this->driver();
        $admin = $this->superAdmin();
        $this->em()->flush();

        [$status, $data] = $this->post($admin, ['returns' => [['uid' => 'R-1']], 'driver_id' => $driver->getId(), 'collection_date' => '2027-01-15']);

        self::assertSame(200, $status);
        self::assertSame(1, $data['processed']);

        $return = $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1']);
        $assignment = $return->getAssignDeliveries()->first();
        self::assertNotFalse($assignment);
        self::assertSame('2027-01-15', $assignment->getScheduledFor()->format('Y-m-d'));
    }
}

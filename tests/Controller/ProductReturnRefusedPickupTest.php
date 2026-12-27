<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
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
 * A driver who refuses a return pickup leaves the return initiated: it goes back to the fleet queue
 * (first, and flagged) so a new pickup can be scheduled, and admins see every driver's pickup report.
 */
final class ProductReturnRefusedPickupTest extends WebTestCase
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

    private function user(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('Kofi')->setLastName('Mensah')->setRoles($roles);
        $this->em()->persist($user);

        return $user;
    }

    private function initiatedReturn(string $uid, string $createdAt): ProductReturn
    {
        $order = (new Order())->setUid('O-' . $uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $this->em()->persist($order);
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime($createdAt));
        $this->em()->persist($return);

        return $return;
    }

    private function refusedPickup(ProductReturn $return, User $driver, string $refusedAt = 'now'): AssignDelivery
    {
        $pickup = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver)
            ->setIsStarted(true)->setIsCompleted(true)->setCompletedAt(new DateTime($refusedAt))
            ->setScheduledFor(new DateTime('2027-01-10'))
            ->setIsReturnDenied(true)->setDeniedReason('Customer was not home and refused to reschedule.')
            ->setCollectionChecks([['returnItemId' => 1, 'quantityVerified' => true, 'serialVerified' => null, 'reasonVerified' => false, 'packaging' => 'damaged', 'condition' => null]]);
        $return->addAssignDelivery($pickup)->setIsDeniedCollection(true);
        $this->em()->persist($pickup);

        return $pickup;
    }

    /** @return array{0: int, 1: mixed} */
    private function request(User $as, string $method, string $uri, ?array $body = null): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], null === $body ? null : json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testARefusedReturnIsBackInTheQueueFirstAndFlagged(): void
    {
        $admin = $this->user('super-admin@test.com', ['ROLE_SUPER_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        $this->initiatedReturn('R-new', '-2 days');
        $this->refusedPickup($this->initiatedReturn('R-refused', '-1 day'), $driver);
        // Assigned and not refused: not waiting for a driver.
        $assigned = $this->initiatedReturn('R-assigned', '-3 days');
        $pickup = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver);
        $assigned->addAssignDelivery($pickup);
        $this->em()->persist($pickup);

        [$status, $data] = $this->request($admin, 'GET', '/api/admin/orders-awaiting-delivery');

        self::assertSame(200, $status);
        self::assertSame(2, $data['totalReturns']);
        self::assertSame(['R-refused', 'R-new'], array_column($data['returns'], 'uid'));
        self::assertTrue($data['returns'][0]['isDeniedCollection']);
        self::assertSame('Customer was not home and refused to reschedule.', $data['returns'][0]['collectionReports'][0]['deniedReason']);
        self::assertFalse($data['returns'][1]['isDeniedCollection']);
    }

    public function testARefusedReturnCanBeScheduledAgain(): void
    {
        $admin = $this->user('super-admin@test.com', ['ROLE_SUPER_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        $this->refusedPickup($this->initiatedReturn('R-1', '-1 day'), $driver);
        $this->em()->flush();

        $body = ['returns' => [['uid' => 'R-1']], 'driver_id' => $driver->getId(), 'collection_date' => '2027-01-15'];
        [$status, $data] = $this->request($admin, 'POST', '/api/admin/batch-assign-return-collection', $body);
        self::assertSame(200, $status);
        self::assertSame(1, $data['processed']);

        // Now that a new pickup is on, it can't be scheduled twice.
        [, $again] = $this->request($admin, 'POST', '/api/admin/batch-assign-return-collection', $body);
        self::assertSame(0, $again['processed']);
    }

    public function testAdminsSeeTheDriverReportsButDriversDoNot(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        $return = $this->initiatedReturn('R-1', '-1 day');
        $this->refusedPickup($return, $driver);
        // The new pickup scheduled afterwards, not done yet.
        $next = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver)->setScheduledFor(new DateTime('2027-01-15'));
        $next->setCreatedAt(new DateTime('+1 minute'));
        $return->addAssignDelivery($next);
        $this->em()->persist($next);

        [$status, $data] = $this->request($admin, 'GET', '/api/product-returns/uid/R-1');

        self::assertSame(200, $status);
        self::assertTrue($data['isDeniedCollection']);
        self::assertCount(2, $data['collectionReports']);
        $refused = $data['collectionReports'][0];
        self::assertSame('Kofi Mensah', $refused['driverName']);
        self::assertTrue($refused['isDenied']);
        self::assertSame('damaged', $refused['checks'][0]['packaging']);
        self::assertFalse($data['collectionReports'][1]['isCompleted']);
        self::assertFalse($data['collectionReports'][1]['isDenied']);

        [, $asDriver] = $this->request($driver, 'GET', '/api/product-returns/uid/R-1');
        self::assertArrayNotHasKey('collectionReports', $asDriver);
        self::assertArrayNotHasKey('isDeniedCollection', $asDriver);
    }

    public function testTheReturnsListShowsTheMostRecentFirst(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $this->initiatedReturn('R-old', '-3 days');
        $this->initiatedReturn('R-new', '-1 hour');
        $this->initiatedReturn('R-mid', '-1 day');

        [$status, $data] = $this->request($admin, 'GET', '/api/product_returns');

        self::assertSame(200, $status);
        self::assertSame(['R-new', 'R-mid', 'R-old'], array_column($data['member'] ?? $data, 'uid'));
    }

    public function testARefusedReturnCannotBeClosedBeforeFourteenDays(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        $this->refusedPickup($this->initiatedReturn('R-1', '-20 days'), $driver, '-13 days');

        [, $detail] = $this->request($admin, 'GET', '/api/product-returns/uid/R-1');
        self::assertSame((new DateTime('+1 day'))->format('Y-m-d'), substr((string) $detail['refusedCloseAvailableAt'], 0, 10));

        [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/R-1/complete');
        self::assertSame(409, $status);
        self::assertSame('refusal_waiting_period_not_over', $data['error']);
    }

    public function testARefusedReturnIsClosedWithoutRefundAfterFourteenDays(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        // The latest refusal is the one that counts.
        $return = $this->initiatedReturn('R-1', '-40 days');
        $this->refusedPickup($return, $driver, '-30 days');
        $this->refusedPickup($return, $driver, '-15 days');

        [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/R-1/complete');

        self::assertSame(200, $status);
        self::assertSame('completed', $data['productReturn']['status']);
        self::assertSame(0, $data['productReturn']['totalToBeRefunded']);
        self::assertSame([], $data['productReturn']['refunds']);
        self::assertNull($data['productReturn']['refusedCloseAvailableAt']);
    }

    public function testARefusedReturnWithANewPickupOnCannotBeClosed(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        $return = $this->initiatedReturn('R-1', '-40 days');
        $this->refusedPickup($return, $driver, '-20 days');
        $next = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver)->setIsCompleted(false);
        $return->addAssignDelivery($next);
        $this->em()->persist($next);

        [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/R-1/complete');

        self::assertSame(409, $status);
        self::assertSame('return_pickup_pending', $data['error']);
    }

    public function testAnInitiatedReturnThatWasNeverRefusedCannotBeClosed(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $this->initiatedReturn('R-1', '-40 days');

        [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/R-1/complete');

        self::assertSame(409, $status);
        self::assertSame('cannot_complete_return', $data['error']);
    }
}

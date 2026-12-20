<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
use App\Entity\User;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The three driver-scoped delivery lists: today, upcoming, completed.
 */
final class DriverAssignDeliveriesTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;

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

    private function driver(string $email = 'driver@test.com'): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em()->persist($user);

        return $user;
    }

    private function customer(): User
    {
        $user = (new User())->setEmail('customer@test.com')->setPassword('x')->setFirstName('a')->setLastName('b');
        $this->em()->persist($user);

        return $user;
    }

    private function driverRun(User $driver, ?string $scheduledFor, bool $completed, string $type = AssignDelivery::TYPE_DELIVERY): AssignDelivery
    {
        $run = (new AssignDelivery())->setDriver($driver)->setType($type)->setIsCompleted($completed)
            ->setScheduledFor(null === $scheduledFor ? null : new DateTime($scheduledFor))
            ->setCompletedAt($completed ? new DateTime() : null);
        $this->em()->persist($run);

        return $run;
    }

    /** @return array{0: int, 1: mixed} */
    private function request(string $path, ?User $as): array
    {
        if (null !== $as) {
            // loginUser() serializes the user by id, so it must already be flushed.
            $this->em()->flush();
            $this->client->loginUser($as, 'api');
        }
        $this->client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testTodayRequiresDriverRole(): void
    {
        self::assertSame(401, $this->request('/api/driver/assign-deliveries/today', null)[0]);
        self::assertSame(403, $this->request('/api/driver/assign-deliveries/today', $this->customer())[0]);
    }

    public function testTodayIncludesAnyCompletionStateAndAllTypesScopedToTheCallingDriver(): void
    {
        $driver = $this->driver();
        $other = $this->driver('other@test.com');
        $pending = $this->driverRun($driver, 'today', completed: false);
        $done = $this->driverRun($driver, 'today', completed: true, type: AssignDelivery::TYPE_RETURN_COLLECTION);
        $this->driverRun($driver, '+1 day', completed: false); // not today
        $this->driverRun($other, 'today', completed: false); // other driver
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/today', $driver);

        self::assertSame(200, $status);
        self::assertEqualsCanonicalizing([$pending->getId(), $done->getId()], array_column($data, 'id'));
    }

    public function testUpcomingRequiresDriverRole(): void
    {
        self::assertSame(401, $this->request('/api/driver/assign-deliveries/upcoming', null)[0]);
        self::assertSame(403, $this->request('/api/driver/assign-deliveries/upcoming', $this->customer())[0]);
    }

    public function testUpcomingExcludesTodayCompletedUnscheduledAndOtherDriversOrderedSoonestFirst(): void
    {
        $driver = $this->driver();
        $other = $this->driver('other@test.com');
        $sooner = $this->driverRun($driver, '+1 day', completed: false);
        $later = $this->driverRun($driver, '+5 days', completed: false, type: AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM);
        $this->driverRun($driver, 'today', completed: false); // today, not upcoming
        $this->driverRun($driver, '+2 days', completed: true); // completed, not upcoming
        $this->driverRun($driver, null, completed: false); // unscheduled
        $this->driverRun($other, '+1 day', completed: false); // other driver
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/upcoming', $driver);

        self::assertSame(200, $status);
        self::assertSame([$sooner->getId(), $later->getId()], array_column($data, 'id'));
    }

    public function testCompletedRequiresDriverRole(): void
    {
        self::assertSame(401, $this->request('/api/driver/assign-deliveries/completed', null)[0]);
        self::assertSame(403, $this->request('/api/driver/assign-deliveries/completed', $this->customer())[0]);
    }

    public function testCompletedIsNewestFirstScopedToDriverAndExcludesOpenRuns(): void
    {
        $driver = $this->driver();
        $other = $this->driver('other@test.com');
        $older = $this->driverRun($driver, '-5 days', completed: true);
        $newer = $this->driverRun($driver, '-1 day', completed: true, type: AssignDelivery::TYPE_RETURN_COLLECTION);
        $this->driverRun($driver, '+1 day', completed: false); // not completed
        $this->driverRun($other, '-1 day', completed: true); // other driver
        $this->em()->flush();
        $older->setCompletedAt(new DateTime('-5 days'));
        $newer->setCompletedAt(new DateTime('-1 day'));
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/completed', $driver);

        self::assertSame(200, $status);
        self::assertSame([$newer->getId(), $older->getId()], array_column($data, 'id'));
    }
}

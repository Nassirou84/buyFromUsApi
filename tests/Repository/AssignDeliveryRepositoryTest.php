<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\AssignDelivery;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AssignDeliveryRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private AssignDeliveryRepository $repository;
    private User $driverA;
    private User $driverB;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->repository = static::getContainer()->get(AssignDeliveryRepository::class);

        $this->driverA = (new User())->setEmail('driver-a@test.com')->setPassword('x')->setFirstName('a')->setLastName('b');
        $this->driverB = (new User())->setEmail('driver-b@test.com')->setPassword('x')->setFirstName('a')->setLastName('b');
        $this->em->persist($this->driverA);
        $this->em->persist($this->driverB);
    }

    private function scheduleRun(User $driver, ?string $scheduledFor, bool $completed, string $type = AssignDelivery::TYPE_DELIVERY): AssignDelivery
    {
        $run = (new AssignDelivery())->setDriver($driver)->setType($type)->setIsCompleted($completed)
            ->setScheduledFor(null === $scheduledFor ? null : new DateTime($scheduledFor))
            ->setCompletedAt($completed ? new DateTime() : null);
        $this->em->persist($run);

        return $run;
    }

    public function testFindUpcomingForDriverExcludesTodayCompletedAndOtherDrivers(): void
    {
        $upcoming = $this->scheduleRun($this->driverA, '+2 days', completed: false);
        $this->scheduleRun($this->driverA, 'today', completed: false); // today, not upcoming
        $this->scheduleRun($this->driverA, '+1 day', completed: true); // completed, not upcoming
        $this->scheduleRun($this->driverA, null, completed: false); // unscheduled, not upcoming
        $this->scheduleRun($this->driverB, '+1 day', completed: false); // other driver
        $this->em->flush();

        $result = $this->repository->findUpcomingForDriver($this->driverA);

        self::assertCount(1, $result);
        self::assertSame($upcoming->getId(), $result[0]->getId());
    }

    public function testFindUpcomingForDriverOrdersBySoonestFirst(): void
    {
        $later = $this->scheduleRun($this->driverA, '+5 days', completed: false);
        $sooner = $this->scheduleRun($this->driverA, '+1 day', completed: false);
        $this->em->flush();

        $result = $this->repository->findUpcomingForDriver($this->driverA);

        self::assertSame([$sooner->getId(), $later->getId()], array_map(static fn (AssignDelivery $r) => $r->getId(), $result));
    }

    public function testFindTodayForDriverIncludesAnyCompletionStateAndAllTypes(): void
    {
        $pending = $this->scheduleRun($this->driverA, 'today', completed: false);
        $done = $this->scheduleRun($this->driverA, 'today', completed: true, type: AssignDelivery::TYPE_RETURN_COLLECTION);
        $this->scheduleRun($this->driverA, '+1 day', completed: false); // not today
        $this->scheduleRun($this->driverA, null, completed: false); // unscheduled
        $this->scheduleRun($this->driverB, 'today', completed: false); // other driver
        $this->em->flush();

        $result = $this->repository->findTodayForDriver($this->driverA);

        self::assertCount(2, $result);
        self::assertEqualsCanonicalizing(
            [$pending->getId(), $done->getId()],
            array_map(static fn (AssignDelivery $r) => $r->getId(), $result),
        );
    }

    public function testCreateCompletedForDriverQueryBuilderOrdersNewestFirstAndScopesToDriver(): void
    {
        $older = $this->scheduleRun($this->driverA, '-5 days', completed: true);
        $newer = $this->scheduleRun($this->driverA, '-1 day', completed: true);
        $this->scheduleRun($this->driverA, '+1 day', completed: false); // not completed
        $this->scheduleRun($this->driverB, '-1 day', completed: true); // other driver
        $this->em->flush();
        // completedAt is set to "now" by the run() helper for both; make the order unambiguous.
        $older->setCompletedAt(new DateTime('-5 days'));
        $newer->setCompletedAt(new DateTime('-1 day'));
        $this->em->flush();

        $result = $this->repository->createCompletedForDriverQueryBuilder($this->driverA)->getQuery()->getResult();

        self::assertSame([$newer->getId(), $older->getId()], array_map(static fn (AssignDelivery $r) => $r->getId(), $result));
    }

    public function testFindUpcomingForDriverIncludesExactlyMidnightTomorrow(): void
    {
        $midnightTomorrow = $this->scheduleRun($this->driverA, 'tomorrow', completed: false);
        $this->em->flush();

        $result = $this->repository->findUpcomingForDriver($this->driverA);

        self::assertSame([$midnightTomorrow->getId()], array_map(static fn (AssignDelivery $r) => $r->getId(), $result));
    }

    public function testFindTodayForDriverIncludesTheLastMomentOfTodayButNotMidnightTomorrow(): void
    {
        $lastMomentOfToday = $this->scheduleRun($this->driverA, 'today 23:59:59', completed: false);
        $this->scheduleRun($this->driverA, 'tomorrow', completed: false); // midnight tomorrow, not today
        $this->em->flush();

        $result = $this->repository->findTodayForDriver($this->driverA);

        self::assertSame([$lastMomentOfToday->getId()], array_map(static fn (AssignDelivery $r) => $r->getId(), $result));
    }
}

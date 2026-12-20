# Driver Delivery-List Endpoints Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give a logged-in driver three scoped lists of their `AssignDelivery` runs — upcoming (future, not completed), today's (any completion state), and completed (trip history) — and close the ownership gap on the existing driver list endpoint.

**Architecture:** Three new API Platform `GetCollection` operations on the existing `AssignDelivery` `#[ApiResource]`, each backed by a dedicated `ProviderInterface` class in `src/DataProvider` that resolves the driver from the authenticated user (never a path/query id) and calls a dedicated finder on `AssignDeliveryRepository`. The pre-existing `/driver/{driver}/assign-deliveries` operation gets an ownership check added to its `security` expression.

**Tech Stack:** Symfony 8.1, API Platform 4.3 (custom `ProviderInterface` + `Pagination`/`Paginator`), Doctrine ORM, PHPUnit (`WebTestCase` for HTTP-level tests, `KernelTestCase` for repository tests).

**Spec:** `docs/superpowers/specs/2026-12-15-driver-delivery-lists-design.md`

## Global Constraints

- The driver for all four operations (the fixed one and the three new ones) must come from `user` (security expression) / `$security->getUser()` (provider) — never trusted from a URL parameter.
- Reuse the existing `assignDelivery:driver` normalization group as-is; do not add fields to it.
- Providers go in `src/DataProvider`; repository query methods go in `AssignDeliveryRepository`.
- "Upcoming": `scheduledFor > today`, `isCompleted = false`, all types, ordered `scheduledFor` ASC, pagination disabled.
- "Today": `scheduledFor` in `[today 00:00, tomorrow 00:00)`, any completion state, all types, ordered `scheduledFor` ASC, pagination disabled.
- "Completed": `isCompleted = true`, all types, ordered `completedAt` DESC, paginated at 20/page.
- A run with `scheduledFor = null` must never appear in "upcoming" or "today".

## Review Focus

- A run with `scheduledFor = null` (never scheduled) leaking into "upcoming" or "today" because a naive date comparison treats `NULL > :today` or `NULL < :tomorrow` unpredictably in DQL.
- A run scheduled for today that is already completed showing up in "today" (it should) but also being excluded from "upcoming" (it must be, since "upcoming" is strictly after today) — the boundary at exactly midnight today is the one most likely to be off by one.
- Driver A seeing driver B's runs in any of the four endpoints (the exact bug this plan exists to fix on the old endpoint, and to avoid reintroducing on the three new ones).
- A non-driver (anonymous, or a plain `ROLE_USER` customer) getting anything but 401/403 from any of the four endpoints.
- A `TYPE_RETURN_COLLECTION` or `TYPE_REDELIVERY_RETURN_ITEM` run being silently dropped from a list because a query only matched `TYPE_DELIVERY` (the spec requires all types in all three new endpoints).

---

### Task 1: Close the ownership gap on `/driver/{driver}/assign-deliveries`

**Files:**
- Modify: `src/Entity/AssignDelivery.php`
- Test: `tests/Security/AuthorizationRegressionTest.php`

**Interfaces:**
- Consumes: nothing new — `User::getId()`, the existing `GetCollection` at `AssignDelivery.php:20-34`.
- Produces: nothing new for later tasks (this task is standalone).

- [ ] **Step 1: Write the failing test**

Add to `tests/Security/AuthorizationRegressionTest.php` (follow the file's existing `createUser()` helper and the `testOnlySuperAdminCanToggleDriverAccess` style for logging in as different users):

```php
public function testDriverAssignDeliveriesListIsScopedToTheLoggedInDriver(): void
{
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $driverA = $this->createUser('driver-a-scope@test.com');
    $driverA->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
    $driverB = $this->createUser('driver-b-scope@test.com');
    $driverB->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
    $em->flush();

    // Driver A can read their own list.
    $this->client->loginUser($driverA);
    $this->json('GET', '/api/driver/' . $driverA->getId() . '/assign-deliveries', []);
    self::assertResponseIsSuccessful();

    // Driver A cannot read driver B's list by swapping the path id.
    $this->json('GET', '/api/driver/' . $driverB->getId() . '/assign-deliveries', []);
    self::assertResponseStatusCodeSame(403);
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit --filter testDriverAssignDeliveriesListIsScopedToTheLoggedInDriver`
Expected: FAIL — driver A gets 200 (not 403) when reading driver B's list, because the current `security` only checks role.

- [ ] **Step 3: Add the ownership check**

In `src/Entity/AssignDelivery.php`, change the `GetCollection` at line 21 from:

```php
security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_DRIVER')",
```

to:

```php
security: "is_granted('ROLE_ADMIN') or user.getId() == driver",
```

(`driver` is the `uriVariables` key already bound to this operation via its `Link`, same expression style as `Order`'s `/customer/{customerId}/orders` at `Order.php:58`.)

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit --filter testDriverAssignDeliveriesListIsScopedToTheLoggedInDriver`
Expected: PASS

- [ ] **Step 5: Run the full authorization regression suite to check for collateral breakage**

Run: `vendor/bin/phpunit tests/Security/AuthorizationRegressionTest.php`
Expected: PASS (no other test relied on the old, looser security expression)

- [ ] **Step 6: Commit**

```bash
git add src/Entity/AssignDelivery.php tests/Security/AuthorizationRegressionTest.php
git commit -m "fix: scope driver assign-deliveries list to the logged-in driver"
```

---

### Task 2: `AssignDeliveryRepository` finder methods

**Files:**
- Modify: `src/Repository/AssignDeliveryRepository.php`
- Test: `tests/Repository/AssignDeliveryRepositoryTest.php` (new)

**Interfaces:**
- Consumes: `AssignDelivery` entity (`driver`, `scheduledFor`, `isCompleted`, `completedAt`, `type` — all already defined), `User` entity.
- Produces (for Task 3):
  - `AssignDeliveryRepository::findUpcomingForDriver(User $driver): array` — returns `AssignDelivery[]`.
  - `AssignDeliveryRepository::findTodayForDriver(User $driver): array` — returns `AssignDelivery[]`.
  - `AssignDeliveryRepository::createCompletedForDriverQueryBuilder(User $driver): \Doctrine\ORM\QueryBuilder` — unexecuted query builder, for the completed provider to paginate.

- [ ] **Step 1: Write the failing tests**

Create `tests/Repository/AssignDeliveryRepositoryTest.php`, following `tests/Repository/BasketItemRepositoryTest.php`'s `KernelTestCase` + `SchemaTool` setup style:

```php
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

    private function run(User $driver, ?string $scheduledFor, bool $completed, string $type = AssignDelivery::TYPE_DELIVERY): AssignDelivery
    {
        $run = (new AssignDelivery())->setDriver($driver)->setType($type)->setIsCompleted($completed)
            ->setScheduledFor(null === $scheduledFor ? null : new DateTime($scheduledFor))
            ->setCompletedAt($completed ? new DateTime() : null);
        $this->em->persist($run);

        return $run;
    }

    public function testFindUpcomingForDriverExcludesTodayCompletedAndOtherDrivers(): void
    {
        $upcoming = $this->run($this->driverA, '+2 days', completed: false);
        $this->run($this->driverA, 'today', completed: false); // today, not upcoming
        $this->run($this->driverA, '+1 day', completed: true); // completed, not upcoming
        $this->run($this->driverA, null, completed: false); // unscheduled, not upcoming
        $this->run($this->driverB, '+1 day', completed: false); // other driver
        $this->em->flush();

        $result = $this->repository->findUpcomingForDriver($this->driverA);

        self::assertCount(1, $result);
        self::assertSame($upcoming->getId(), $result[0]->getId());
    }

    public function testFindUpcomingForDriverOrdersBySoonestFirst(): void
    {
        $later = $this->run($this->driverA, '+5 days', completed: false);
        $sooner = $this->run($this->driverA, '+1 day', completed: false);
        $this->em->flush();

        $result = $this->repository->findUpcomingForDriver($this->driverA);

        self::assertSame([$sooner->getId(), $later->getId()], array_map(fn (AssignDelivery $r) => $r->getId(), $result));
    }

    public function testFindTodayForDriverIncludesAnyCompletionStateAndAllTypes(): void
    {
        $pending = $this->run($this->driverA, 'today', completed: false);
        $done = $this->run($this->driverA, 'today', completed: true, type: AssignDelivery::TYPE_RETURN_COLLECTION);
        $this->run($this->driverA, '+1 day', completed: false); // not today
        $this->run($this->driverA, null, completed: false); // unscheduled
        $this->run($this->driverB, 'today', completed: false); // other driver
        $this->em->flush();

        $result = $this->repository->findTodayForDriver($this->driverA);

        self::assertCount(2, $result);
        self::assertEqualsCanonicalizing(
            [$pending->getId(), $done->getId()],
            array_map(fn (AssignDelivery $r) => $r->getId(), $result),
        );
    }

    public function testCreateCompletedForDriverQueryBuilderOrdersNewestFirstAndScopesToDriver(): void
    {
        $older = $this->run($this->driverA, '-5 days', completed: true);
        $newer = $this->run($this->driverA, '-1 day', completed: true);
        $this->run($this->driverA, '+1 day', completed: false); // not completed
        $this->run($this->driverB, '-1 day', completed: true); // other driver
        $this->em->flush();
        // completedAt is set to "now" by the run() helper for both; make the order unambiguous.
        $older->setCompletedAt(new DateTime('-5 days'));
        $newer->setCompletedAt(new DateTime('-1 day'));
        $this->em->flush();

        $result = $this->repository->createCompletedForDriverQueryBuilder($this->driverA)->getQuery()->getResult();

        self::assertSame([$newer->getId(), $older->getId()], array_map(fn (AssignDelivery $r) => $r->getId(), $result));
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/Repository/AssignDeliveryRepositoryTest.php`
Expected: FAIL with "Call to undefined method" for each of the three new finders.

- [ ] **Step 3: Implement the three finders in `src/Repository/AssignDeliveryRepository.php`**

```php
public function findUpcomingForDriver(User $driver): array
{
    return $this->createQueryBuilder('a')
        ->andWhere('a.driver = :driver')
        ->andWhere('a.scheduledFor > :today')
        ->andWhere('a.isCompleted = false')
        ->setParameter('driver', $driver)
        ->setParameter('today', new \DateTime('tomorrow'))
        ->orderBy('a.scheduledFor', 'ASC')
        ->getQuery()
        ->getResult();
}

public function findTodayForDriver(User $driver): array
{
    return $this->createQueryBuilder('a')
        ->andWhere('a.driver = :driver')
        ->andWhere('a.scheduledFor >= :start')
        ->andWhere('a.scheduledFor < :end')
        ->setParameter('driver', $driver)
        ->setParameter('start', new \DateTime('today'))
        ->setParameter('end', new \DateTime('tomorrow'))
        ->orderBy('a.scheduledFor', 'ASC')
        ->getQuery()
        ->getResult();
}

public function createCompletedForDriverQueryBuilder(User $driver): \Doctrine\ORM\QueryBuilder
{
    return $this->createQueryBuilder('a')
        ->andWhere('a.driver = :driver')
        ->andWhere('a.isCompleted = true')
        ->setParameter('driver', $driver)
        ->orderBy('a.completedAt', 'DESC');
}
```

Use `new \DateTime('tomorrow')` (midnight at the start of tomorrow) as the upper/exclusive bound for "today" so `scheduledFor > :today` in `findUpcomingForDriver` reads naturally as "after the end of today" — i.e. strictly tomorrow or later. `scheduledFor = null` rows never match `> :today` or the `>= :start` / `< :end` pair, so they're excluded from both without special-casing `IS NOT NULL`.

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/Repository/AssignDeliveryRepositoryTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add src/Repository/AssignDeliveryRepository.php tests/Repository/AssignDeliveryRepositoryTest.php
git commit -m "add driver-scoped finder methods to AssignDeliveryRepository"
```

---

### Task 3: "Today's deliveries" endpoint

**Files:**
- Create: `src/DataProvider/DriverTodayAssignDeliveriesProvider.php`
- Modify: `src/Entity/AssignDelivery.php`
- Test: `tests/Controller/DriverAssignDeliveriesTest.php` (new file — Task 4 and 5 add to it)

**Interfaces:**
- Consumes: `AssignDeliveryRepository::findTodayForDriver(User $driver): array` (Task 2); `Symfony\Bundle\SecurityBundle\Security::getUser()`.
- Produces: `GET /api/driver/assign-deliveries/today`, group `assignDelivery:driver`. The test file's `driverRun()`/`loginAsDriver()` helpers are reused by Tasks 4 and 5 — keep their names exactly as written here.

- [ ] **Step 1: Write the failing tests**

Create `tests/Controller/DriverAssignDeliveriesTest.php`, modeled on `tests/Controller/AdminDeliveryFleetSummaryTest.php`'s `setUp()`/`em()`/`driverRun()` style:

```php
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
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/Controller/DriverAssignDeliveriesTest.php`
Expected: FAIL — `GET /api/driver/assign-deliveries/today` 404s (route doesn't exist yet).

- [ ] **Step 3: Implement `DriverTodayAssignDeliveriesProvider` in `src/DataProvider/DriverTodayAssignDeliveriesProvider.php`**

Follow `src/DataProvider/PaymentMethodDataProvider.php`'s constructor-injection style (`Symfony\Bundle\SecurityBundle\Security`) and `NonAdminUsersProvider`'s `ProviderInterface` signature:

```php
<?php

declare(strict_types=1);

namespace App\DataProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use Symfony\Bundle\SecurityBundle\Security;

class DriverTodayAssignDeliveriesProvider implements ProviderInterface
{
    public function __construct(
        private AssignDeliveryRepository $assignDeliveryRepository,
        private Security $security,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $driver = $this->security->getUser();
        if (!$driver instanceof User) {
            return [];
        }

        return $this->assignDeliveryRepository->findTodayForDriver($driver);
    }
}
```

- [ ] **Step 4: Wire the operation into `src/Entity/AssignDelivery.php`**

Add `use App\DataProvider\DriverTodayAssignDeliveriesProvider;` and a new operation inside the existing `operations: [...]` array (alongside the one fixed in Task 1):

```php
new GetCollection(
    security: "is_granted('ROLE_DRIVER')",
    uriTemplate: '/driver/assign-deliveries/today',
    provider: DriverTodayAssignDeliveriesProvider::class,
    paginationEnabled: false,
    normalizationContext: ['groups' => ['assignDelivery:driver']],
),
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/Controller/DriverAssignDeliveriesTest.php`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add src/DataProvider/DriverTodayAssignDeliveriesProvider.php src/Entity/AssignDelivery.php tests/Controller/DriverAssignDeliveriesTest.php
git commit -m "add GET /driver/assign-deliveries/today"
```

---

### Task 4: "Upcoming deliveries" endpoint

**Files:**
- Create: `src/DataProvider/DriverUpcomingAssignDeliveriesProvider.php`
- Modify: `src/Entity/AssignDelivery.php`
- Modify: `tests/Controller/DriverAssignDeliveriesTest.php` (from Task 3)

**Interfaces:**
- Consumes: `AssignDeliveryRepository::findUpcomingForDriver(User $driver): array` (Task 2); this task's provider is a near-duplicate of Task 3's with a different repository call — same constructor shape, same `User` guard.
- Produces: `GET /api/driver/assign-deliveries/upcoming`, group `assignDelivery:driver`.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Controller/DriverAssignDeliveriesTest.php`:

```php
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
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/Controller/DriverAssignDeliveriesTest.php`
Expected: FAIL — `GET /api/driver/assign-deliveries/upcoming` 404s.

- [ ] **Step 3: Implement `DriverUpcomingAssignDeliveriesProvider` in `src/DataProvider/DriverUpcomingAssignDeliveriesProvider.php`**

Same shape as `DriverTodayAssignDeliveriesProvider` (Task 3, Step 3), calling `$this->assignDeliveryRepository->findUpcomingForDriver($driver)` instead.

- [ ] **Step 4: Wire the operation into `src/Entity/AssignDelivery.php`**

Add `use App\DataProvider\DriverUpcomingAssignDeliveriesProvider;` and:

```php
new GetCollection(
    security: "is_granted('ROLE_DRIVER')",
    uriTemplate: '/driver/assign-deliveries/upcoming',
    provider: DriverUpcomingAssignDeliveriesProvider::class,
    paginationEnabled: false,
    normalizationContext: ['groups' => ['assignDelivery:driver']],
),
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/Controller/DriverAssignDeliveriesTest.php`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add src/DataProvider/DriverUpcomingAssignDeliveriesProvider.php src/Entity/AssignDelivery.php tests/Controller/DriverAssignDeliveriesTest.php
git commit -m "add GET /driver/assign-deliveries/upcoming"
```

---

### Task 5: "Completed trips" endpoint (paginated)

**Files:**
- Create: `src/DataProvider/DriverCompletedAssignDeliveriesProvider.php`
- Modify: `src/Entity/AssignDelivery.php`
- Modify: `tests/Controller/DriverAssignDeliveriesTest.php` (from Task 3)

**Interfaces:**
- Consumes: `AssignDeliveryRepository::createCompletedForDriverQueryBuilder(User $driver): \Doctrine\ORM\QueryBuilder` (Task 2); `ApiPlatform\State\Pagination\Pagination` and `ApiPlatform\Doctrine\Orm\Paginator`, used exactly as in `src/DataProvider/NonAdminUsersProvider.php`.
- Produces: `GET /api/driver/assign-deliveries/completed`, group `assignDelivery:driver`, paginated at 20/page.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Controller/DriverAssignDeliveriesTest.php`:

```php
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
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/Controller/DriverAssignDeliveriesTest.php`
Expected: FAIL — `GET /api/driver/assign-deliveries/completed` 404s.

- [ ] **Step 3: Implement `DriverCompletedAssignDeliveriesProvider` in `src/DataProvider/DriverCompletedAssignDeliveriesProvider.php`**

Follow `src/DataProvider/NonAdminUsersProvider.php`'s pagination pattern exactly, swapping in the completed-runs query builder:

```php
<?php

declare(strict_types=1);

namespace App\DataProvider;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;
use Symfony\Bundle\SecurityBundle\Security;

class DriverCompletedAssignDeliveriesProvider implements ProviderInterface
{
    public function __construct(
        private AssignDeliveryRepository $assignDeliveryRepository,
        private Security $security,
        private Pagination $pagination,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        $driver = $this->security->getUser();
        if (!$driver instanceof User) {
            return [];
        }

        $queryBuilder = $this->assignDeliveryRepository->createCompletedForDriverQueryBuilder($driver);

        if (!$this->pagination->isEnabled($operation, $context)) {
            return $queryBuilder->getQuery()->getResult();
        }

        [, $offset, $limit] = $this->pagination->getPagination($operation, $context);

        $query = $queryBuilder->setFirstResult($offset)->setMaxResults($limit)->getQuery();

        return new Paginator(new DoctrinePaginator($query, false));
    }
}
```

- [ ] **Step 4: Wire the operation into `src/Entity/AssignDelivery.php`**

Add `use App\DataProvider\DriverCompletedAssignDeliveriesProvider;` and:

```php
new GetCollection(
    security: "is_granted('ROLE_DRIVER')",
    uriTemplate: '/driver/assign-deliveries/completed',
    provider: DriverCompletedAssignDeliveriesProvider::class,
    paginationItemsPerPage: 20,
    normalizationContext: ['groups' => ['assignDelivery:driver']],
),
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/Controller/DriverAssignDeliveriesTest.php`
Expected: PASS

- [ ] **Step 6: Run the full suite once, then the project's standard verification**

Run: `vendor/bin/phpunit`
Run: `vendor/bin/php-cs-fixer fix --dry-run --diff src/Entity/AssignDelivery.php src/Repository/AssignDeliveryRepository.php src/DataProvider/DriverTodayAssignDeliveriesProvider.php src/DataProvider/DriverUpcomingAssignDeliveriesProvider.php src/DataProvider/DriverCompletedAssignDeliveriesProvider.php tests/Controller/DriverAssignDeliveriesTest.php tests/Repository/AssignDeliveryRepositoryTest.php tests/Security/AuthorizationRegressionTest.php`
Run: `vendor/bin/phpstan analyse --memory-limit=1G`
Expected: all green; no new phpstan errors.

- [ ] **Step 7: Commit**

```bash
git add src/DataProvider/DriverCompletedAssignDeliveriesProvider.php src/Entity/AssignDelivery.php tests/Controller/DriverAssignDeliveriesTest.php
git commit -m "add GET /driver/assign-deliveries/completed"
```

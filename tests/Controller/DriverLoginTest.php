<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class DriverLoginTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $uri, array $body): array
    {
        $this->client->request('POST', $uri, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function createDriver(string $email, bool $grantedAccess): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = (new User())->setEmail($email)->setFirstName('a')->setLastName('b');
        $user->setRoles([User::ROLE_USER, User::ROLE_DRIVER]);
        $user->setIsGrantedAccess($grantedAccess);
        $user->setPassword($hasher->hashPassword($user, 'Passw0rd!x'));

        $em->persist($user);
        $em->flush();

        return $user;
    }

    public function testGrantedDriverLogsInWithoutTwoFactor(): void
    {
        $this->createDriver('driver@test.com', true);

        $data = $this->post('/api/driver_login', ['email' => 'driver@test.com', 'password' => 'Passw0rd!x']);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('TFARequired', $data);
        self::assertNotEmpty($data['access_token']);
        self::assertSame('driver@test.com', $data['user']['email']);
    }

    public function testWrongPasswordIsRejected(): void
    {
        $this->createDriver('driver@test.com', true);

        $this->post('/api/driver_login', ['email' => 'driver@test.com', 'password' => 'wrong-password']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testNonDriverCannotUseDriverLogin(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = (new User())->setEmail('customer@test.com')->setFirstName('a')->setLastName('b');
        $user->setPassword($hasher->hashPassword($user, 'Passw0rd!x'));
        $em->persist($user);
        $em->flush();

        $this->post('/api/driver_login', ['email' => 'customer@test.com', 'password' => 'Passw0rd!x']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testDriverWithoutGrantedAccessIsRejected(): void
    {
        $this->createDriver('driver@test.com', false);

        $this->post('/api/driver_login', ['email' => 'driver@test.com', 'password' => 'Passw0rd!x']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTwoFactorDriverStillSkipsTwoFactor(): void
    {
        $driver = $this->createDriver('driver@test.com', true);
        $driver->setTwoFactor(true);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->post('/api/driver_login', ['email' => 'driver@test.com', 'password' => 'Passw0rd!x']);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('TFARequired', $data);
        self::assertNotEmpty($data['access_token']);
    }
}

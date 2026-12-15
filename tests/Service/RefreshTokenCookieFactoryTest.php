<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The refresh-token cookie needs SameSite=None (+ Secure) to survive a cross-site request,
 * and that depends on whether THIS connection is HTTPS, not on APP_ENV: local dev also runs
 * over HTTPS (symfony server:start), and a cross-site dev frontend needs it just as much as
 * production does (see RefreshTokenCookieFactory::isSecureConnection).
 */
final class RefreshTokenCookieFactoryTest extends WebTestCase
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

    private function createUser(string $email): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = (new User())->setEmail($email)->setFirstName('a')->setLastName('b');
        $user->setPassword($hasher->hashPassword($user, 'Passw0rd!x'));

        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function login(bool $https): void
    {
        $this->createUser('cookie-test@test.com');

        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($https) {
            $server['HTTPS'] = 'on';
        }

        $this->client->request(
            'POST',
            '/api/user_login',
            [],
            [],
            $server,
            json_encode(['email' => 'cookie-test@test.com', 'password' => 'Passw0rd!x']),
        );
    }

    public function testCookieIsSecureAndSameSiteNoneOverHttpsEvenOutsideProd(): void
    {
        $this->login(https: true);

        self::assertResponseIsSuccessful();
        $cookie = $this->client->getResponse()->headers->getCookies()[0] ?? null;
        self::assertNotNull($cookie);
        self::assertSame('refresh_token', $cookie->getName());
        self::assertTrue($cookie->isSecure());
        self::assertSame(Cookie::SAMESITE_NONE, $cookie->getSameSite());
    }

    public function testCookieIsLaxAndNotSecureOverPlainHttp(): void
    {
        $this->login(https: false);

        self::assertResponseIsSuccessful();
        $cookie = $this->client->getResponse()->headers->getCookies()[0] ?? null;
        self::assertNotNull($cookie);
        self::assertSame('refresh_token', $cookie->getName());
        self::assertFalse($cookie->isSecure());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
    }
}

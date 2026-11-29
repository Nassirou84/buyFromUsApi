<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Abuse guards (RouteRateLimitListener + guest basket creation).
 *
 * In tests the limiter state lives in an array cache that the kernel resets before
 * every request but the first, so each case boots a fresh client, uses up the
 * caller's quota through the limiter itself, then sends one request. Requests are
 * invalid on purpose (no reference, no product id...) so nothing calls Paystack or
 * Google.
 */
final class RouteRateLimitTest extends WebTestCase
{
    private const IP = '203.0.113.10';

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
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function limitedRoutes(): iterable
    {
        yield 'google sign-in' => ['POST', '/api/auth/google', 'google_login', 20];
        yield 'mobile google sign-in' => ['POST', '/api/mobile/auth/google', 'google_login', 20];
        yield 'verify payment' => ['POST', '/api/paystack/verify-payment', 'payment_verify', 30];
        yield 'abort payment' => ['POST', '/api/paystack/abort-payment', 'payment_abort', 30];
        yield 'basket add' => ['POST', '/api/basket/add', 'basket_add', 60];
        yield 'guest basket (every call)' => ['GET', '/api/guest/basket', 'guest_basket', 120];
    }

    #[DataProvider('limitedRoutes')]
    public function testLastAllowedRequestGoesThrough(string $method, string $uri, string $limiter, int $limit): void
    {
        $this->useUp($limiter, 'ip_' . self::IP, $limit - 1);
        $this->send($method, $uri);

        self::assertNotSame(429, $this->client->getResponse()->getStatusCode());
    }

    #[DataProvider('limitedRoutes')]
    public function testRequestOverTheLimitGets429(string $method, string $uri, string $limiter, int $limit): void
    {
        $this->useUp($limiter, 'ip_' . self::IP, $limit);
        $this->send($method, $uri);

        $this->assertTooManyRequests();
    }

    #[DataProvider('limitedRoutes')]
    public function testOtherIpsKeepTheirOwnQuota(string $method, string $uri, string $limiter, int $limit): void
    {
        $this->useUp($limiter, 'ip_198.51.100.7', $limit);
        $this->send($method, $uri);

        self::assertNotSame(429, $this->client->getResponse()->getStatusCode());
    }

    public function testGuestBasketCreationIsLimited(): void
    {
        $this->useUp('guest_basket_create', 'ip_' . self::IP, 30);
        $this->send('GET', '/api/guest/basket');

        $this->assertTooManyRequests();
    }

    public function testShopperWithABasketIsNotHitByTheCreationLimit(): void
    {
        $this->send('GET', '/api/guest/basket');
        self::assertResponseIsSuccessful();
        $uid = $this->client->getCookieJar()->get('guest_basket_uid')?->getValue();
        self::assertNotNull($uid);

        $this->client = $this->freshClient();
        $this->useUp('guest_basket_create', 'ip_' . self::IP, 30);
        $this->client->getCookieJar()->set(new Cookie('guest_basket_uid', $uid));
        $this->send('GET', '/api/guest/basket');

        self::assertResponseIsSuccessful();
        self::assertSame($uid, $this->client->getCookieJar()->get('guest_basket_uid')?->getValue());
    }

    private function freshClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function useUp(string $limiter, string $key, int $tokens): void
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.' . $limiter);
        if ($tokens > 0) {
            self::assertTrue($factory->create($key)->consume($tokens)->isAccepted());
        }
    }

    private function send(string $method, string $uri): void
    {
        $this->client->request($method, $uri, server: [
            'REMOTE_ADDR' => self::IP,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
    }

    private function assertTooManyRequests(): void
    {
        $response = $this->client->getResponse();
        self::assertSame(429, $response->getStatusCode());
        self::assertSame(['error' => 'too_many_requests'], json_decode((string) $response->getContent(), true));
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }
}

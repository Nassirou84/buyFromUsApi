<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Test environment only (config/services.yaml, when@test, decorating "test.client"): a client from
 * WebTestCase::createClient() starts like a new browser, logged out and with an empty rate-limiter cache, as it did
 * before PersistentTestLoginTokenStorage and PersistentTestCachePool. They keep their state for one client's
 * requests only.
 */
final class FreshTestClient
{
    public static function create(KernelBrowser $client): KernelBrowser
    {
        PersistentTestLoginTokenStorage::clear();
        PersistentTestCachePool::forget();

        return $client;
    }
}

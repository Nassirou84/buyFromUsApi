<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Test environment only (config/services.yaml, when@test): stands in for the "rate_limiter.cache" pool (Redis in
 * production), which holds the device-signature nonces, the throttles and the attempt counters.
 *
 * The test pool is an array adapter, emptied whenever the test client reboots the kernel or resets its services,
 * i.e. between two requests, so a replayed nonce or a PIN lockout could never be observed. This one lives for the
 * whole test and is emptied before each test by ResetTestLoginExtension.
 */
final class PersistentTestCachePool implements CacheItemPoolInterface, CacheInterface, ResetInterface
{
    private static ?ArrayAdapter $pool = null;

    public static function forget(): void
    {
        self::$pool = null;
    }

    /** Called between requests (kernel.reset): deliberately keeps the entries, see the class comment. */
    public function reset(): void
    {
    }

    private static function pool(): ArrayAdapter
    {
        return self::$pool ??= new ArrayAdapter(0, false);
    }

    public function getItem(string $key): CacheItemInterface
    {
        return self::pool()->getItem($key);
    }

    public function getItems(array $keys = []): iterable
    {
        return self::pool()->getItems($keys);
    }

    public function hasItem(string $key): bool
    {
        return self::pool()->hasItem($key);
    }

    public function clear(string $prefix = ''): bool
    {
        return self::pool()->clear($prefix);
    }

    public function deleteItem(string $key): bool
    {
        return self::pool()->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return self::pool()->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        return self::pool()->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return self::pool()->saveDeferred($item);
    }

    public function commit(): bool
    {
        return self::pool()->commit();
    }

    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        return self::pool()->get($key, $callback, $beta, $metadata);
    }

    public function delete(string $key): bool
    {
        return self::pool()->delete($key);
    }
}

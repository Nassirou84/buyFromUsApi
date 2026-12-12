<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Redis;
use Throwable;

/**
 * Counts product-page views without hitting the database on every request: recordView() only
 * touches Redis, and the app:product-views:sync cron job (ProductViewSyncCommand) periodically
 * flushes the pending counts into Product::viewCount with one UPDATE per product.
 */
final class ProductViewService
{
    private const COUNTER_PREFIX = 'product_view:count:';
    private const PENDING_SLUGS_KEY = 'product_view:pending_slugs';

    public function __construct(
        private Redis $redis,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /** Bumps the pending view counter for $slug. Never throws: a view is not worth failing the page over. */
    public function recordView(string $slug): void
    {
        try {
            $this->redis->incr(self::COUNTER_PREFIX . $slug);
            $this->redis->sAdd(self::PENDING_SLUGS_KEY, $slug);
        } catch (Throwable $e) {
            $this->logger->error('Could not record a product view for slug {slug}: {message}', ['slug' => $slug, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Flushes every pending counter into product.view_count (one UPDATE per product) and clears
     * the Redis keys it consumed. Returns how many products were updated.
     */
    public function syncToDatabase(): int
    {
        $slugs = $this->redis->sMembers(self::PENDING_SLUGS_KEY);
        if ([] === $slugs) {
            return 0;
        }

        $connection = $this->entityManager->getConnection();
        $updated = 0;

        foreach ($slugs as $slug) {
            // getDel: read and clear the counter in one round trip, so a view recorded between
            // this and the sRem below starts a fresh counter instead of being silently dropped.
            $count = (int) $this->redis->getDel(self::COUNTER_PREFIX . $slug);
            $this->redis->sRem(self::PENDING_SLUGS_KEY, $slug);

            if ($count <= 0) {
                continue;
            }

            $affected = $connection->executeStatement(
                'UPDATE product SET view_count = view_count + :count WHERE slug = :slug',
                ['count' => $count, 'slug' => $slug],
            );

            if ($affected > 0) {
                ++$updated;
            }
        }

        return $updated;
    }
}

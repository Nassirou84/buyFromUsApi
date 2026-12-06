<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Every test starts logged out with an empty rate-limiter cache (see PersistentTestLoginTokenStorage and
 * PersistentTestCachePool).
 */
final class ResetTestLoginExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements PreparationStartedSubscriber {
            public function notify(PreparationStarted $event): void
            {
                PersistentTestLoginTokenStorage::clear();
                PersistentTestCachePool::forget();
            }
        });
    }
}

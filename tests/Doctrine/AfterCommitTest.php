<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\AfterCommit;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class AfterCommitTest extends TestCase
{
    public function testRunsTheCallbacksOnceCommittedOrTheRollbackOnesInstead(): void
    {
        $afterCommit = new AfterCommit($this->createStub(LoggerInterface::class));
        $ran = [];
        $afterCommit->defer(static function () use (&$ran): void { $ran[] = 'commit 1'; }, static function () use (&$ran): void { $ran[] = 'rollback 1'; });
        $afterCommit->rolledBack();
        $afterCommit->defer(static function () use (&$ran): void { $ran[] = 'commit 2'; }, static function () use (&$ran): void { $ran[] = 'rollback 2'; });
        $afterCommit->committed();
        $afterCommit->committed();

        self::assertSame(['rollback 1', 'commit 2'], $ran, 'each callback once, and only its own outcome');
    }

    public function testAFailingCallbackIsLoggedAndDoesNotStopTheOthers(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $afterCommit = new AfterCommit($logger);
        $ran = false;
        $afterCommit->defer(static fn () => throw new RuntimeException('broker down'));
        $afterCommit->defer(static function () use (&$ran): void { $ran = true; });

        $afterCommit->committed();

        self::assertTrue($ran);
    }
}

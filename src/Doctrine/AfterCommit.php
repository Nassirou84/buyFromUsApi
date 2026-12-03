<?php

declare(strict_types=1);

namespace App\Doctrine;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Work to run once the current database transaction is committed (dropped if it is rolled back). For side effects
 * other processes act on, e.g. queueing a search re-index: a worker must never read data that is not committed yet.
 *
 * AfterCommitMiddleware calls committed() / rolledBack() on the outermost commit or rollback of the connection.
 */
final class AfterCommit implements ResetInterface
{
    /** @var list<callable(): void> */
    private array $callbacks = [];

    /** @var list<callable(): void> */
    private array $rollbackCallbacks = [];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param callable(): void        $callback   run after the commit
     * @param (callable(): void)|null $onRollback run instead if the transaction is rolled back
     */
    public function defer(callable $callback, ?callable $onRollback = null): void
    {
        $this->callbacks[] = $callback;
        if (null !== $onRollback) {
            $this->rollbackCallbacks[] = $onRollback;
        }
    }

    /**
     * The data is saved: a callback that fails is logged, it must not fail the request that saved it.
     */
    public function committed(): void
    {
        $callbacks = $this->callbacks;
        $this->callbacks = $this->rollbackCallbacks = [];
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $this->logger->error('After-commit callback failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /** Between two worker messages or requests: nothing carries over. */
    public function reset(): void
    {
        $this->callbacks = $this->rollbackCallbacks = [];
    }

    public function rolledBack(): void
    {
        $rollbackCallbacks = $this->rollbackCallbacks;
        $this->callbacks = $this->rollbackCallbacks = [];
        foreach ($rollbackCallbacks as $callback) {
            $callback();
        }
    }
}

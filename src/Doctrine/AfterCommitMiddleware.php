<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/**
 * Tells AfterCommit when a transaction really ends. DBAL only calls the driver's commit() / rollBack() for the
 * outermost transaction (nested ones are savepoints), so these are the moments the data is saved or discarded.
 */
#[AsMiddleware]
final class AfterCommitMiddleware implements Middleware
{
    public function __construct(private readonly AfterCommit $afterCommit)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        $afterCommit = $this->afterCommit;

        return new class($driver, $afterCommit) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly AfterCommit $afterCommit)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->afterCommit) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly AfterCommit $afterCommit)
                    {
                        parent::__construct($connection);
                    }

                    public function commit(): void
                    {
                        parent::commit();
                        $this->afterCommit->committed();
                    }

                    public function rollBack(): void
                    {
                        try {
                            parent::rollBack();
                        } finally {
                            $this->afterCommit->rolledBack();
                        }
                    }
                };
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Elasticsearch could not be reached or rejected a request.
 */
final class ElasticsearchException extends RuntimeException
{
}

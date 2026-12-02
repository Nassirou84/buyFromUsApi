<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Meta AI could not be reached or refused the request (other than a content-policy block).
 */
final class MetaAiException extends RuntimeException
{
}

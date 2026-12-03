<?php

declare(strict_types=1);

namespace App\Enumeration;

enum BlockedTransactionStatusEnum: string
{
    /** Waiting for a trusted device to approve or deny it. */
    case PENDING = 'pending';
    /** A trusted device approved it: the requesting device is now trusted and can pay. */
    case APPROVED = 'approved';
    /** A trusted device denied it: the requesting device is revoked. */
    case DENIED = 'denied';
    /** Nobody answered before expiresAt. */
    case EXPIRED = 'expired';
}

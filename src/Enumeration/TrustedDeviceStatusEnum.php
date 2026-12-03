<?php

declare(strict_types=1);

namespace App\Enumeration;

/**
 * Lifecycle of a device bound to an account by its cryptographic key.
 *
 * - TRUSTED: may pay, and may approve or deny other devices' blocked payments.
 * - PENDING: known (it signed in) but not trusted yet; its payments are blocked
 *   until a trusted device approves one of them.
 * - REVOKED: denied from a trusted device or removed; payments stay blocked and no
 *   new approval request is raised for it.
 */
enum TrustedDeviceStatusEnum: string
{
    case TRUSTED = 'trusted';
    case PENDING = 'pending';
    case REVOKED = 'revoked';
}

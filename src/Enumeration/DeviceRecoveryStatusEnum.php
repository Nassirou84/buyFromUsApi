<?php

declare(strict_types=1);

namespace App\Enumeration;

enum DeviceRecoveryStatusEnum: string
{
    /** Identity checked by support; the device becomes trusted at scheduledFor. */
    case SCHEDULED = 'scheduled';
    /** The waiting period ended (or a trusted device approved it sooner): the device is trusted. */
    case COMPLETED = 'completed';
    /** Cancelled by support, or the device was blocked by the user before it became trusted. */
    case CANCELLED = 'cancelled';
}

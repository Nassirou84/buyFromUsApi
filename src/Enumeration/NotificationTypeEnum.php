<?php

declare(strict_types=1);

namespace App\Enumeration;

enum NotificationTypeEnum: string
{
    /** A payment from an untrusted device was blocked and waits for approval from a trusted device. */
    case DEVICE_APPROVAL_REQUEST = 'device_approval_request';
    /** A device was approved from a trusted device. */
    case DEVICE_APPROVED = 'device_approved';
    /** A device was denied (revoked) from a trusted device. */
    case DEVICE_DENIED = 'device_denied';
    /** Suggests setting an account recovery PIN (sent once a card is saved). */
    case RECOVERY_PIN_SUGGESTED = 'recovery_pin_suggested';
    /** Support checked the recovery PIN (successfully or not). */
    case RECOVERY_PIN_CHECKED = 'recovery_pin_checked';
    case GENERAL = 'general';
}

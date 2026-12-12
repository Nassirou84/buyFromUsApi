<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Security alert email about a device on the user's account: a new device signed in, a
 * device's waiting period started (email confirmation / support recovery), or a device just
 * became trusted. It carries a single-use "This wasn't me" link that blocks the device when
 * opened on one of the user's trusted devices. Routed to async_default; handled by
 * DeviceAlertMessageHandler.
 */
readonly class DeviceAlertMessage
{
    public const REASON_NEW_DEVICE = 'new_device_sign_in';
    public const REASON_DEVICE_TRUSTED = 'device_trusted';

    public function __construct(
        public int $userId,
        public int $deviceId,
        /** Plain single-use token for the block link (only its hash is stored). */
        public string $blockToken,
        /** new_device_sign_in, email_verification or support_recovery. */
        public string $reason,
        /** ATOM date the device becomes trusted, for waiting-period alerts. */
        public ?string $trustScheduledAt = null,
    ) {
    }
}

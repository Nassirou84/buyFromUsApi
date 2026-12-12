<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\UserProfile;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class UserProfileTest extends TestCase
{
    public function testLastSentAtDefaultsToNullAndRoundTripsThroughTheSetter(): void
    {
        $profile = new UserProfile();
        self::assertNull($profile->getCartReminderLastSentAt());
        $now = new DateTimeImmutable('2026-01-01 10:00:00');
        $profile->setCartReminderLastSentAt($now);
        self::assertSame($now, $profile->getCartReminderLastSentAt());
    }
}

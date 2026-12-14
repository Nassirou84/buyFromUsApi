<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\User;
use App\Entity\UserProfile;
use App\Service\MarketingEmailService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Per-type send cooldowns for marketing emails, stored on UserProfile.
 */
final class MarketingEmailServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testCanSendWhenNeverSent(): void
    {
        $service = new MarketingEmailService($this->em);
        self::assertTrue($service->canSend(new UserProfile(), MarketingEmailService::TYPE_CART_REMINDER));
    }

    public function testCannotSendInsideCooldownThenCanAfterItPasses(): void
    {
        $profile = new UserProfile();
        $service = new MarketingEmailService($this->em);
        $profile->setCartReminderLastSentAt(new DateTimeImmutable('-1 day'));
        self::assertFalse($service->canSend($profile, MarketingEmailService::TYPE_CART_REMINDER)); // 3d cooldown
        $profile->setCartReminderLastSentAt(new DateTimeImmutable('-4 days'));
        self::assertTrue($service->canSend($profile, MarketingEmailService::TYPE_CART_REMINDER));
    }

    public function testMarkSentStampsNow(): void
    {
        $user = (new User())
            ->setEmail('marketing-cooldown@example.test')
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User');
        $profile = (new UserProfile())->setUser($user);
        $user->setUserProfile($profile);
        $this->em->persist($user);
        $this->em->persist($profile);
        $this->em->flush();
        $profileId = $profile->getId();
        $this->em->clear();

        $service = new MarketingEmailService($this->em);
        $before = new DateTimeImmutable('-5 seconds');
        $service->markSent($this->em->find(UserProfile::class, $profileId), MarketingEmailService::TYPE_CART_REMINDER);
        $this->em->clear();

        $reloaded = $this->em->find(UserProfile::class, $profileId);
        self::assertNotNull($reloaded);
        $stamped = $reloaded->getCartReminderLastSentAt();
        self::assertNotNull($stamped);
        self::assertGreaterThanOrEqual($before, $stamped);
        self::assertLessThanOrEqual(new DateTimeImmutable('+5 seconds'), $stamped);

        // Another type stays untouched.
        self::assertNull($reloaded->getDealStartedLastSentAt());
        self::assertNull($reloaded->getInactivityReminderLastSentAt());
    }
}

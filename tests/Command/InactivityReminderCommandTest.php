<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\PromoCode;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Message\InactivityReminderMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:inactivity-reminder emails users inactive for 30+ days (no login since, or never
 * logged in and created 30+ days ago), respecting their inactivity-reminder opt-in and the 30-day
 * cooldown (MarketingEmailService). An unused personal promo code, if any, is attached to the email.
 */
final class InactivityReminderCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->transport = static::getContainer()->get('messenger.transport.async_priority_low');
        $this->transport->reset();
    }

    private function user(
        string $email,
        ?UserProfile $profile,
        ?string $lastLoginAt,
        string $createdAt = '-40 days',
    ): User {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User')
            ->setCreatedAt(new DateTimeImmutable($createdAt));

        if (null !== $lastLoginAt) {
            $user->setLastLoginAt(new DateTime($lastLoginAt));
        }

        $this->em->persist($user);

        if (null !== $profile) {
            $profile->setUser($user);
            $user->setUserProfile($profile);
            $this->em->persist($profile);
        }

        return $user;
    }

    private function execCommand(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:inactivity-reminder'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
    }

    public function testInactiveSinceLastLoginIsQueuedWithoutDiscountAndCooldownIsStamped(): void
    {
        $this->user('a@example.test', new UserProfile(), '-35 days');
        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(InactivityReminderMessage::class, $message);
        self::assertSame('a@example.test', $message->email);
        self::assertSame('Test User', $message->fullName);
        self::assertSame(35, $message->daysInactive);
        self::assertNull($message->discountCode);
        self::assertNull($message->discountPercent);
        self::assertNull($message->discountExpiresAt);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getInactivityReminderLastSentAt(), 'the cooldown is stamped');
    }

    public function testOptedOutUserIsNotQueued(): void
    {
        $this->user('b@example.test', (new UserProfile())->setInactivityReminder(false), '-35 days');
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testInsideCooldownIsNotQueued(): void
    {
        $this->user(
            'c@example.test',
            (new UserProfile())->setInactivityReminderLastSentAt(new DateTimeImmutable('-1 day')),
            '-35 days',
        );
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testUserWithoutProfileDoesNotCrashAndIsNotQueued(): void
    {
        $this->user('d@example.test', null, '-35 days');
        $this->em->flush();

        $this->execCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testNeverLoggedInUserIncludedByCreatedAtAndDaysComputedFromIt(): void
    {
        $this->user('e@example.test', new UserProfile(), null, '-35 days');
        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(InactivityReminderMessage::class, $message);
        self::assertSame('e@example.test', $message->email);
        self::assertSame(35, $message->daysInactive);
    }

    public function testInactiveUserWithUnusedPersonalPromoCodeGetsDiscountFields(): void
    {
        $user = $this->user('f@example.test', new UserProfile(), '-35 days');
        $promoCode = (new PromoCode())
            ->setCode('COMEBACK20')
            ->setDiscount('20')
            ->setExpiresAt(new DateTime('+10 days'))
            ->setUser($user)
            ->setIsActive(true);
        $this->em->persist($promoCode);
        $this->em->flush();

        $this->execCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(InactivityReminderMessage::class, $message);
        self::assertSame('f@example.test', $message->email);
        self::assertSame('COMEBACK20', $message->discountCode);
        self::assertSame(20, $message->discountPercent);
        self::assertSame($promoCode->getExpiresAt()->format('d/m/Y'), $message->discountExpiresAt);
    }
}

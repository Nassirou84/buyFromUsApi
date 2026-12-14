<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\PromoCode;
use App\Entity\PromoCodeUsage;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Message\PromoCodeExpiringMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:promo-code-expiring emails users whose personal promo code expires within 3 days,
 * respecting their promo-code-expiring opt-in and the 3-day cooldown (MarketingEmailService).
 */
final class PromoCodeExpiringCommandTest extends KernelTestCase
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

    private function userWithPromoCode(string $email, ?UserProfile $profile, string $code): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User');
        $this->em->persist($user);

        if (null !== $profile) {
            $profile->setUser($user);
            $user->setUserProfile($profile);
            $this->em->persist($profile);
        }

        $promoCode = (new PromoCode())
            ->setCode($code)
            ->setDiscount('10')
            ->setExpiresAt(new DateTime('+2 days'))
            ->setUser($user)
            ->setIsActive(true);
        $this->em->persist($promoCode);

        return $user;
    }

    public function testQueuesOneEmailPerExpiringCodeAndRespectsOptOutAndCooldownAndUsage(): void
    {
        // User A: opted in, never emailed -> queued.
        $this->userWithPromoCode('a@example.test', new UserProfile(), 'WELCOME10A');

        // User B: opted out -> not queued.
        $this->userWithPromoCode('b@example.test', (new UserProfile())->setPromoCodeExpiring(false), 'WELCOME10B');

        // User C: opted in, but emailed 1 day ago (3d cooldown) -> not queued.
        $this->userWithPromoCode(
            'c@example.test',
            (new UserProfile())->setPromoCodeExpiringLastSentAt(new DateTimeImmutable('-1 day')),
            'WELCOME10C',
        );

        // User D: has no UserProfile row at all -> not queued, no error.
        $this->userWithPromoCode('d@example.test', null, 'WELCOME10D');

        // User E: opted in, never emailed, but the code already has a usage -> excluded at the query level.
        $userE = $this->userWithPromoCode('e@example.test', new UserProfile(), 'WELCOME10E');
        $this->em->flush();
        $promoCodeE = $this->em->getRepository(PromoCode::class)->findOneBy(['code' => 'WELCOME10E']);
        $usage = (new PromoCodeUsage())->setUser($userE)->setPromoCode($promoCodeE);
        $this->em->persist($usage);

        $this->em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:promo-code-expiring'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(PromoCodeExpiringMessage::class, $message);
        self::assertSame('a@example.test', $message->email);
        self::assertSame('Test User', $message->fullName);
        self::assertSame('WELCOME10A', $message->code);
        self::assertSame(10, $message->discountPercent);
        self::assertIsString($message->expiresAt);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getPromoCodeExpiringLastSentAt(), 'the cooldown is stamped');

        $userB = $this->em->getRepository(User::class)->findOneBy(['email' => 'b@example.test']);
        self::assertNull($userB->getUserProfile()->getPromoCodeExpiringLastSentAt());
    }
}

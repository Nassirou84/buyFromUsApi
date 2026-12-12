<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\PromoCode;
use App\Entity\PromoCodeUsage;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Message\PromoCodeOfferMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:promo-code-offer emails users who got a personal promo code in the last 24h and
 * haven't used it yet, respecting their promo-code-offer opt-in and the 3-day cooldown
 * (MarketingEmailService).
 */
final class PromoCodeOfferCommandTest extends KernelTestCase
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

    private function userWithPromoCode(string $email, ?UserProfile $profile, string $code, ?float $minSpend = null): User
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
            ->setDiscount('15')
            ->setCreatedAt(new DateTime('-2 hours'))
            ->setUser($user)
            ->setIsActive(true)
            ->setMinSpend($minSpend);
        $this->em->persist($promoCode);

        return $user;
    }

    public function testQueuesOneEmailPerRecentCodeAndRespectsOptOutAndCooldownAndUsage(): void
    {
        // User A: opted in, never emailed, code has a min spend -> queued with minOrderAmount set.
        $this->userWithPromoCode('a@example.test', new UserProfile(), 'OFFER10A', 50.0);

        // User B: opted out -> not queued.
        $this->userWithPromoCode('b@example.test', (new UserProfile())->setPromoCodeOffer(false), 'OFFER10B');

        // User C: opted in, but emailed 1 day ago (3d cooldown) -> not queued.
        $this->userWithPromoCode(
            'c@example.test',
            (new UserProfile())->setPromoCodeOfferLastSentAt(new DateTimeImmutable('-1 day')),
            'OFFER10C',
        );

        // User D: has no UserProfile row at all -> not queued, no error.
        $this->userWithPromoCode('d@example.test', null, 'OFFER10D');

        // User E: opted in, never emailed, code without a min spend -> queued with minOrderAmount null.
        $this->userWithPromoCode('e@example.test', new UserProfile(), 'OFFER10E');

        // User F: opted in, never emailed, but the code already has a usage -> excluded at the query level.
        $userF = $this->userWithPromoCode('f@example.test', new UserProfile(), 'OFFER10F');
        $this->em->flush();
        $promoCodeF = $this->em->getRepository(PromoCode::class)->findOneBy(['code' => 'OFFER10F']);
        $usage = (new PromoCodeUsage())->setUser($userF)->setPromoCode($promoCodeF);
        $this->em->persist($usage);

        // User G: opted in, never emailed, but the code was created more than 24h ago -> excluded at the query level.
        $this->userWithPromoCode('g@example.test', new UserProfile(), 'OFFER10G');
        $this->em->flush();
        $promoCodeG = $this->em->getRepository(PromoCode::class)->findOneBy(['code' => 'OFFER10G']);
        $promoCodeG->setCreatedAt(new DateTime('-48 hours'));

        $this->em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:promo-code-offer'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $sent = $this->transport->getSent();
        self::assertCount(2, $sent);

        $messages = array_map(static fn ($envelope) => $envelope->getMessage(), $sent);
        $byEmail = [];
        foreach ($messages as $message) {
            self::assertInstanceOf(PromoCodeOfferMessage::class, $message);
            $byEmail[$message->email] = $message;
        }

        self::assertArrayHasKey('a@example.test', $byEmail);
        self::assertArrayHasKey('e@example.test', $byEmail);

        $messageA = $byEmail['a@example.test'];
        self::assertSame('Test User', $messageA->fullName);
        self::assertSame('OFFER10A', $messageA->code);
        self::assertSame(15, $messageA->discountPercent);
        self::assertNull($messageA->expiresAt);
        self::assertSame(50.0, $messageA->minOrderAmount);
        self::assertNotSame('', $messageA->currency);

        $messageE = $byEmail['e@example.test'];
        self::assertNull($messageE->minOrderAmount);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getPromoCodeOfferLastSentAt(), 'the cooldown is stamped');

        $userB = $this->em->getRepository(User::class)->findOneBy(['email' => 'b@example.test']);
        self::assertNull($userB->getUserProfile()->getPromoCodeOfferLastSentAt());
    }
}

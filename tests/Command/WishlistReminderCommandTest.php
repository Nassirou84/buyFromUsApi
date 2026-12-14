<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Entity\Wishlist;
use App\Message\WishlistReminderMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:wishlist-reminder emails users with a stale wishlist, respecting their wishlist-reminder
 * opt-in and the 7-day cooldown (MarketingEmailService).
 */
final class WishlistReminderCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Category $category;
    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->persist($this->category = (new Category())->setTitle('Informatique'));
        $this->em->flush();
        $this->transport = static::getContainer()->get('messenger.transport.async_priority_low');
        $this->transport->reset();
    }

    private function product(string $uid): Product
    {
        return (new Product())
            ->setUid($uid)
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('Brand')
            ->setUsdPrice(10.0)
            ->setFullPrice(12.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setSlug('product-' . $uid)
            ->setCategory($this->category);
    }

    private function userWithStaleWishlist(string $email, ?UserProfile $profile, string $productUid): User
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

        $product = $this->product($productUid);
        $this->em->persist($product);

        $wishlist = (new Wishlist())
            ->setUser($user)
            ->setProduct($product)
            ->setPriceAtAdd(10.0)
            ->setCreatedAt(new DateTime('-10 days'));
        $this->em->persist($wishlist);

        return $user;
    }

    public function testQueuesOneEmailPerStaleWishlistAndRespectsOptOutAndCooldown(): void
    {
        // User A: opted in, never emailed -> queued.
        $this->userWithStaleWishlist('a@example.test', new UserProfile(), 'a');

        // User B: opted out -> not queued.
        $this->userWithStaleWishlist('b@example.test', (new UserProfile())->setWishlistReminder(false), 'b');

        // User C: opted in, but emailed 1 day ago (7d cooldown) -> not queued.
        $this->userWithStaleWishlist(
            'c@example.test',
            (new UserProfile())->setWishlistReminderLastSentAt(new DateTimeImmutable('-1 day')),
            'c',
        );

        // User D: has no UserProfile row at all -> not queued, no error.
        $this->userWithStaleWishlist('d@example.test', null, 'd');

        $this->em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:wishlist-reminder'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(WishlistReminderMessage::class, $message);
        self::assertSame('a@example.test', $message->email);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getWishlistReminderLastSentAt(), 'the cooldown is stamped');
    }
}

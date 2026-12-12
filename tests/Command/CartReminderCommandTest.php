<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Message\CartReminderMessage;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:cart-reminder emails users with an abandoned basket, respecting their cart-reminder opt-in
 * and the 3-day cooldown (MarketingEmailService).
 */
final class CartReminderCommandTest extends KernelTestCase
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

    private function userWithAbandonedCart(string $email, ?UserProfile $profile, string $productUid): User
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

        $basket = (new Basket())->setUid('basket-' . $productUid)->setUser($user);
        $this->em->persist($basket);

        $product = $this->product($productUid);
        $this->em->persist($product);

        $item = (new BasketItem())
            ->setProduct($product)
            ->setBasket($basket)
            ->setPriceAtAdd(10.0)
            ->setQuantity(1)
            ->setCreatedAt(new DateTime('-2 days'));
        $this->em->persist($item);

        return $user;
    }

    public function testQueuesOneEmailPerAbandonedCartAndRespectsOptOutAndCooldown(): void
    {
        // User A: opted in, never emailed -> queued.
        $this->userWithAbandonedCart('a@example.test', new UserProfile(), 'a');

        // User B: opted out -> not queued.
        $this->userWithAbandonedCart('b@example.test', (new UserProfile())->setCartReminder(false), 'b');

        // User C: opted in, but emailed 1 day ago (3d cooldown) -> not queued.
        $this->userWithAbandonedCart(
            'c@example.test',
            (new UserProfile())->setCartReminderLastSentAt(new DateTimeImmutable('-1 day')),
            'c',
        );

        // User D: has no UserProfile row at all -> not queued, no error.
        $this->userWithAbandonedCart('d@example.test', null, 'd');

        $this->em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:cart-reminder'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(CartReminderMessage::class, $message);
        self::assertSame('a@example.test', $message->email);

        $this->em->clear();
        $userA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($userA->getUserProfile()->getCartReminderLastSentAt(), 'the cooldown is stamped');
    }
}

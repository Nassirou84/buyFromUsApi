<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\DealCampaign;
use App\Entity\DealItem;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\UserProfile;
use App\Entity\Wishlist;
use App\Message\DealStartedMessage;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * app:marketing:deal-started emails users who have a just-started deal's product in their basket or
 * wishlist, respecting their deal-started opt-in and the 1-day cooldown (MarketingEmailService). Basket
 * wins over wishlist when a user has the product in both. A campaign that only just ended (not started)
 * in the lookback window is excluded. A user matching several distinct just-started deal products in the
 * same run gets one email per product.
 */
final class DealStartedCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Category $category;
    private InMemoryTransport $transport;

    /** @var array<string, Basket> baskets created in the current test, keyed by owner email */
    private array $baskets = [];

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

    private function campaign(string $slug, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): DealCampaign
    {
        return (new DealCampaign())
            ->setTitle('Campaign ' . $slug)
            ->setSlug($slug)
            ->setStartsAt($startsAt)
            ->setEndsAt($endsAt);
    }

    private function userWithProfile(string $email, ?UserProfile $profile): User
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

        return $user;
    }

    private function putInBasket(User $user, Product $product): void
    {
        $basket = $this->baskets[$user->getEmail()] ?? null;
        if (null === $basket) {
            $basket = (new Basket())->setUid('basket-' . $user->getEmail())->setUser($user);
            $this->em->persist($basket);
            $this->baskets[$user->getEmail()] = $basket;
        }

        $item = (new BasketItem())
            ->setProduct($product)
            ->setBasket($basket)
            ->setPriceAtAdd(10.0)
            ->setQuantity(1);
        $this->em->persist($item);
    }

    private function putInWishlist(User $user, Product $product): void
    {
        $wishlist = (new Wishlist())
            ->setProduct($product)
            ->setUser($user)
            ->setPriceAtAdd(10.0);
        $this->em->persist($wishlist);
    }

    private function runDealStartedCommand(): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:marketing:deal-started'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester;
    }

    public function testBasketMatchQueuesEmailAndRespectsOptOutCooldownAndNoProfile(): void
    {
        $now = new DateTimeImmutable();

        // User A: opted in, never emailed, product in basket, campaign started 5 minutes ago -> queued.
        $userA = $this->userWithProfile('a@example.test', new UserProfile());
        $productA = $this->product('a');
        $this->em->persist($productA);
        $campaignA = $this->campaign('campaign-a', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaignA);
        $itemA = new DealItem($campaignA, $productA, 20);
        $this->em->persist($itemA);
        $this->putInBasket($userA, $productA);

        // User B: opted out -> not queued.
        $userB = $this->userWithProfile('b@example.test', (new UserProfile())->setDealStarted(false));
        $productB = $this->product('b');
        $this->em->persist($productB);
        $campaignB = $this->campaign('campaign-b', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaignB);
        $itemB = new DealItem($campaignB, $productB, 20);
        $this->em->persist($itemB);
        $this->putInBasket($userB, $productB);

        // User C: opted in, but emailed 1 hour ago (1-day cooldown) -> not queued.
        $userC = $this->userWithProfile(
            'c@example.test',
            (new UserProfile())->setDealStartedLastSentAt($now->modify('-1 hour')),
        );
        $productC = $this->product('c');
        $this->em->persist($productC);
        $campaignC = $this->campaign('campaign-c', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaignC);
        $itemC = new DealItem($campaignC, $productC, 20);
        $this->em->persist($itemC);
        $this->putInBasket($userC, $productC);

        // User D: has no UserProfile row at all -> not queued, no error.
        $userD = $this->userWithProfile('d@example.test', null);
        $productD = $this->product('d');
        $this->em->persist($productD);
        $campaignD = $this->campaign('campaign-d', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaignD);
        $itemD = new DealItem($campaignD, $productD, 20);
        $this->em->persist($itemD);
        $this->putInBasket($userD, $productD);

        $this->em->flush();
        // Clear the identity map: DealCampaign::$items is the inverse OneToMany side, so it never picks up
        // the DealItem created above in-memory (only the owning side, DealItem::$campaign, was set); a fresh
        // load reads it correctly, matching how the command sees it when run as its own process.
        $this->em->clear();

        $this->runDealStartedCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(DealStartedMessage::class, $message);
        self::assertSame('a@example.test', $message->email);
        self::assertSame('cart', $message->sourceLabel);
        self::assertSame($productA->getTitle(), $message->productTitle);
        self::assertSame($productA->getActualPrice(), $message->oldPrice);
        self::assertSame($itemA->apply($productA->getActualPrice() ?? 0.0), $message->newPrice);
        self::assertSame(20, $message->discountPercent);
        self::assertSame($campaignA->getEndsAt()?->format('d/m/Y'), $message->dealEndsAt);

        $this->em->clear();
        $reloadedA = $this->em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertNotNull($reloadedA->getUserProfile()->getDealStartedLastSentAt(), 'the cooldown is stamped');
    }

    public function testWishlistOnlyMatchQueuesEmailWithWishlistSourceLabel(): void
    {
        $now = new DateTimeImmutable();

        $user = $this->userWithProfile('wish@example.test', new UserProfile());
        $product = $this->product('wish');
        $this->em->persist($product);
        $campaign = $this->campaign('campaign-wish', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaign);
        $item = new DealItem($campaign, $product, 15);
        $this->em->persist($item);
        $this->putInWishlist($user, $product);

        $this->em->flush();
        // Clear the identity map: DealCampaign::$items is the inverse OneToMany side, so it never picks up
        // the DealItem created above in-memory (only the owning side, DealItem::$campaign, was set); a fresh
        // load reads it correctly, matching how the command sees it when run as its own process.
        $this->em->clear();

        $this->runDealStartedCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(DealStartedMessage::class, $message);
        self::assertSame('wish@example.test', $message->email);
        self::assertSame('wishlist', $message->sourceLabel);
    }

    public function testCampaignThatOnlyJustEndedIsExcluded(): void
    {
        $now = new DateTimeImmutable();

        $user = $this->userWithProfile('ended@example.test', new UserProfile());
        $product = $this->product('ended');
        $this->em->persist($product);
        // Started well before the 15-minute lookback window, but ended inside it: must be excluded.
        $campaign = $this->campaign('campaign-ended', $now->modify('-10 days'), $now->modify('-5 minutes'));
        $this->em->persist($campaign);
        $item = new DealItem($campaign, $product, 15);
        $this->em->persist($item);
        $this->putInBasket($user, $product);

        $this->em->flush();
        // Clear the identity map: DealCampaign::$items is the inverse OneToMany side, so it never picks up
        // the DealItem created above in-memory (only the owning side, DealItem::$campaign, was set); a fresh
        // load reads it correctly, matching how the command sees it when run as its own process.
        $this->em->clear();

        $this->runDealStartedCommand();

        self::assertCount(0, $this->transport->getSent());
    }

    public function testSameProductInBasketAndWishlistSendsOnlyOneEmailAndBasketWins(): void
    {
        $now = new DateTimeImmutable();

        $user = $this->userWithProfile('both@example.test', new UserProfile());
        $product = $this->product('both');
        $this->em->persist($product);
        $campaign = $this->campaign('campaign-both', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaign);
        $item = new DealItem($campaign, $product, 15);
        $this->em->persist($item);
        $this->putInBasket($user, $product);
        $this->putInWishlist($user, $product);

        $this->em->flush();
        // Clear the identity map: DealCampaign::$items is the inverse OneToMany side, so it never picks up
        // the DealItem created above in-memory (only the owning side, DealItem::$campaign, was set); a fresh
        // load reads it correctly, matching how the command sees it when run as its own process.
        $this->em->clear();

        $this->runDealStartedCommand();

        $sent = $this->transport->getSent();
        self::assertCount(1, $sent, 'only one email for one matching product, even if matched by both sources');
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(DealStartedMessage::class, $message);
        self::assertSame('cart', $message->sourceLabel, 'basket wins over wishlist');
    }

    public function testSoldOutDealItemIsExcludedEvenWhenTheCampaignJustStarted(): void
    {
        $now = new DateTimeImmutable();

        $user = $this->userWithProfile('soldout@example.test', new UserProfile());
        $product = $this->product('soldout');
        $this->em->persist($product);
        $campaign = $this->campaign('campaign-soldout', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaign);
        // quantityLimit 0 means 0 units remain (getRemainingQuantity() = max(0, 0 - 0) = 0), so
        // isAvailableFor() is false even though the campaign itself just started.
        $item = (new DealItem($campaign, $product, 15))->setQuantityLimit(0);
        $this->em->persist($item);
        $this->putInBasket($user, $product);

        $this->em->flush();
        // Clear the identity map: DealCampaign::$items is the inverse OneToMany side, so it never picks up
        // the DealItem created above in-memory (only the owning side, DealItem::$campaign, was set); a fresh
        // load reads it correctly, matching how the command sees it when run as its own process.
        $this->em->clear();

        $this->runDealStartedCommand();

        self::assertCount(0, $this->transport->getSent(), 'a sold-out deal item is not announced');
    }

    public function testUserMatchingTwoDifferentJustStartedDealsGetsBothEmailsInTheSameRun(): void
    {
        $now = new DateTimeImmutable();

        $user = $this->userWithProfile('two@example.test', new UserProfile());

        $productOne = $this->product('two-one');
        $this->em->persist($productOne);
        $campaignOne = $this->campaign('campaign-two-one', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaignOne);
        $itemOne = new DealItem($campaignOne, $productOne, 10);
        $this->em->persist($itemOne);
        $this->putInBasket($user, $productOne);

        $productTwo = $this->product('two-two');
        $this->em->persist($productTwo);
        $campaignTwo = $this->campaign('campaign-two-two', $now->modify('-5 minutes'), $now->modify('+5 days'));
        $this->em->persist($campaignTwo);
        $itemTwo = new DealItem($campaignTwo, $productTwo, 30);
        $this->em->persist($itemTwo);
        $this->putInBasket($user, $productTwo);

        $this->em->flush();
        // Clear the identity map: DealCampaign::$items is the inverse OneToMany side, so it never picks up
        // the DealItem created above in-memory (only the owning side, DealItem::$campaign, was set); a fresh
        // load reads it correctly, matching how the command sees it when run as its own process.
        $this->em->clear();

        $this->runDealStartedCommand();

        $sent = $this->transport->getSent();
        self::assertCount(2, $sent, 'one email per distinct matching product in the same run, not collapsed by the cooldown');

        $productTitles = array_map(
            static fn ($envelope) => $envelope->getMessage()->productTitle,
            $sent,
        );
        self::assertContains($productOne->getTitle(), $productTitles);
        self::assertContains($productTwo->getTitle(), $productTitles);
    }
}

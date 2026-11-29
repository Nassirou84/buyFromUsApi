<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\Rating;
use App\Entity\User;
use App\Service\OrderService;
use App\Service\RatingService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Public review pages are cached, and moderating one of the product's ratings
 * (going live or offline) clears that product's cached pages.
 */
final class ProductRatingsCacheTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private RatingService $ratingService;
    private Product $product;
    private Order $order;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->ratingService = $container->get(RatingService::class);

        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->user = (new User())->setEmail('rater@test.com')->setPassword('x')->setFirstName('Jane')->setLastName('doe');
        $this->em->persist($this->user);

        $category = (new Category())->setTitle('Cat');
        $this->em->persist($category);
        $this->product = (new Product())
            ->setTitle('Product')
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice(1000.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setUid('P-RATED')
            ->setSlug('rated-product');
        $this->em->persist($this->product);

        $basket = (new Basket())->setUid('B-RATED');
        $this->em->persist($basket);
        $item = (new BasketItem())->setProduct($this->product)->setQuantity(1)->setPriceAtAdd(1000.0)->setBasket($basket);
        $basket->addBasketItem($item);
        $this->em->persist($item);
        $this->em->flush();

        $this->order = $container->get(OrderService::class)->createPendingOrder([
            'fullName' => 'Jane Doe',
            'email' => 'rater@test.com',
            'phone' => '+2250700000000',
            'street' => 'Rue des Jardins',
            'city' => 'Cocody',
            'state' => 'Abidjan',
            'shippingOption' => 'free',
        ], $basket);
    }

    public function testPageIsServedFromCacheUntilARatingIsModerated(): void
    {
        $live = $this->rating('R-1', true);
        $pending = $this->rating('R-2', false);

        $first = $this->ratingService->getPublicRatingsPage('P-RATED', 1, 10);
        self::assertSame(1, $first['total']);
        self::assertSame('R-1', $first['items'][0]['uid']);
        self::assertSame('Jane D.', $first['items'][0]['author']);
        self::assertArrayNotHasKey('isLive', $first['items'][0]);

        // A direct DB change (no moderation) is not seen: the page comes from the cache.
        $pending->setIsLive(true);
        $this->em->flush();
        self::assertSame($first, $this->ratingService->getPublicRatingsPage('P-RATED', 1, 10));
        $pending->setIsLive(false);
        $this->em->flush();

        // Moderation clears every cached page of the product.
        $this->ratingService->setLive('R-2', true);
        self::assertSame(2, $this->ratingService->getPublicRatingsPage('P-RATED', 1, 10)['total']);

        $this->ratingService->setLive($live->getUid(), false);
        $afterOffline = $this->ratingService->getPublicRatingsPage('P-RATED', 1, 10);
        self::assertSame(1, $afterOffline['total']);
        self::assertSame('R-2', $afterOffline['items'][0]['uid']);
    }

    public function testRecentPositiveRatingsForTheHomePage(): void
    {
        $this->rating('R-OLD', true, 5, 'Great', '-2 days');
        $this->rating('R-NEW', true, 4, 'Good', '-1 hour');
        $this->rating('R-THREE', true, 3, 'Correct', '-1 day');
        $this->rating('R-LOW', true, 2, 'Bof');
        $this->rating('R-SILENT', true, 5, null);
        $this->rating('R-BLANK', true, 5, '');
        $pending = $this->rating('R-PENDING', false, 5, 'Not moderated yet', '-1 minute');

        $recent = $this->ratingService->getRecentPositiveRatings(10);

        // Live, 3+ stars, with text, newest first.
        self::assertSame(['R-NEW', 'R-THREE', 'R-OLD'], array_column($recent, 'uid'));
        self::assertSame('Jane D.', $recent[0]['author']);
        self::assertSame(
            ['uid' => 'P-RATED', 'slug' => 'rated-product', 'title' => 'Product', 'coverImage' => null],
            $recent[0]['product'],
        );
        self::assertArrayNotHasKey('isLive', $recent[0]);

        self::assertSame(['R-NEW'], array_column($this->ratingService->getRecentPositiveRatings(1), 'uid'));

        // Cached until a rating is moderated, then refreshed.
        self::assertSame($recent, $this->ratingService->getRecentPositiveRatings(10));
        $this->ratingService->setLive($pending->getUid(), true);
        self::assertSame(['R-PENDING', 'R-NEW', 'R-THREE', 'R-OLD'], array_column($this->ratingService->getRecentPositiveRatings(10), 'uid'));
    }

    public function testRecentRatingsEndpointCapsTheLimit(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/api/ratings/recent', ['limit' => 500]);

        self::assertResponseIsSuccessful();
        self::assertSame(['items' => []], json_decode((string) $client->getResponse()->getContent(), true));
    }

    public function testUnknownProductIsNotFoundAndNotCached(): void
    {
        try {
            $this->ratingService->getPublicRatingsPage('P-LATER', 1, 10);
            self::fail('Expected product_not_found');
        } catch (InvalidArgumentException $e) {
            self::assertSame('product_not_found', $e->getMessage());
        }

        $this->product->setUid('P-LATER');
        $this->em->flush();

        self::assertSame(0, $this->ratingService->getPublicRatingsPage('P-LATER', 1, 10)['total']);
    }

    private function rating(string $uid, bool $isLive, int $rate = 4, ?string $content = null, string $createdAt = 'now'): Rating
    {
        $rating = (new Rating())
            ->setUid($uid)
            ->setRatedBy($this->user)
            ->setProduct($this->product)
            ->setCurrentOrder($this->order)
            ->setRate($rate)
            ->setContent($content)
            ->setIsLive($isLive)
            ->setCreatedAt(new DateTime($createdAt));
        $this->em->persist($rating);
        $this->em->flush();

        return $rating;
    }
}

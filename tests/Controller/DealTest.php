<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Category;
use App\Entity\DealItem;
use App\Entity\Product;
use App\Entity\PromoCode;
use App\Entity\User;
use App\Service\OrderService;
use App\Service\PriceCalculator;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;

/**
 * Deal campaigns: managed by admins (products added one at a time with a percentage and an optional quantity limit),
 * priced through dealPrice (actualPrice stays the normal price), charged at checkout and counted once paid.
 */
final class DealTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $userIds = [];

    /** @var array<string, int> product ids by title */
    private array $productIds = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Electronique');
        $em->persist($category);
        foreach (['admin' => [User::ROLE_ADMIN], 'customer' => []] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $users[$name] = $user;
        }
        // [usdPrice (cost), fullPrice (retail, USD)]: fullPrice carries a margin over cost (15%/17%/17%, the
        // historical tiers) so a 10% deal discount stays comfortably above cost; testDiscountRules exercises
        // Casque's 15% margin specifically ('1 - 1/1.15').
        foreach (['Casque' => [100.0, 115.0], 'Souris' => [20.0, 23.4], 'Clavier' => [40.0, 46.8]] as $title => [$usdPrice, $fullPrice]) {
            $product = (new Product())->setUid('P-' . $title)->setTitle($title)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice($usdPrice)->setFullPrice($fullPrice)->setIsAvailable(true)->setProductCondition('new')
                ->setCategory($category)->setSlug(strtolower($title));
            $em->persist($product);
            $products[$title] = $product;
        }
        $em->flush();
        $this->userIds = array_map(static fn (User $u): int => (int) $u->getId(), $users);
        $this->productIds = array_map(static fn (Product $p): int => (int) $p->getId(), $products);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(?string $as, string $method, string $uri, ?array $body = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->userIds[$as]), 'api');
        }
        $client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'PATCH' === $method && str_starts_with($uri, '/api/admin/deals/') && !str_contains($uri, '/products') ? 'application/merge-patch+json' : 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    /** A campaign through the API; live now unless other dates are given. */
    private function createCampaign(string $title = 'Black Friday', string $starts = '-1 day', string $ends = '+2 days', bool $active = true): int
    {
        [$status, $campaign] = $this->request('admin', 'POST', '/api/admin/deals', [
            'title' => $title,
            'color' => '#e11d48',
            'startsAt' => (new DateTimeImmutable($starts))->format(DATE_ATOM),
            'endsAt' => (new DateTimeImmutable($ends))->format(DATE_ATOM),
            'isActive' => $active,
        ]);
        self::assertSame(201, $status, json_encode($campaign));

        return (int) $campaign['id'];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function addProduct(int $campaignId, string $title, array $deal): array
    {
        return $this->request('admin', 'POST', "/api/admin/deals/$campaignId/products", ['productId' => $this->productIds[$title]] + $deal);
    }

    private function product(string $title): Product
    {
        $em = $this->em();
        $em->clear();

        return $em->find(Product::class, $this->productIds[$title]);
    }

    public function testOnlyAdminsManageDealsAndAnyoneSeesTheLiveOnes(): void
    {
        $id = $this->createCampaign();
        $this->addProduct($id, 'Souris', ['discountPercent' => 10]);

        foreach ([null, 'customer'] as $as) {
            $expected = null === $as ? 401 : 403;
            self::assertSame($expected, $this->request($as, 'GET', '/api/admin/deals')[0]);
            self::assertSame($expected, $this->request($as, 'POST', '/api/admin/deals', ['title' => 'X'])[0]);
            self::assertSame($expected, $this->request($as, 'PATCH', "/api/admin/deals/$id", ['isActive' => false])[0]);
            self::assertSame($expected, $this->request($as, 'GET', "/api/admin/deals/$id/products")[0]);
            self::assertSame($expected, $this->request($as, 'POST', "/api/admin/deals/$id/products", ['productId' => $this->productIds['Casque'], 'discountPercent' => 5])[0]);
            self::assertSame($expected, $this->request($as, 'PATCH', "/api/admin/deals/$id/products/" . $this->productIds['Souris'], ['discountPercent' => 5])[0]);
            self::assertSame($expected, $this->request($as, 'DELETE', "/api/admin/deals/$id/products/" . $this->productIds['Souris'])[0]);
            self::assertSame($expected, $this->request($as, 'POST', '/api/admin/deal/upload-image')[0]);
        }

        [$status, $live] = $this->request(null, 'GET', '/api/deals');
        self::assertSame([200, ['black-friday']], [$status, array_column($live['member'], 'slug')]);
        self::assertSame(1, $live['member'][0]['productCount']);
        self::assertSame(200, $this->request(null, 'GET', '/api/deals/black-friday')[0]);
    }

    public function testACampaignNeedsAPeriodAndGetsAUniqueSlug(): void
    {
        $this->createCampaign('Ventes flash');
        [$status, $second] = $this->request('admin', 'POST', '/api/admin/deals', [
            'title' => 'Ventes flash', 'startsAt' => (new DateTimeImmutable('+5 days'))->format(DATE_ATOM), 'endsAt' => (new DateTimeImmutable('+6 days'))->format(DATE_ATOM),
        ]);
        self::assertSame([201, 'ventes-flash-2', 'upcoming'], [$status, $second['slug'], $second['status']]);

        self::assertSame(422, $this->request('admin', 'POST', '/api/admin/deals', [
            'title' => 'Backwards', 'startsAt' => (new DateTimeImmutable('+2 days'))->format(DATE_ATOM), 'endsAt' => (new DateTimeImmutable('+1 day'))->format(DATE_ATOM),
        ])[0]);
        self::assertSame(404, $this->request(null, 'GET', '/api/deals/ventes-flash-2')[0], 'not live yet');
    }

    public function testDiscountRules(): void
    {
        $id = $this->createCampaign();
        $casque = $this->product('Casque');
        $max = PriceCalculator::maxDiscountWithoutLoss((float) $casque->getUsdPrice(), (float) $casque->getActualPrice());
        self::assertSame(13, $max, '15% margin: 1 - 1/1.15');

        self::assertSame('invalid_discount_percent', $this->addProduct($id, 'Casque', ['discountPercent' => 0])[1]['error']);
        self::assertSame('invalid_discount_percent', $this->addProduct($id, 'Casque', ['discountPercent' => 91])[1]['error']);
        self::assertSame('invalid_quantity_limit', $this->addProduct($id, 'Casque', ['discountPercent' => 10, 'quantityLimit' => 0])[1]['error']);

        [$status, $body] = $this->addProduct($id, 'Casque', ['discountPercent' => 30]);
        self::assertSame([422, 'deal_below_cost', 13], [$status, $body['error'], $body['maxDiscountWithoutLoss']]);

        [$status, $body] = $this->addProduct($id, 'Casque', ['discountPercent' => 30, 'allowLoss' => true, 'quantityLimit' => 5]);
        self::assertSame(201, $status);
        self::assertSame([30, 5, 0, true, true], [
            $body['products'][0]['discountPercent'], $body['products'][0]['quantityLimit'], $body['products'][0]['soldQuantity'],
            $body['products'][0]['allowLoss'], $body['products'][0]['belowCost'],
        ]);
        self::assertSame(409, $this->addProduct($id, 'Casque', ['discountPercent' => 10])[0], 'once per campaign');

        // Taking the loss confirmation back while the discount is below cost is refused.
        [$status] = $this->request('admin', 'PATCH', "/api/admin/deals/$id/products/" . $this->productIds['Casque'], ['allowLoss' => false]);
        self::assertSame(422, $status);
    }

    public function testAProductIsInOneDealAtATime(): void
    {
        $first = $this->createCampaign('Premier');
        $this->addProduct($first, 'Souris', ['discountPercent' => 10]);

        $overlapping = $this->createCampaign('Second', '+1 day', '+5 days');
        [$status, $body] = $this->addProduct($overlapping, 'Souris', ['discountPercent' => 5]);
        self::assertSame([409, 'product_in_another_deal', 'Premier'], [$status, $body['error'], $body['campaign']['title']]);

        $later = $this->createCampaign('Plus tard', '+3 days', '+4 days');
        self::assertSame(201, $this->addProduct($later, 'Souris', ['discountPercent' => 5])[0], 'after the first one ends');

        // Moving the later campaign onto the first one is refused, so is reactivating an overlapping one.
        self::assertSame(409, $this->request('admin', 'PATCH', "/api/admin/deals/$later", ['startsAt' => (new DateTimeImmutable('+1 day'))->format(DATE_ATOM)])[0]);
        $inactive = $this->createCampaign('Inactive', '-1 day', '+1 day', false);
        self::assertSame(201, $this->addProduct($inactive, 'Souris', ['discountPercent' => 5])[0], 'an inactive campaign does not compete');
        self::assertSame(409, $this->request('admin', 'PATCH', "/api/admin/deals/$inactive", ['isActive' => true])[0]);
    }

    public function testTheDealPriceIsSeparateFromTheNormalPrice(): void
    {
        $id = $this->createCampaign();
        $this->addProduct($id, 'Souris', ['discountPercent' => 10, 'quantityLimit' => 2]);
        $upcoming = $this->createCampaign('Bientôt', '+1 day', '+2 days');
        $this->addProduct($upcoming, 'Clavier', ['discountPercent' => 10]);

        $mouse = $this->product('Souris');
        $normal = $mouse->getActualPrice();
        self::assertSame($normal, PriceCalculator::calculate($mouse->getFullPrice()), 'actualPrice stays the normal price');
        self::assertSame(round($normal * 0.9), $mouse->getDealPrice());
        self::assertSame(['percent' => 10, 'remaining' => 2, 'slug' => 'black-friday'], [
            'percent' => $mouse->getDeal()['percent'], 'remaining' => $mouse->getDeal()['remaining'], 'slug' => $mouse->getDeal()['campaign']['slug'],
        ]);
        self::assertSame(round($normal * 0.9), $mouse->getEffectivePriceForVariant(null, 2));
        self::assertSame($normal, $mouse->getEffectivePriceForVariant(null, 3), 'not enough units left for the whole line');

        self::assertNull($this->product('Clavier')->getDealPrice(), 'not started');
        self::assertNull($this->product('Casque')->getDeal());

        // The search document carries the deal; effectivePrice is what price filters and sorting use.
        $document = (new \App\Service\ProductSearchDocumentBuilder())->build($this->product('Souris'));
        self::assertSame([$normal, round($normal * 0.9), round($normal * 0.9), true, 10, 'black-friday'], [
            $document['actualPrice'], $document['dealPrice'], $document['effectivePrice'], $document['onDeal'], $document['dealPercent'], $document['dealCampaign']['slug'],
        ]);
        $keyboard = (new \App\Service\ProductSearchDocumentBuilder())->build($this->product('Clavier'));
        self::assertSame([false, null, $keyboard['actualPrice']], [$keyboard['onDeal'], $keyboard['dealPrice'], $keyboard['effectivePrice']]);

        // The API exposes both prices.
        [, $read] = $this->request(null, 'GET', '/api/products/' . $this->productIds['Souris']);
        self::assertSame([$normal, round($normal * 0.9), 10], [(float) $read['actualPrice'], (float) $read['dealPrice'], $read['deal']['percent']]);
    }

    public function testCheckoutChargesTheDealPriceTakesNoPromoCodeOnItAndCountsTheSale(): void
    {
        $id = $this->createCampaign();
        $this->addProduct($id, 'Souris', ['discountPercent' => 10, 'quantityLimit' => 2]);

        // A guest checkout: no user left logged in by the requests above.
        static::getContainer()->get('security.token_storage')->setToken(null);
        $em = $this->em();
        $em->clear();
        $mouse = $em->find(Product::class, $this->productIds['Souris']);
        $keyboard = $em->find(Product::class, $this->productIds['Clavier']);
        $promo = (new PromoCode())->setCode('MOINS10')->setType('percentage')->setDiscount('10')->setTerms(PromoCode::APPLY_ALL_USERS)
            ->setIsActive(true)->setCreatedAt(new DateTime('-1 day'));
        $em->persist($promo);
        $basket = (new Basket())->setUid('B-DEAL')->setCreatedAt(new DateTimeImmutable());
        $em->persist($basket);
        foreach ([[$mouse, 2], [$keyboard, 1]] as [$product, $quantity]) {
            $item = (new BasketItem())->setProduct($product)->setQuantity($quantity)->setBasket($basket)
                ->setCreatedAt(new DateTime())->setPriceAtAdd((float) $product->getEffectivePriceForVariant(null));
            $basket->addBasketItem($item);
            $em->persist($item);
        }
        $em->flush();

        // The basket total and the promo preview shown before paying match what the order charges.
        self::assertSame(round($mouse->getActualPrice() * 0.9) * 2 + $keyboard->getActualPrice(), $basket->getTotalAmount());
        self::assertSame($keyboard->getActualPrice() * 0.10, static::getContainer()->get(\App\Service\PromoCodeService::class)->discountedAmount('MOINS10', $basket));

        $order = static::getContainer()->get(OrderService::class)->createPendingOrder(['email' => 'guest@test.com', 'fullName' => 'Guest'], $basket, 'MOINS10');

        $dealPrice = round($mouse->getActualPrice() * 0.9);
        $keyboardPrice = $keyboard->getActualPrice();
        $lines = [];
        foreach ($order->getProducts() as $line) {
            $lines[$line->getProduct()->getTitle()] = [$line->getUnitPrice(), $line->getDealDiscountPercent()];
        }
        self::assertSame(['Souris' => [$dealPrice, 10], 'Clavier' => [$keyboardPrice, null]], $lines);
        self::assertSame(round($keyboardPrice * 0.10, 1), $order->getDiscount(), 'the promo code only discounts the line not on deal');

        $sold = fn (): int => $this->em()->getRepository(DealItem::class)->findOneBy(['product' => $this->productIds['Souris']])->getSoldQuantity();
        self::assertSame(0, $sold(), 'counted once paid');
        static::getContainer()->get(OrderService::class)->confirmOrderAsPaid($order->getUid());
        static::getContainer()->get(OrderService::class)->confirmOrderAsPaid($order->getUid());
        $this->em()->clear();
        self::assertSame(2, $sold(), 'once, even when the payment is confirmed twice');
        self::assertNull($this->product('Souris')->getDealPrice(), 'sold out: back at the normal price');
    }
}

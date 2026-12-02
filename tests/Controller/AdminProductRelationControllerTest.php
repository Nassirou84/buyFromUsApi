<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Automobile;
use App\Entity\CarCompatibility;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\RelatedProduct;
use App\Entity\User;
use App\Service\ProductRelationService;
use App\Service\RelatedProductService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class AdminProductRelationControllerTest extends WebTestCase
{
    private const CASE_UID = 'P-case01';
    private const PHONE_UID = 'P-phone1';
    private const OTHER_CASE_UID = 'P-case02';
    private const WATCH_UID = 'P-watch1';
    private const MATS_UID = 'P-mats01';
    private const FOLIO_UID = 'P-folio1';
    private const FR_CASE_UID = 'P-case03';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var array<string, int> automobile ids by "model year" */
    private array $automobileIds = [];

    /** The api firewall is stateless, so each request runs on a fresh client logged in as this user. */
    private ?int $userId = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->seed();
    }

    private function seed(): void
    {
        $electronics = (new Category())->setTitle('Electronique');
        $automobile = (new Category())->setTitle('Automobile');
        $this->em->persist($electronics);
        $this->em->persist($automobile);

        $this->product(self::CASE_UID, 'MAKAVO Magnetic Case Compatible with Nothing Phone 4a Pro, Translucent Matte Shockproof', $electronics);
        $this->product(self::PHONE_UID, 'Nothing Phone 4a Pro 256GB Unlocked Smartphone', $electronics);
        $this->product(self::OTHER_CASE_UID, 'Wsaurbnit Case for Nothing Phone 4a Pro Translucent', $electronics);
        $this->product(self::WATCH_UID, 'Samsung Galaxy Watch 7 Magnetic Charger', $electronics);
        $this->product(self::FOLIO_UID, 'Smart Folio for iPad Pro 13 inch', $electronics);
        $this->product(self::FR_CASE_UID, 'Coque transparente compatibles avec Nothing Phone 4a Pro', $electronics);
        $this->product(self::MATS_UID, 'All-Weather Floor Mats for Mazda 6 2014-2016 Sedan', $automobile);

        foreach ([['Mazda3', 2016], ['Mazda6', 2017], ['Mazda6', 2016], ['Mazda6', 2015], ['Mazda6', 2014]] as [$model, $year]) {
            $car = (new Automobile())
                ->setAutomobileType(Automobile::AUTOMOBILE_TYPE_CAR)
                ->setBrand('Mazda')
                ->setModel($model)
                ->setYear($year)
                ->setTrim('Grand Touring');
            $this->em->persist($car);
        }

        $this->em->flush();
        foreach ($this->em->getRepository(Automobile::class)->findAll() as $car) {
            $this->automobileIds[$car->getModel() . ' ' . $car->getYear()] = (int) $car->getId();
        }
        $this->em->clear();
    }

    private function product(string $uid, string $title, Category $category): void
    {
        $product = (new Product())
            ->setUid($uid)
            ->setTitle($title)
            ->setSeller('amazon')
            ->setBrand('BRAND')
            ->setSlug(strtolower($uid))
            ->setUsdPrice(20.0)
            ->setFullPrice(25.0)
            ->setLatestPrice(30.0)
            ->setIsAvailable(true)
            ->setProductCondition(Product::PRODUCT_CONDITION_NEW)
            ->setCategory($category);
        $this->em->persist($product);
    }

    /** @param list<string> $roles */
    private function loginAs(array $roles): void
    {
        $user = (new User())
            ->setEmail('admin@test.com')
            ->setFirstName('Test')
            ->setLastName('Admin')
            ->setRoles($roles)
            ->setPassword('x');
        $this->em->persist($user);
        $this->em->flush();
        $this->userId = $user->getId();
    }

    /**
     * Sends one request on a fresh client (loginUser() only covers one request on the stateless
     * api firewall). $beforeRequest runs inside that client's kernel, e.g. to prime its cache.
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $uri, ?array $body = null, ?callable $beforeRequest = null): array
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (null !== $this->userId) {
            $this->client->loginUser($this->em->find(User::class, $this->userId), 'api');
        }
        if (null !== $beforeRequest) {
            $beforeRequest();
        }
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @return list<string> uids related to the product, in any order */
    private function relatedUids(string $uid): array
    {
        $this->em->clear();
        $product = $this->em->getRepository(Product::class)->findOneBy(['uid' => $uid]);

        return array_map(
            static fn (RelatedProduct $r): string => (string) $r->getRelated()?->getUid(),
            $this->em->getRepository(RelatedProduct::class)->findBy(['product' => $product]),
        );
    }

    public function testSuggestsProductsMatchingTheCompatibleWithPartOfTheTitle(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $data = $this->json('GET', '/api/admin/product/' . self::CASE_UID . '/related-suggestions');

        self::assertResponseIsSuccessful();
        self::assertFalse($data['isAutomobile']);
        self::assertSame(self::CASE_UID, $data['product']['uid']);
        $uids = array_column($data['suggestions'], 'uid');
        self::assertContains(self::PHONE_UID, $uids);
        self::assertContains(self::OTHER_CASE_UID, $uids);
        self::assertNotContains(self::CASE_UID, $uids, 'the product never suggests itself');
        self::assertNotContains(self::WATCH_UID, $uids, 'one shared generic word ("magnetic") is not enough');
        self::assertNotContains(self::FOLIO_UID, $uids, 'one shared "compatible with" word ("pro") is not enough');
        self::assertContains(self::FR_CASE_UID, $uids, 'French "compatibles avec" titles match too');
        self::assertSame(['nothing', 'phone', '4a', 'pro'], array_values(array_intersect(
            ['nothing', 'phone', '4a', 'pro'],
            $data['suggestions'][0]['matchedTerms'],
        )));
        self::assertFalse($data['suggestions'][0]['alreadyRelated']);
    }

    public function testFrenchCompatiblesAvecSegmentWeighsMore(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $data = $this->json('GET', '/api/admin/product/' . self::FR_CASE_UID . '/related-suggestions');

        self::assertResponseIsSuccessful();
        $phone = array_values(array_filter($data['suggestions'], static fn (array $s): bool => self::PHONE_UID === $s['uid']))[0];
        // nothing, phone, 4a, pro come from "compatibles avec …" and weigh 3 each.
        self::assertSame(12, $phone['score']);
        self::assertNotContains('compatibles', $phone['matchedTerms']);
    }

    public function testManualSearchUsesTheQueryInsteadOfTheTitle(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $data = $this->json('GET', '/api/admin/product/' . self::CASE_UID . '/related-suggestions?q=galaxy%20watch');

        self::assertResponseIsSuccessful();
        self::assertSame([self::WATCH_UID], array_column($data['suggestions'], 'uid'));
    }

    public function testAddingRelatedProductsLinksBothWaysAndSkipsDuplicates(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);
        $phoneRelated = function (): array {
            $phone = $this->em->getRepository(Product::class)->findOneBy(['uid' => self::PHONE_UID]);

            return static::getContainer()->get(RelatedProductService::class)->getRelatedProducts($phone);
        };

        $data = $this->json('POST', '/api/admin/product/' . self::CASE_UID . '/related-products', [
            'relatedUids' => [self::PHONE_UID, self::OTHER_CASE_UID, self::CASE_UID, 'P-unknown', self::PHONE_UID],
            'relationType' => RelatedProduct::RELATION_TYPE_SIMILAR,
        ], function () use ($phoneRelated): void {
            self::assertSame([], $phoneRelated(), 'primes the phone cache in the kernel that handles the request');
        });

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $data['created']);
        $related = $this->relatedUids(self::CASE_UID);
        sort($related);
        self::assertSame([self::OTHER_CASE_UID, self::PHONE_UID], $related);
        self::assertSame([self::CASE_UID], $this->relatedUids(self::PHONE_UID), 'the reverse link is created too');

        $this->em->clear();
        $cached = $phoneRelated();
        self::assertSame([self::CASE_UID], array_column($cached, 'uid'), 'the cached related items were invalidated');
        self::assertSame(RelatedProduct::RELATION_TYPE_SIMILAR, $cached[0]['relationType']);

        $again = $this->json('POST', '/api/admin/product/' . self::CASE_UID . '/related-products', [
            'relatedUids' => [self::PHONE_UID],
        ]);
        self::assertSame(0, $again['created']);
        self::assertCount(2, $this->relatedUids(self::CASE_UID));

        $suggestions = $this->json('GET', '/api/admin/product/' . self::CASE_UID . '/related-suggestions');
        $phoneRow = array_values(array_filter($suggestions['suggestions'], static fn (array $s): bool => self::PHONE_UID === $s['uid']))[0];
        self::assertTrue($phoneRow['alreadyRelated']);
    }

    public function testMainProductAddedAfterItsAccessoriesSuggestsThemAsAccessoriesFirst(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        // The cases ("… compatible with Nothing Phone 4a Pro") already exist when the phone is added.
        $data = $this->json('GET', '/api/admin/product/' . self::PHONE_UID . '/related-suggestions');

        self::assertResponseIsSuccessful();
        $types = array_column($data['suggestions'], 'suggestedRelationType', 'uid');
        $accessories = [self::CASE_UID, self::OTHER_CASE_UID, self::FR_CASE_UID];
        foreach ($accessories as $uid) {
            self::assertSame(RelatedProduct::RELATION_TYPES_ACCESSORIES, $types[$uid] ?? null, $uid . ' is an accessory of the phone');
        }
        $top = array_slice(array_column($data['suggestions'], 'uid'), 0, 3);
        sort($top);
        sort($accessories);
        self::assertSame($accessories, $top, 'accessories are ranked first');
        self::assertArrayNotHasKey(self::FOLIO_UID, $types, '"for iPad Pro" does not name this phone');
    }

    public function testAccessoryAddedAfterItsMainProductSuggestsItAsMainAndSiblingsAsSimilar(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $data = $this->json('GET', '/api/admin/product/' . self::CASE_UID . '/related-suggestions');

        $types = array_column($data['suggestions'], 'suggestedRelationType', 'uid');
        self::assertSame(ProductRelationService::RELATION_MAIN, $types[self::PHONE_UID]);
        self::assertSame(RelatedProduct::RELATION_TYPE_SIMILAR, $types[self::OTHER_CASE_UID], 'two cases for the same phone');
        self::assertSame(RelatedProduct::RELATION_TYPE_SIMILAR, $types[self::FR_CASE_UID], 'its title also names the phone, but it is another accessory of it');
    }

    public function testEachLinkIsStoredWithItsMeaningOnBothSides(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        // Adding the phone: the case is its accessory, the other case only linked as similar.
        $data = $this->json('POST', '/api/admin/product/' . self::PHONE_UID . '/related-products', [
            'items' => [
                ['uid' => self::CASE_UID, 'relationType' => RelatedProduct::RELATION_TYPES_ACCESSORIES],
                ['uid' => self::OTHER_CASE_UID, 'relationType' => RelatedProduct::RELATION_TYPE_SIMILAR],
            ],
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $data['created']);

        self::assertSame(RelatedProduct::RELATION_TYPES_ACCESSORIES, $this->relationType(self::PHONE_UID, self::CASE_UID));
        self::assertSame(RelatedProduct::RELATION_TYPE_COMPLEMENTARY, $this->relationType(self::CASE_UID, self::PHONE_UID));
        self::assertSame(RelatedProduct::RELATION_TYPE_SIMILAR, $this->relationType(self::PHONE_UID, self::OTHER_CASE_UID));
        self::assertSame(RelatedProduct::RELATION_TYPE_SIMILAR, $this->relationType(self::OTHER_CASE_UID, self::PHONE_UID));

        // Adding an accessory after its phone: "main" is the same link seen from the accessory.
        $this->json('POST', '/api/admin/product/' . self::FR_CASE_UID . '/related-products', [
            'items' => [['uid' => self::PHONE_UID, 'relationType' => ProductRelationService::RELATION_MAIN]],
        ]);
        self::assertSame(RelatedProduct::RELATION_TYPE_COMPLEMENTARY, $this->relationType(self::FR_CASE_UID, self::PHONE_UID));
        self::assertSame(RelatedProduct::RELATION_TYPES_ACCESSORIES, $this->relationType(self::PHONE_UID, self::FR_CASE_UID));

        $this->json('POST', '/api/admin/product/' . self::PHONE_UID . '/related-products', [
            'items' => [['uid' => self::WATCH_UID, 'relationType' => 'sidekick']],
        ]);
        self::assertResponseStatusCodeSame(400);
    }

    private function relationType(string $fromUid, string $toUid): ?string
    {
        $this->em->clear();
        $products = $this->em->getRepository(Product::class);
        $relation = $this->em->getRepository(RelatedProduct::class)->findOneBy([
            'product' => $products->findOneBy(['uid' => $fromUid]),
            'related' => $products->findOneBy(['uid' => $toUid]),
        ]);

        return $relation?->getRelationType();
    }

    public function testRelationsListsLinksWithTheTypeSeenFromThisProduct(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);
        $this->json('POST', '/api/admin/product/' . self::PHONE_UID . '/related-products', [
            'items' => [
                ['uid' => self::CASE_UID, 'relationType' => RelatedProduct::RELATION_TYPES_ACCESSORIES],
                ['uid' => self::OTHER_CASE_UID, 'relationType' => RelatedProduct::RELATION_TYPE_SIMILAR],
            ],
        ]);

        $phone = $this->json('GET', '/api/admin/product/' . self::PHONE_UID . '/relations');
        self::assertResponseIsSuccessful();
        self::assertFalse($phone['isAutomobile']);
        self::assertSame([], $phone['automobiles']);
        $types = array_column($phone['related'], 'relationType', 'uid');
        ksort($types);
        self::assertSame([
            self::CASE_UID => RelatedProduct::RELATION_TYPES_ACCESSORIES,
            self::OTHER_CASE_UID => RelatedProduct::RELATION_TYPE_SIMILAR,
        ], $types);

        $case = $this->json('GET', '/api/admin/product/' . self::CASE_UID . '/relations');
        self::assertSame(
            [self::PHONE_UID => ProductRelationService::RELATION_MAIN],
            array_column($case['related'], 'relationType', 'uid'),
            'from the case, the phone is its main product',
        );
    }

    public function testRemovingARelationUnlinksBothSidesAndClearsTheCache(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);
        $this->json('POST', '/api/admin/product/' . self::PHONE_UID . '/related-products', [
            'items' => [
                ['uid' => self::CASE_UID, 'relationType' => RelatedProduct::RELATION_TYPES_ACCESSORIES],
                ['uid' => self::OTHER_CASE_UID, 'relationType' => RelatedProduct::RELATION_TYPES_ACCESSORIES],
            ],
        ]);
        $caseRelated = function (): array {
            $case = $this->em->getRepository(Product::class)->findOneBy(['uid' => self::CASE_UID]);

            return static::getContainer()->get(RelatedProductService::class)->getRelatedProducts($case);
        };

        $data = $this->json('DELETE', '/api/admin/product/' . self::PHONE_UID . '/related-products/' . self::CASE_UID, null, function () use ($caseRelated): void {
            self::assertSame([self::PHONE_UID], array_column($caseRelated(), 'uid'), 'primes the case cache');
        });

        self::assertResponseIsSuccessful();
        self::assertSame(2, $data['removed']);
        self::assertSame([self::OTHER_CASE_UID], $this->relatedUids(self::PHONE_UID));
        self::assertSame([], $this->relatedUids(self::CASE_UID));
        $this->em->clear();
        self::assertSame([], $caseRelated(), 'the case no longer lists the phone');

        $this->json('DELETE', '/api/admin/product/' . self::PHONE_UID . '/related-products/' . self::CASE_UID);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCarCompatibilitiesCanBeListedAndRemoved(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);
        $ids = [$this->automobileIds['Mazda6 2014'], $this->automobileIds['Mazda6 2015']];
        $this->json('POST', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities', ['automobileIds' => $ids]);

        $data = $this->json('GET', '/api/admin/product/' . self::MATS_UID . '/relations');
        self::assertTrue($data['isAutomobile']);
        $years = array_column($data['automobiles'], 'year');
        sort($years);
        self::assertSame([2014, 2015], $years);

        $this->json('DELETE', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities/' . $ids[0]);
        self::assertResponseIsSuccessful();
        $after = $this->json('GET', '/api/admin/product/' . self::MATS_UID . '/relations');
        self::assertSame([2015], array_column($after['automobiles'], 'year'));

        $this->json('DELETE', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities/' . $ids[0]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyAdminsCanListOrRemoveRelations(): void
    {
        $this->loginAs(['ROLE_USER']);

        $this->json('GET', '/api/admin/product/' . self::PHONE_UID . '/relations');
        self::assertResponseStatusCodeSame(403);
        $this->json('DELETE', '/api/admin/product/' . self::PHONE_UID . '/related-products/' . self::CASE_UID);
        self::assertResponseStatusCodeSame(403);
        $this->json('DELETE', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities/1');
        self::assertResponseStatusCodeSame(403);
    }

    public function testRejectsAnUnknownRelationTypeOrAnEmptySelection(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $this->json('POST', '/api/admin/product/' . self::CASE_UID . '/related-products', [
            'relatedUids' => [self::PHONE_UID],
            'relationType' => 'best-friends',
        ]);
        self::assertResponseStatusCodeSame(400);

        $this->json('POST', '/api/admin/product/' . self::CASE_UID . '/related-products', ['relatedUids' => []]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->relatedUids(self::CASE_UID));
    }

    public function testAutomobileProductsGetVehicleSuggestionsMatchingModelAndYears(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $related = $this->json('GET', '/api/admin/product/' . self::MATS_UID . '/related-suggestions');
        self::assertTrue($related['isAutomobile']);

        $data = $this->json('GET', '/api/admin/product/' . self::MATS_UID . '/automobile-suggestions');

        self::assertResponseIsSuccessful();
        $suggested = array_map(
            static fn (array $a): string => $a['model'] . ' ' . $a['year'],
            array_values(array_filter($data['automobiles'], static fn (array $a): bool => $a['suggested'])),
        );
        sort($suggested);
        self::assertSame(['Mazda6 2014', 'Mazda6 2015', 'Mazda6 2016'], $suggested, 'Mazda6 2017 is outside 2014-2016, Mazda3 is another model');
        self::assertCount(5, $data['automobiles'], 'every vehicle is listed so the admin can pick any');
        self::assertTrue($data['automobiles'][0]['suggested'], 'suggested vehicles come first');

        $search = $this->json('GET', '/api/admin/product/' . self::MATS_UID . '/automobile-suggestions?q=mazda3');
        self::assertSame(['Mazda3'], array_column($search['automobiles'], 'model'));
    }

    public function testAddingCarCompatibilitiesSkipsUnknownAndExistingVehicles(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);
        $ids = [$this->automobileIds['Mazda6 2014'], $this->automobileIds['Mazda6 2015']];

        $data = $this->json('POST', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities', [
            'automobileIds' => [...$ids, 999999, $ids[0]],
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $data['created']);

        $again = $this->json('POST', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities', [
            'automobileIds' => [$ids[0], $this->automobileIds['Mazda6 2016']],
        ]);
        self::assertSame(1, $again['created']);

        $this->em->clear();
        $mats = $this->em->getRepository(Product::class)->findOneBy(['uid' => self::MATS_UID]);
        self::assertCount(3, $this->em->getRepository(CarCompatibility::class)->findBy(['product' => $mats]));

        $suggestions = $this->json('GET', '/api/admin/product/' . self::MATS_UID . '/automobile-suggestions');
        $linked = array_column(array_filter($suggestions['automobiles'], static fn (array $a): bool => $a['alreadyLinked']), 'year');
        sort($linked);
        self::assertSame([2014, 2015, 2016], $linked);
    }

    public function testOnlyAdminsCanUseTheEndpointsAndUnknownProductsAre404(): void
    {
        $this->json('GET', '/api/admin/product/' . self::CASE_UID . '/related-suggestions');
        self::assertResponseStatusCodeSame(401);

        $this->loginAs(['ROLE_USER']);
        $this->json('POST', '/api/admin/product/' . self::CASE_UID . '/related-products', ['relatedUids' => [self::PHONE_UID]]);
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/api/admin/product/' . self::MATS_UID . '/car-compatibilities', ['automobileIds' => [1]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->relatedUids(self::CASE_UID));
    }

    public function testUnknownProductIs404(): void
    {
        $this->loginAs([User::ROLE_ADMIN]);

        $this->json('GET', '/api/admin/product/P-nope/automobile-suggestions');

        self::assertResponseStatusCodeSame(404);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Automobile;
use App\Entity\CarCompatibility;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * /api/admin/automobiles: list (search, type filter, pages), create, edit and delete the vehicles catalogue.
 */
final class AdminAutomobileControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $tool = new SchemaTool($this->em());
        $tool->dropDatabase();
        $tool->createSchema($this->em()->getMetadataFactory()->getAllMetadata());
    }

    private function user(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('Kofi')->setLastName('Mensah')->setRoles($roles);
        $this->em()->persist($user);

        return $user;
    }

    private function automobile(string $brand, string $model, ?int $year, string $type = 'car', ?string $trim = null): Automobile
    {
        $automobile = (new Automobile())->setAutomobileType($type)->setBrand($brand)->setModel($model)->setYear($year)->setTrim($trim);
        $this->em()->persist($automobile);

        return $automobile;
    }

    /** @return array{0: int, 1: mixed} */
    private function request(User $as, string $method, string $path, ?array $body = null): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], null === $body ? null : json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testListsSearchesFiltersAndPages(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $this->automobile('Toyota', 'Corolla', 2020);
        $this->automobile('Toyota', 'Corolla', 2022);
        $this->automobile('Honda', 'Civic', 2021);
        $this->automobile('Yamaha', 'MT-07', 2023, 'motorcycle');

        [$status, $data] = $this->request($admin, 'GET', '/api/admin/automobiles');
        self::assertSame(200, $status);
        self::assertSame(4, $data['total']);
        self::assertSame(['Honda', 'Toyota', 'Toyota', 'Yamaha'], array_column($data['items'], 'brand'));
        // Newest year first within a model.
        self::assertSame([2022, 2020], [$data['items'][1]['year'], $data['items'][2]['year']]);

        [, $data] = $this->request($admin, 'GET', '/api/admin/automobiles?q=toyota%202022');
        self::assertSame(1, $data['total']);
        self::assertSame(2022, $data['items'][0]['year']);

        [, $data] = $this->request($admin, 'GET', '/api/admin/automobiles?type=motorcycle');
        self::assertSame(['MT-07'], array_column($data['items'], 'model'));

        [, $data] = $this->request($admin, 'GET', '/api/admin/automobiles?page=2&pageSize=3');
        self::assertSame(4, $data['total']);
        self::assertSame(['Yamaha'], array_column($data['items'], 'brand'));
    }

    public function testCreatesAVehicle(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);

        [$status, $data] = $this->request($admin, 'POST', '/api/admin/automobiles', [
            'automobileType' => 'car', 'brand' => ' Toyota ', 'model' => 'RAV4', 'year' => 2021,
            'trim' => 'XLE', 'engineType' => '2.5L', 'transmissionType' => 'Automatic', 'bodyStyle' => '',
        ]);

        self::assertSame(201, $status);
        self::assertSame('Toyota', $data['brand']);
        self::assertSame('2.5L', $data['engineType']);
        self::assertNull($data['bodyStyle']);
        self::assertSame(0, $data['productCount']);
        $this->em()->clear();
        self::assertSame('2.5L', $this->em()->getRepository(Automobile::class)->find($data['id'])?->getEngyneType());
    }

    public function testRefusesInvalidVehicles(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $this->automobile('Toyota', 'Corolla', 2020);

        $cases = [
            [['automobileType' => 'plane', 'brand' => 'A', 'model' => 'B'], 422, 'invalid_automobile_type'],
            [['automobileType' => 'car', 'brand' => '', 'model' => 'B'], 422, 'field_required'],
            [['automobileType' => 'car', 'brand' => 'A', 'model' => 'B', 'year' => 1800], 422, 'invalid_year'],
            [['automobileType' => 'car', 'brand' => 'A', 'model' => str_repeat('x', 256)], 422, 'field_too_long'],
            [['automobileType' => 'car', 'brand' => 'toyota', 'model' => 'COROLLA', 'year' => 2020], 409, 'automobile_already_exists'],
        ];
        foreach ($cases as [$body, $expectedStatus, $error]) {
            [$status, $data] = $this->request($admin, 'POST', '/api/admin/automobiles', $body);
            self::assertSame($expectedStatus, $status, $error);
            self::assertSame($error, $data['error']);
        }
        self::assertCount(1, $this->em()->getRepository(Automobile::class)->findAll());
    }

    public function testUpdatesOnlyTheFieldsSent(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $automobile = $this->automobile('Toyota', 'Corolla', 2020, 'car', 'LE');
        $other = $this->automobile('Toyota', 'Corolla', 2021, 'car', 'LE');
        $this->em()->flush();

        [$status, $data] = $this->request($admin, 'PATCH', '/api/admin/automobiles/' . $automobile->getId(), ['year' => 2019, 'trim' => null]);
        self::assertSame(200, $status);
        self::assertSame(2019, $data['year']);
        self::assertNull($data['trim']);
        self::assertSame('Corolla', $data['model']);

        // Becoming the same vehicle as another one is refused and changes nothing.
        [$status, $data] = $this->request($admin, 'PATCH', '/api/admin/automobiles/' . $other->getId(), ['year' => 2019, 'trim' => null]);
        self::assertSame(409, $status);
        $this->em()->clear();
        self::assertSame(2021, $this->em()->getRepository(Automobile::class)->find($other->getId())?->getYear());

        [$status] = $this->request($admin, 'PATCH', '/api/admin/automobiles/999', ['year' => 2019]);
        self::assertSame(404, $status);
    }

    public function testTheImageIsOptionalAndCanBeChangedOrRemoved(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);

        [$status, $data] = $this->request($admin, 'POST', '/api/admin/automobiles', ['automobileType' => 'car', 'brand' => 'Kia', 'model' => 'Rio']);
        self::assertSame(201, $status);
        self::assertNull($data['imageUrl']);
        $id = $data['id'];

        $url = 'https://storage.googleapis.com/bucket/kia-rio.webp';
        [$status, $data] = $this->request($admin, 'PATCH', '/api/admin/automobiles/' . $id, ['imageUrl' => $url]);
        self::assertSame(200, $status);
        self::assertSame($url, $data['imageUrl']);

        foreach (['not a url', 'javascript:alert(1)', 'ftp://host/file.png', 42] as $bad) {
            [$status, $data] = $this->request($admin, 'PATCH', '/api/admin/automobiles/' . $id, ['imageUrl' => $bad]);
            self::assertSame(422, $status);
            self::assertSame('invalid_image_url', $data['error']);
        }

        // Editing other fields keeps the picture; "" removes it.
        [, $data] = $this->request($admin, 'PATCH', '/api/admin/automobiles/' . $id, ['year' => 2018]);
        self::assertSame($url, $data['imageUrl']);
        [, $data] = $this->request($admin, 'PATCH', '/api/admin/automobiles/' . $id, ['imageUrl' => '']);
        self::assertNull($data['imageUrl']);
    }

    public function testOnlyAdminsCanUploadAnImage(): void
    {
        $customer = $this->user('client@test.com', ['ROLE_USER']);
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);

        self::assertSame(403, $this->request($customer, 'POST', '/api/admin/automobile/upload-image')[0]);
        // No file sent.
        self::assertSame(400, $this->request($admin, 'POST', '/api/admin/automobile/upload-image')[0]);
    }

    public function testDeletingUnlinksTheProducts(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $automobile = $this->automobile('Toyota', 'Corolla', 2020);
        $category = (new Category())->setTitle('Automobile');
        $this->em()->persist($category);
        $product = (new Product())->setUid('P-1')->setTitle('Brake pads')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
            ->setCategory($category)->setSlug('brake-pads');
        $this->em()->persist($product);
        $link = (new CarCompatibility())->setProduct($product)->setAutomobile($automobile);
        $product->addCarCompatibility($link);
        $this->em()->persist($link);
        $this->em()->flush();
        $id = $automobile->getId();

        [, $data] = $this->request($admin, 'GET', '/api/admin/automobiles/' . $id);
        self::assertSame(1, $data['productCount']);

        [$status, $data] = $this->request($admin, 'DELETE', '/api/admin/automobiles/' . $id);
        self::assertSame(200, $status);
        self::assertSame(1, $data['unlinkedProducts']);
        $this->em()->clear();
        self::assertNull($this->em()->getRepository(Automobile::class)->find($id));
        self::assertCount(0, $this->em()->getRepository(CarCompatibility::class)->findAll());
        self::assertNotNull($this->em()->getRepository(Product::class)->findOneBy(['uid' => 'P-1']));
    }

    public function testOnlyAdmins(): void
    {
        $customer = $this->user('client@test.com', ['ROLE_USER']);

        [$status] = $this->request($customer, 'GET', '/api/admin/automobiles');
        self::assertSame(403, $status);
        [$status] = $this->request($customer, 'POST', '/api/admin/automobiles', ['automobileType' => 'car', 'brand' => 'A', 'model' => 'B']);
        self::assertSame(403, $status);
    }
}

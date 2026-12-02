<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Subcategory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The admin sets a subcategory's default keywords through the API Platform write operations.
 */
final class SubcategoryKeywordsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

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
        $this->client->loginUser($user, 'api');
    }

    private function subcategory(): Subcategory
    {
        $category = (new Category())->setTitle('Informatique');
        $this->em->persist($category);
        $subcategory = (new Subcategory())->setTitle('Computer or Workstation')->setCategory($category)->setMarkup(40);
        $this->em->persist($subcategory);
        $this->em->flush();

        return $subcategory;
    }

    private function patch(int $id, array $body): void
    {
        $this->client->request('PATCH', '/api/subcategories/' . $id, [], [], [
            'CONTENT_TYPE' => 'application/merge-patch+json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ], (string) json_encode($body));
    }

    public function testAdminSetsTheDefaultKeywords(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $id = (int) $this->subcategory()->getId();

        $this->patch($id, ['keywords' => ['Mini PC', 'Gaming PC', ' Server ', 'Office PC', 'All in one PC', 'mini pc', '']]);

        self::assertResponseIsSuccessful();
        $this->em->clear();
        self::assertSame(
            ['Mini PC', 'Gaming PC', 'Server', 'Office PC', 'All in one PC'],
            $this->em->find(Subcategory::class, $id)?->getKeywords(),
        );
    }

    public function testCustomerCannotChangeThem(): void
    {
        $this->loginAs(['ROLE_USER']);
        $id = (int) $this->subcategory()->getId();

        $this->patch($id, ['keywords' => ['Hacked']]);

        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertSame([], $this->em->find(Subcategory::class, $id)?->getKeywords());
    }
}

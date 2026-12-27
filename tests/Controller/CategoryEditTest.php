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
 * The manager edits a category's text and icon, and creates subcategories without a markup.
 */
final class CategoryEditTest extends WebTestCase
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

    private function category(): Category
    {
        $category = (new Category())->setTitle('Men Fashion')->setIcon('checkroom')->setDescription('Old text');
        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }

    private function send(string $method, string $uri, array $body, string $contentType): void
    {
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => 'application/ld+json',
        ], (string) json_encode($body));
    }

    public function testAdminEditsTheTitleDescriptionAndIcon(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $id = (int) $this->category()->getId();

        $this->send('PATCH', '/api/categories/' . $id, [
            'title' => 'Men\'s Fashion',
            'description' => 'Clothing, shoes and accessories for men',
            'icon' => 'apparel',
        ], 'application/merge-patch+json');

        self::assertResponseIsSuccessful();
        $this->em->clear();
        $category = $this->em->find(Category::class, $id);
        self::assertSame('Men\'s Fashion', $category?->getTitle());
        self::assertSame('Clothing, shoes and accessories for men', $category?->getDescription());
        self::assertSame('apparel', $category?->getIcon());
    }

    public function testCustomerCannotEditACategory(): void
    {
        $this->loginAs(['ROLE_USER']);
        $id = (int) $this->category()->getId();

        $this->send('PATCH', '/api/categories/' . $id, ['title' => 'Hacked'], 'application/merge-patch+json');

        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertSame('Men Fashion', $this->em->find(Category::class, $id)?->getTitle());
    }

    public function testSubcategoryIsCreatedWithoutAMarkup(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $id = (int) $this->category()->getId();

        $this->send('POST', '/api/subcategories', [
            'title' => 'Shirts',
            'description' => 'Shirts for men',
            'category' => '/api/categories/' . $id,
            'keywords' => ['Shirt'],
        ], 'application/ld+json');

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        $subcategory = $this->em->getRepository(Subcategory::class)->findOneBy(['title' => 'Shirts']);
        self::assertSame(0, $subcategory?->getMarkup());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Wishlist;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * WishlistRepository::findStaleSince feeds the wishlist reminder marketing email
 * (app:marketing:wishlist-reminder): wishlist rows old enough whose product is still available.
 */
final class WishlistRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Category $category;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->persist($this->category = (new Category())->setTitle('Informatique'));
        $this->em->flush();
    }

    private function user(string $email): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('not-used')
            ->setFirstName('Test')
            ->setLastName('User');
        $this->em->persist($user);

        return $user;
    }

    private function product(string $uid, bool $isAvailable): Product
    {
        $product = (new Product())
            ->setUid($uid)
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('Brand')
            ->setUsdPrice(10.0)
            ->setFullPrice(12.0)
            ->setIsAvailable($isAvailable)
            ->setProductCondition('new')
            ->setSlug('product-' . $uid)
            ->setCategory($this->category);
        $this->em->persist($product);

        return $product;
    }

    private function wishlist(User $user, string $productUid, bool $isAvailable, DateTime $createdAt): Wishlist
    {
        $product = $this->product($productUid, $isAvailable);

        $wishlist = (new Wishlist())
            ->setUser($user)
            ->setProduct($product)
            ->setPriceAtAdd(10.0)
            ->setCreatedAt($createdAt);
        $this->em->persist($wishlist);

        return $wishlist;
    }

    public function testFindStaleSinceExcludesRecentAndUnavailable(): void
    {
        $u1 = $this->user('stale@example.test');
        $u2 = $this->user('recent@example.test');
        $u3 = $this->user('unavailable@example.test');

        // Old enough, product available -> included.
        $this->wishlist($u1, 'stale', true, new DateTime('-10 days'));

        // Too recent -> excluded.
        $this->wishlist($u2, 'recent', true, new DateTime('-1 day'));

        // Old enough, but product no longer available -> excluded.
        $this->wishlist($u3, 'unavailable', false, new DateTime('-10 days'));

        $this->em->flush();

        $repo = $this->em->getRepository(Wishlist::class);
        $results = $repo->findStaleSince(new DateTimeImmutable('-7 days'));

        self::assertSame(['stale'], array_map(static fn (Wishlist $w) => $w->getProduct()->getUid(), $results));
    }
}

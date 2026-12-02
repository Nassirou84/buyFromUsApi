<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Product;
use App\Repository\RelatedProductRepository;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

class RelatedProductService
{
  private const CACHE_TTL = 604800; // 1 week

  public function __construct(
    private readonly RelatedProductRepository $relatedProductRepository,
    private readonly TagAwareCacheInterface $relatedProductsCache,
  ) {
  }

  /**
   * Related items of a product, cached for a week in the "related_products.cache" pool.
   *
   * @return list<array{id: ?int, title: ?string, slug: ?string, uid: ?string, coverImage: ?string, actualPrice: ?float, relationType: ?string}>
   */
  public function getRelatedProducts(Product $product): array
  {
    $key = 'related_products_' . $product->getId();

    return $this->relatedProductsCache->get($key, function (ItemInterface $item) use ($product): array {
      $item->expiresAfter(self::CACHE_TTL);
      $item->tag([self::productTag($product)]);

      $items = [];
      foreach ($this->relatedProductRepository->findForProductWithPhotos($product) as $relatedProduct) {
        $related = $relatedProduct->getRelated();
        if (null === $related) {
          continue;
        }

        $items[] = [
          'id' => $related->getId(),
          'title' => $related->getTitle(),
          'slug' => $related->getSlug(),
          'uid' => $related->getUid(),
          'coverImage' => $related->getCoverImage(),
          'actualPrice' => $related->getActualPrice(),
          'relationType' => $relatedProduct->getRelationType(),
        ];
      }

      return $items;
    });
  }

  /**
   * Drops the cached related items of a product, e.g. after adding or removing a relation.
   */
  public function invalidate(Product $product): void
  {
    $this->relatedProductsCache->invalidateTags([self::productTag($product)]);
  }

  private static function productTag(Product $product): string
  {
    return 'related_products_' . $product->getId();
  }
}
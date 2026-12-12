<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Doctrine\Orm\State\CollectionProvider;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Service\ProductViewService;
use Symfony\Component\HttpFoundation\RequestStack;

use function is_string;

/**
 * Decorates the default ORM collection provider for GET /products/get-one-product (the storefront's
 * fetch-by-slug lookup): runs the normal filtered/paginated query unchanged, then, only when the
 * caller marks it with `view=1`, records a view in Redis for the requested slug. The same endpoint
 * is also used to refresh live pricing on the cart/wishlist, which must not count as a view, so the
 * product detail page is the only caller that sends that flag (see getProductBySlug in the storefront).
 */
final class ProductBySlugProvider implements ProviderInterface
{
    public function __construct(
        private CollectionProvider $collectionProvider,
        private ProductViewService $productViewService,
        private RequestStack $requestStack,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        $result = $this->collectionProvider->provide($operation, $uriVariables, $context);

        $request = $this->requestStack->getCurrentRequest();
        $slug = $request?->query->get('slug');
        if (is_string($slug) && '' !== $slug && $request->query->getBoolean('view')) {
            $this->productViewService->recordView($slug);
        }

        return $result;
    }
}

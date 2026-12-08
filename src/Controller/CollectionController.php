<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ProductCollection;
use App\Repository\ProductCollectionRepository;
use App\Service\ProductCollectionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_map;
use function is_numeric;
use function max;
use function min;

/**
 * Public (no login needed): the active collections, for the storefront and the app, and their click counter. A
 * collection is found by its slug or its id. Its products beyond the embedded ones come from the search
 * (GET /api/search/products?collection={slug or id}).
 *
 * A collection => {"id", "slug", "type": "standard"|"gift", "title", "description", "imageUrl", "color",
 * "productCount", "displayOnHomePage"}, plus "products" (product cards, as the search returns them) where said.
 */
final class CollectionController extends AbstractController
{
    private const CACHE_SECONDS = 60;

    public function __construct(
        private readonly ProductCollectionRepository $repository,
        private readonly ProductCollectionService $collectionService,
    ) {
    }

    /** The active standard collections with products, newest first => {"member": [collection]} (gift ones: /gifts). */
    #[Route('/api/collections', name: 'app_collections_active', methods: ['GET'])]
    public function active(): JsonResponse
    {
        return $this->cached(['member' => $this->views($this->repository->findActiveWithProducts())]);
    }

    /**
     * The app's Discover > Gifts section: the active gift collections, newest first, each with its first available
     * products embedded => {"member": [collection + "products"]}.
     * ?products=12 how many products per collection (0 to 48, default 12).
     */
    #[Route('/api/collections/gifts', name: 'app_collections_gifts', methods: ['GET'])]
    public function gifts(Request $request): JsonResponse
    {
        $limit = $this->productLimit($request);
        $member = [];
        foreach ($this->repository->findActiveWithProducts(ProductCollection::TYPE_GIFT) as $collection) {
            $view = $this->collectionService->publicView($collection, $limit);
            // Every product delisted: nothing to show in the section.
            if (0 === $limit || [] !== $view['products']) {
                $member[] = $view;
            }
        }

        return $this->cached(['member' => $member]);
    }

    /** The active collections chosen for the homepage (displayOnHomePage), newest first => {"member": [collection]}. */
    #[Route('/api/collections/homepage', name: 'app_collections_homepage', methods: ['GET'])]
    public function homepage(): JsonResponse
    {
        return $this->cached(['member' => $this->views($this->repository->findForHomePage())]);
    }

    /**
     * The storefront reports a click on a collection (card or banner opened), by its slug or id. Counted once per
     * visitor per 30 min; always 204 for an active collection, counted or not. 404 unless the collection is active.
     */
    #[Route('/api/collections/{slugOrId}/click', name: 'app_collection_click', methods: ['POST'], requirements: ['slugOrId' => '[a-z0-9-]+'])]
    public function click(string $slugOrId, Request $request): Response
    {
        $collection = $this->repository->findOneBySlugOrId($slugOrId);
        if (!$collection instanceof ProductCollection || !$collection->isActive()) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $this->collectionService->recordClick($collection, $request->getClientIp());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * One collection by its slug (or its id), with its first available products embedded => collection + "products".
     * ?products=12 how many products (0 to 48, default 12). 404 unless the collection is active.
     */
    #[Route('/api/collections/{slugOrId}', name: 'app_collection_show', methods: ['GET'], requirements: ['slugOrId' => '[a-z0-9-]+'])]
    public function show(string $slugOrId, Request $request): JsonResponse
    {
        $collection = $this->repository->findOneBySlugOrId($slugOrId);
        if (!$collection instanceof ProductCollection || !$collection->isActive()) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->cached($this->collectionService->publicView($collection, $this->productLimit($request)));
    }

    /**
     * @param list<ProductCollection> $collections
     *
     * @return list<array<string, mixed>>
     */
    private function views(array $collections): array
    {
        return array_map(fn (ProductCollection $c): array => $this->collectionService->publicView($c), $collections);
    }

    private function productLimit(Request $request): int
    {
        $value = $request->query->get('products');

        return is_numeric($value)
            ? min(ProductCollectionService::MAX_EMBEDDED_PRODUCTS, max(0, (int) $value))
            : ProductCollectionService::DEFAULT_EMBEDDED_PRODUCTS;
    }

    /** @param array<string, mixed> $data */
    private function cached(array $data): JsonResponse
    {
        $response = new JsonResponse($data);
        $response->setPublic();
        $response->setMaxAge(self::CACHE_SECONDS);

        return $response;
    }
}

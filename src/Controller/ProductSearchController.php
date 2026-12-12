<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ProductCollection;
use App\Entity\ProductCollectionItem;
use App\Exception\ElasticsearchException;
use App\Repository\ProductCollectionRepository;
use App\Service\ProductSearchCriteria;
use App\Service\ProductSearchService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProductSearchController extends AbstractController
{
    /**
     * Public (no login needed): storefront product search on Elasticsearch. Available products only.
     *
     * GET ?q=mini pc&category=&subcategory=&brand[]=&size[]=&productCondition=&minPrice=&maxPrice=&sellerChoice=true
     *     &collection={slug or id}&primeDelivery=true&newArrivals=true&acceptReturn=true&extendedWarranty=true&order=relevance|newest|price_asc|price_desc&page=1
     *     &itemsPerPage=12 (max 48)
     * => {"query": "mini pc", "order": "relevance", "page": 1, "itemsPerPage": 12, "totalItems": 3,
     *     "member": [{"@id": "/api/products/5", "uid": ..., "slug", "title", "coverImage", "actualPrice", "lastPrice", ...}],
     *     "filters": [
     *         {"name": "brand", "type": "term", "multiple": true, "values": [{"value": "Lenovo", "count": 2, "selected": false}]},
     *         {"name": "price", "type": "range", "min": 85000, "max": 240000, "selected": {"min": null, "max": null}},
     *         {"name": "primeDelivery", "type": "boolean", "count": 1, "selected": false}, ...],
     *     "keywords": ["mini pc lenovo", "ordinateur de bureau", ...]}
     *
     * filters: what can still narrow these results, each value counted under the other active filters; a filter's
     * name is its query parameter (name[] when multiple, minPrice/maxPrice for price). keywords: product keywords of
     * the results, those containing a searched word first.
     * category / subcategory / brand / size are matched exactly, case and accents ignored; prices are in the
     * storefront currency.
     * The default order is relevance with a text query, newest without. 503 {"error": "search_unavailable"} when
     * Elasticsearch is off or down: the storefront then falls back to GET /api/products.
     */
    #[Route('/api/search/products', name: 'app_product_search', methods: ['GET'])]
    public function __invoke(Request $request, ProductSearchService $search, ProductCollectionRepository $collections, LoggerInterface $logger): JsonResponse
    {
        if (!$search->isEnabled()) {
            return $this->json(['error' => 'search_unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $criteria = ProductSearchCriteria::fromQuery($request->query->all());
        // A collection page: its products only, none when the collection is unknown or inactive.
        if (null !== $criteria->collection) {
            $collection = $collections->findOneBySlugOrId($criteria->collection);
            $criteria = $criteria->withProductIds(
                $collection instanceof ProductCollection && $collection->isActive()
                    ? array_values(array_filter(array_map(
                        static fn (ProductCollectionItem $item): ?int => $item->getProduct()->getId(),
                        $collection->getItems()->toArray(),
                    )))
                    : [],
            );
        }
        try {
            $result = $search->search($criteria);
        } catch (ElasticsearchException $e) {
            $logger->error('Product search failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->json(['error' => 'search_unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $response = $this->json([
            'query' => $criteria->query,
            'order' => $criteria->order,
            'page' => $criteria->page,
            'itemsPerPage' => $criteria->itemsPerPage,
            'totalItems' => $result['totalItems'],
            'member' => $result['member'],
            'filters' => $result['filters'],
            'keywords' => $result['keywords'],
        ]);
        $response->setPublic();
        $response->setMaxAge(60);

        return $response;
    }
}

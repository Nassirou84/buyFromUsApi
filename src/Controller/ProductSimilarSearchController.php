<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\ElasticsearchException;
use App\Repository\ProductRepository;
use App\Service\ProductSearchCriteria;
use App\Service\ProductSearchService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProductSimilarSearchController extends AbstractController
{
    /**
     * Public (no login needed): the product page's recommendations, from Elasticsearch. Available products sharing
     * keywords with product {id} (itself left out), the most keywords in common first.
     *
     * GET /api/search/products/5/similar?page=1&itemsPerPage=12 (max 48)
     * => {"page": 1, "itemsPerPage": 12, "totalItems": 31,
     *     "member": [{"@id": "/api/products/9", "uid": ..., "slug", "title", "coverImage", "actualPrice", "lastPrice", ...}]}
     *
     * A product without keywords gets no recommendations (totalItems 0). 404 {"error": "product_not_found"} for an
     * unknown product; 503 {"error": "search_unavailable"} when Elasticsearch is off or down: the storefront then
     * shows products of the same category from GET /api/products.
     */
    #[Route('/api/search/products/{id}/similar', name: 'app_product_similar_search', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(int $id, Request $request, ProductRepository $products, ProductSearchService $search, LoggerInterface $logger): JsonResponse
    {
        if (!$search->isEnabled()) {
            return $this->json(['error' => 'search_unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $product = $products->find($id);
        if (null === $product) {
            return $this->json(['error' => 'product_not_found'], Response::HTTP_NOT_FOUND);
        }

        // Same paging rules as the search.
        $criteria = ProductSearchCriteria::fromQuery(['page' => $request->query->get('page'), 'itemsPerPage' => $request->query->get('itemsPerPage')]);
        try {
            $result = $search->similar($id, $product->getKeywords(), $criteria->page, $criteria->itemsPerPage);
        } catch (ElasticsearchException $e) {
            $logger->error('Similar products search failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->json(['error' => 'search_unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $response = $this->json([
            'page' => $criteria->page,
            'itemsPerPage' => $criteria->itemsPerPage,
            'totalItems' => $result['totalItems'],
            'member' => $result['member'],
        ]);
        $response->setPublic();
        $response->setMaxAge(60);

        return $response;
    }
}

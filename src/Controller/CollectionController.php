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

/**
 * Public (no login needed): the active collections, for the storefront, and their click counter. Their products come
 * from the search (GET /api/search/products?collection={id}).
 */
final class CollectionController extends AbstractController
{
    private const CACHE_SECONDS = 60;

    /** Active collections with products, newest first => {"member": [{"id", "title", "description", "imageUrl", "color", "productCount"}]} */
    #[Route('/api/collections', name: 'app_collections_active', methods: ['GET'])]
    public function active(ProductCollectionRepository $repository): JsonResponse
    {
        return $this->cached(['member' => array_map(self::summary(...), $repository->findActiveWithProducts())]);
    }

    /** The active collections chosen for the homepage (displayOnHomePage), newest first; same shape as GET /api/collections. */
    #[Route('/api/collections/homepage', name: 'app_collections_homepage', methods: ['GET'])]
    public function homepage(ProductCollectionRepository $repository): JsonResponse
    {
        return $this->cached(['member' => array_map(self::summary(...), $repository->findForHomePage())]);
    }

    /**
     * The storefront reports a click on a collection (card or banner opened). Counted once per visitor per 30 min;
     * always 204 for an active collection, counted or not. 404 unless the collection is active.
     */
    #[Route('/api/collections/{id}/click', name: 'app_collection_click', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function click(int $id, Request $request, ProductCollectionRepository $repository, ProductCollectionService $collectionService): Response
    {
        $collection = $repository->find($id);
        if (!$collection instanceof ProductCollection || !$collection->isActive()) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $collectionService->recordClick($collection, $request->getClientIp());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** 404 unless the collection is active. */
    #[Route('/api/collections/{id}', name: 'app_collection_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, ProductCollectionRepository $repository): JsonResponse
    {
        $collection = $repository->find($id);
        if (!$collection instanceof ProductCollection || !$collection->isActive()) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->cached(self::summary($collection));
    }

    /** @return array<string, mixed> */
    private static function summary(ProductCollection $collection): array
    {
        return [
            'id' => $collection->getId(),
            'title' => $collection->getTitle(),
            'description' => $collection->getDescription(),
            'imageUrl' => $collection->getImageUrl(),
            'color' => $collection->getColor(),
            'productCount' => $collection->getProductCount(),
            'displayOnHomePage' => $collection->isDisplayOnHomePage(),
        ];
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

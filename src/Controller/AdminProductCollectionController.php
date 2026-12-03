<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ProductCollection;
use App\Repository\ProductCollectionRepository;
use App\Repository\ProductRepository;
use App\Service\ProductCollectionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function is_array;
use function is_numeric;

/**
 * Admin only: the products of a collection, added and removed one at a time. The collection itself (title,
 * description, image, color, active) is managed through the API Platform /api/admin/collections endpoints.
 */
#[Route('api/admin/collections/{id}/products', requirements: ['id' => '\d+'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminProductCollectionController extends AbstractController
{
    public function __construct(
        private readonly ProductCollectionRepository $collectionRepository,
        private readonly ProductRepository $productRepository,
        private readonly ProductCollectionService $collectionService,
    ) {
    }

    /** => {"products": [{"id", "uid", "title", "coverImage", "actualPrice", "category", "subcategory", "position", ...}]} */
    #[Route('', name: 'app_admin_collection_products', methods: ['GET'])]
    public function list(int $id): JsonResponse
    {
        $collection = $this->collectionRepository->find($id);
        if (!$collection instanceof ProductCollection) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['products' => $this->collectionService->listProducts($collection)]);
    }

    /** {"productId": 12} => 201 with the updated list; 409 product_already_in_collection. */
    #[Route('', name: 'app_admin_collection_products_add', methods: ['POST'])]
    public function add(int $id, Request $request): JsonResponse
    {
        $collection = $this->collectionRepository->find($id);
        if (!$collection instanceof ProductCollection) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $body = json_decode($request->getContent(), true);
        $productId = is_array($body) && is_numeric($body['productId'] ?? null) ? (int) $body['productId'] : null;
        if (null === $productId) {
            return new JsonResponse(['error' => 'product_id_required'], JsonResponse::HTTP_BAD_REQUEST);
        }
        $product = $this->productRepository->find($productId);
        if (null === $product) {
            return new JsonResponse(['error' => 'product_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        if (!$this->collectionService->addProduct($collection, $product)) {
            return new JsonResponse(['error' => 'product_already_in_collection'], JsonResponse::HTTP_CONFLICT);
        }

        return new JsonResponse(['products' => $this->collectionService->listProducts($collection)], JsonResponse::HTTP_CREATED);
    }

    /** => 200 with the updated list; 404 when the product is not in the collection. */
    #[Route('/{productId}', name: 'app_admin_collection_products_remove', methods: ['DELETE'], requirements: ['productId' => '\d+'])]
    public function remove(int $id, int $productId): JsonResponse
    {
        $collection = $this->collectionRepository->find($id);
        if (!$collection instanceof ProductCollection) {
            return new JsonResponse(['error' => 'collection_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $product = $this->productRepository->find($productId);
        if (null === $product || !$this->collectionService->removeProduct($collection, $product)) {
            return new JsonResponse(['error' => 'product_not_in_collection'], JsonResponse::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['products' => $this->collectionService->listProducts($collection)]);
    }
}

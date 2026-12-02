<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Product;
use App\Entity\RelatedProduct;
use App\Entity\User;
use App\Repository\ProductRepository;
use App\Service\ProductRelationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Related products and compatible vehicles of a product: suggested and created in the follow-up of
 * the admin "add product" flow, and listed / added / removed from the catalog's relation manager.
 * Automobile-category products use compatible vehicles instead of related products.
 */
#[Route('api/admin/product/{uid}')]
final class AdminProductRelationController extends AbstractController
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ProductRelationService $relationService,
    ) {
    }

    /** The product's current related products and compatible vehicles. */
    #[Route('/relations', name: 'app_admin_product_relations', methods: ['GET'])]
    public function relations(string $uid): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        return new JsonResponse([
            'product' => $this->summary($product),
            'isAutomobile' => $this->relationService->isAutomobile($product),
            'related' => $this->relationService->listRelatedProducts($product),
            'automobiles' => $this->relationService->listCarCompatibilities($product),
        ]);
    }

    /** Unlinks the two products, in both directions. */
    #[Route('/related-products/{relatedUid}', name: 'app_admin_product_related_remove', methods: ['DELETE'])]
    public function removeRelatedProduct(string $uid, string $relatedUid): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        $removed = $this->relationService->removeRelatedProduct($product, $relatedUid);
        if (0 === $removed) {
            return new JsonResponse(['error' => 'relation_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['removed' => $removed]);
    }

    #[Route('/car-compatibilities/{automobileId}', name: 'app_admin_product_car_compatibility_remove', methods: ['DELETE'], requirements: ['automobileId' => '\d+'])]
    public function removeCarCompatibility(string $uid, int $automobileId): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        if (!$this->relationService->removeCarCompatibility($product, $automobileId)) {
            return new JsonResponse(['error' => 'compatibility_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['removed' => 1]);
    }

    /** Products whose titles match this one (or ?q=), plus whether to use the vehicle flow instead. */
    #[Route('/related-suggestions', name: 'app_admin_product_related_suggestions', methods: ['GET'])]
    public function relatedSuggestions(string $uid, Request $request): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        return new JsonResponse([
            'product' => $this->summary($product),
            'isAutomobile' => $this->relationService->isAutomobile($product),
            'suggestions' => $this->relationService->suggestProducts($product, $request->query->getString('q') ?: null),
        ]);
    }

    #[Route('/related-products', name: 'app_admin_product_related_add', methods: ['POST'])]
    public function addRelatedProducts(string $uid, Request $request): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        $types = $this->relationTypesByUid($this->body($request));
        if (null === $types) {
            return new JsonResponse(['error' => 'invalid_relation_type'], JsonResponse::HTTP_BAD_REQUEST);
        }
        if ([] === $types) {
            return new JsonResponse(['error' => 'related_uids_required'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $created = $this->relationService->addRelatedProducts($product, $types);

        return new JsonResponse(['created' => $created], JsonResponse::HTTP_CREATED);
    }

    /** All vehicles, those matching the product title flagged "suggested" and listed first. */
    #[Route('/automobile-suggestions', name: 'app_admin_product_automobile_suggestions', methods: ['GET'])]
    public function automobileSuggestions(string $uid, Request $request): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        return new JsonResponse([
            'product' => $this->summary($product),
            'automobiles' => $this->relationService->suggestAutomobiles($product, $request->query->getString('q') ?: null),
        ]);
    }

    #[Route('/car-compatibilities', name: 'app_admin_product_car_compatibilities_add', methods: ['POST'])]
    public function addCarCompatibilities(string $uid, Request $request): JsonResponse
    {
        [$product, $error] = $this->resolve($uid);
        if (null === $product) {
            return $error;
        }

        $ids = $this->body($request)['automobileIds'] ?? null;
        if (!is_array($ids) || [] === $ids) {
            return new JsonResponse(['error' => 'automobile_ids_required'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $created = $this->relationService->addCarCompatibilities($product, array_values($ids));

        return new JsonResponse(['created' => $created], JsonResponse::HTTP_CREATED);
    }

    /**
     * The product for an admin request, or the error response to return.
     *
     * @return array{0: Product, 1: null}|array{0: null, 1: JsonResponse}
     */
    private function resolve(string $uid): array
    {
        $user = $this->getUser();
        if (!$user) {
            return [null, new JsonResponse(['error' => 'Unauthorized'], JsonResponse::HTTP_UNAUTHORIZED)];
        }
        if (!in_array(User::ROLE_ADMIN, $user->getRoles(), true)) {
            return [null, new JsonResponse(['error' => 'Forbidden'], JsonResponse::HTTP_FORBIDDEN)];
        }

        $product = $this->productRepository->findOneBy(['uid' => $uid]);
        if (null === $product) {
            return [null, new JsonResponse(['error' => 'Product not found'], JsonResponse::HTTP_NOT_FOUND)];
        }

        return [$product, null];
    }

    /**
     * The requested links as uid => relation type, from {"items": [{"uid", "relationType"}]} or the
     * shorter {"relatedUids": [...], "relationType": "..."}; null when a relation type is unknown.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, string>|null
     */
    private function relationTypesByUid(array $body): ?array
    {
        $items = $body['items'] ?? null;
        if (!is_array($items)) {
            $uids = is_array($body['relatedUids'] ?? null) ? $body['relatedUids'] : [];
            $type = $body['relationType'] ?? RelatedProduct::RELATION_TYPE_COMPLEMENTARY;
            $items = array_map(static fn (mixed $uid): array => ['uid' => $uid, 'relationType' => $type], $uids);
        }

        $types = [];
        foreach ($items as $item) {
            $uid = is_array($item) ? ($item['uid'] ?? null) : null;
            if (!is_string($uid) || '' === $uid) {
                continue;
            }
            $type = $item['relationType'] ?? RelatedProduct::RELATION_TYPE_COMPLEMENTARY;
            if (!is_string($type) || !in_array($type, ProductRelationService::REQUEST_RELATION_TYPES, true)) {
                return null;
            }
            // The first occurrence of a uid wins.
            $types[$uid] ??= $type;
        }

        return $types;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{uid: ?string, title: ?string, category: ?string} */
    private function summary(Product $product): array
    {
        return [
            'uid' => $product->getUid(),
            'title' => $product->getTitle(),
            'category' => $product->getCategory()?->getTitle(),
        ];
    }
}

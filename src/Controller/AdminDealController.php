<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\DealCampaign;
use App\Exception\DealException;
use App\Repository\DealCampaignRepository;
use App\Repository\ProductRepository;
use App\Service\DealService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function is_array;
use function is_numeric;

/**
 * Admin only: the products of a deal campaign, added one at a time with their percentage and optional quantity
 * limit. The campaign itself (title, dates, image, color, active) goes through /api/admin/deals.
 *
 * Errors: {"error": code, ...context}, e.g. 422 deal_below_cost {"maxDiscountWithoutLoss": 12} (send allowLoss: true
 * to confirm), 409 product_in_another_deal {"campaign": {"id", "title"}}, 409 product_already_in_deal,
 * 422 invalid_discount_percent {"min": 1, "max": 90}, 422 invalid_quantity_limit {"min"}.
 */
#[Route('api/admin/deals/{id}/products', requirements: ['id' => '\d+'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminDealController extends AbstractController
{
    public function __construct(
        private readonly DealCampaignRepository $campaignRepository,
        private readonly ProductRepository $productRepository,
        private readonly DealService $dealService,
    ) {
    }

    /** => {"products": [{"id", "title", "actualPrice", "dealPrice", "discountPercent", "quantityLimit", "soldQuantity", ...}]} */
    #[Route('', name: 'app_admin_deal_products', methods: ['GET'])]
    public function list(int $id): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (!$campaign instanceof DealCampaign) {
            return new JsonResponse(['error' => 'deal_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->products($campaign);
    }

    /** {"productId": 12, "discountPercent": 20, "quantityLimit": 50|null, "allowLoss": false} => 201 with the list */
    #[Route('', name: 'app_admin_deal_products_add', methods: ['POST'])]
    public function add(int $id, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (!$campaign instanceof DealCampaign) {
            return new JsonResponse(['error' => 'deal_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $body = $this->body($request);
        $product = is_numeric($body['productId'] ?? null) ? $this->productRepository->find((int) $body['productId']) : null;
        if (null === $product) {
            return new JsonResponse(['error' => is_numeric($body['productId'] ?? null) ? 'product_not_found' : 'product_id_required'], is_numeric($body['productId'] ?? null) ? 404 : 400);
        }

        try {
            $this->dealService->addProduct($campaign, $product, $body);
        } catch (DealException $e) {
            return $this->error($e);
        }

        return $this->products($campaign, JsonResponse::HTTP_CREATED);
    }

    /** {"discountPercent"?, "quantityLimit"?, "allowLoss"?} => the list */
    #[Route('/{productId}', name: 'app_admin_deal_products_update', methods: ['PATCH'], requirements: ['productId' => '\d+'])]
    public function update(int $id, int $productId, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (!$campaign instanceof DealCampaign) {
            return new JsonResponse(['error' => 'deal_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $item = $this->dealService->findItem($campaign, $productId);
        if (null === $item) {
            return new JsonResponse(['error' => 'product_not_in_deal'], JsonResponse::HTTP_NOT_FOUND);
        }

        try {
            $this->dealService->updateProduct($item, $this->body($request));
        } catch (DealException $e) {
            return $this->error($e);
        }

        return $this->products($campaign);
    }

    #[Route('/{productId}', name: 'app_admin_deal_products_remove', methods: ['DELETE'], requirements: ['productId' => '\d+'])]
    public function remove(int $id, int $productId): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (!$campaign instanceof DealCampaign) {
            return new JsonResponse(['error' => 'deal_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $item = $this->dealService->findItem($campaign, $productId);
        if (null === $item) {
            return new JsonResponse(['error' => 'product_not_in_deal'], JsonResponse::HTTP_NOT_FOUND);
        }
        $this->dealService->removeProduct($item);

        return $this->products($campaign);
    }

    private function products(DealCampaign $campaign, int $status = JsonResponse::HTTP_OK): JsonResponse
    {
        return new JsonResponse(['products' => $this->dealService->listProducts($campaign)], $status);
    }

    private function error(DealException $e): JsonResponse
    {
        return new JsonResponse(['error' => $e->error] + $e->context, $e->status);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true);

        return is_array($body) ? $body : [];
    }
}

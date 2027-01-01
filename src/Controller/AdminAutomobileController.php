<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Automobile;
use App\Repository\AutomobileRepository;
use App\Service\AutomobileService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function is_array;

/**
 * Admin only: the vehicles catalogue that automobile products are made compatible with.
 *
 * A vehicle: {"id", "automobileType": "car"|"motorcycle"|"van"|"other", "brand", "model", "year": ?int,
 * "trim": ?string, "engineType": ?string, "transmissionType": ?string, "bodyStyle": ?string, "imageUrl": ?string
 * (optional picture, uploaded first with POST /api/admin/automobile/upload-image), "productCount"}.
 *
 * Errors: {"error": code, ...context}: 400 invalid_body; 404 automobile_not_found; 422 invalid_automobile_type,
 * field_required {"field"}, field_too_long {"field", "max"}, invalid_field {"field"}, invalid_year {"min", "max"},
 * invalid_image_url {"field"};
 * 409 automobile_already_exists (same type, brand, model, year and trim).
 */
#[Route('api/admin/automobiles')]
#[IsGranted('ROLE_ADMIN')]
final class AdminAutomobileController extends AbstractController
{
    public function __construct(
        private readonly AutomobileRepository $automobileRepository,
        private readonly AutomobileService $automobileService,
    ) {
    }

    /** ?page=1&pageSize=20&q=toyota 2020&type=car => {"items": [...], "total", "page", "pageSize"} */
    #[Route('', name: 'app_admin_automobiles', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return new JsonResponse($this->automobileService->list(
            $request->query->getString('q') ?: null,
            $request->query->getString('type') ?: null,
            $request->query->getInt('page', 1),
            $request->query->getInt('pageSize', 20),
        ));
    }

    #[Route('/{id}', name: 'app_admin_automobile', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $automobile = $this->automobileRepository->find($id);
        if (!$automobile instanceof Automobile) {
            return new JsonResponse(['error' => 'automobile_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return new JsonResponse($this->automobileService->view($automobile));
    }

    /** The vehicle fields (automobileType, brand and model required) => 201 with the vehicle */
    #[Route('', name: 'app_admin_automobile_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['error' => 'invalid_body'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $automobile = new Automobile();
        $refused = $this->automobileService->save($automobile, $body, true);
        if (null !== $refused) {
            return $this->refusal($refused);
        }

        return new JsonResponse($this->automobileService->view($automobile, 0), JsonResponse::HTTP_CREATED);
    }

    /** Only the fields sent change => the vehicle */
    #[Route('/{id}', name: 'app_admin_automobile_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $automobile = $this->automobileRepository->find($id);
        if (!$automobile instanceof Automobile) {
            return new JsonResponse(['error' => 'automobile_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['error' => 'invalid_body'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $refused = $this->automobileService->save($automobile, $body, false);
        if (null !== $refused) {
            return $this->refusal($refused);
        }

        return new JsonResponse($this->automobileService->view($automobile));
    }

    /** Deletes the vehicle and unlinks it from its products => {"success": true, "unlinkedProducts": n} */
    #[Route('/{id}', name: 'app_admin_automobile_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $automobile = $this->automobileRepository->find($id);
        if (!$automobile instanceof Automobile) {
            return new JsonResponse(['error' => 'automobile_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['success' => true, 'unlinkedProducts' => $this->automobileService->delete($automobile)]);
    }

    /** @param array{error: string} $refused */
    private function refusal(array $refused): JsonResponse
    {
        return new JsonResponse(
            $refused,
            'automobile_already_exists' === $refused['error'] ? JsonResponse::HTTP_CONFLICT : JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}

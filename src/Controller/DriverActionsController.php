<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AssignDelivery;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use App\Service\DriverItinaryService;
use App\Service\FacilityDropOffService;
use App\Service\GoogleRoutesApiService;
use App\Service\OrderService;
use DateTime;
use InvalidArgumentException;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function in_array;
use function is_array;
use function is_int;

use const DATE_ATOM;

#[Route(
    'api/driver/actions',
)]
final class DriverActionsController extends AbstractController
{
    #[Route('/start-batch', name: 'app_driver_actions_start_batch', methods: ['POST'])]
    public function startBatch(
        GoogleRoutesApiService $googleRoutesApiService,
        DriverItinaryService $driverItinaryService,
        Request $request,
        AssignDeliveryRepository $assignDeliveryRepository,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $user = $this->requireDriver();

        // get drivers today deliveries
        $driversCurrentTrips = $assignDeliveryRepository->findTodayForDriver($user);

        $lat = $data['lat'] ?? null;
        $lng = $data['lng'] ?? null;

        if (null === $lat || null === $lng) {
            return $this->json(['error' => 'lat and lng are required'], 400);
        }

        $stops = $googleRoutesApiService->mapAssignDeliveriesToStops($driversCurrentTrips);
        $itinary = $googleRoutesApiService->orderStopsByDistance((float) $lat, (float) $lng, $stops);

        $itinary['itinaryId'] = $driverItinaryService->confirmItinary($driversCurrentTrips, $itinary);

        return $this->json($itinary);
    }

    #[Route('/start-delivery/{id}', name: 'app_driver_actions_start_delivery', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function startDelivery(
        int $id,
        Request $request,
        AssignDeliveryRepository $assignDeliveryRepository,
        GoogleRoutesApiService $googleRoutesApiService,
        DriverItinaryService $driverItinaryService,
    ): JsonResponse {
        $user = $this->requireDriver();
        $assignDeliveries = $this->findDriverDeliveries($user, [$id], $assignDeliveryRepository);

        $position = $this->readPosition($request);
        if (null === $position) {
            return $this->json(['error' => 'lat and lng are required'], 400);
        }

        // One delivery at a time: the driver completes the current one before starting the next.
        if ($assignDeliveryRepository->hasDeliveryInProgressForDriver($user, array_map(static fn (AssignDelivery $assignDelivery): int => (int) $assignDelivery->getId(), $assignDeliveries))) {
            return $this->json(['error' => 'delivery_in_progress'], 409);
        }

        $this->startAndEstimate($assignDeliveries, $position, $googleRoutesApiService, $driverItinaryService);

        return $this->json($this->serializeStarted($assignDeliveries[0]));
    }

    /**
     * Starts several deliveries at once, e.g. every parcel going to the same address:
     * body { ids: int[], lat, lng }.
     */
    #[Route('/start-delivery', name: 'app_driver_actions_start_deliveries', methods: ['POST'])]
    public function startDeliveries(
        Request $request,
        AssignDeliveryRepository $assignDeliveryRepository,
        GoogleRoutesApiService $googleRoutesApiService,
        DriverItinaryService $driverItinaryService,
    ): JsonResponse {
        $user = $this->requireDriver();

        $data = json_decode($request->getContent(), true);
        $ids = is_array($data) ? ($data['ids'] ?? null) : null;
        if (!is_array($ids) || [] === $ids || [] !== array_filter($ids, static fn (mixed $id): bool => !is_int($id))) {
            return $this->json(['error' => 'ids must be a non-empty list of delivery ids'], 400);
        }

        $position = $this->readPosition($request);
        if (null === $position) {
            return $this->json(['error' => 'lat and lng are required'], 400);
        }

        $assignDeliveries = $this->findDriverDeliveries($user, array_values(array_unique($ids)), $assignDeliveryRepository);
        // One delivery at a time: the driver completes the current one before starting the next.
        if ($assignDeliveryRepository->hasDeliveryInProgressForDriver($user, array_map(static fn (AssignDelivery $assignDelivery): int => (int) $assignDelivery->getId(), $assignDeliveries))) {
            return $this->json(['error' => 'delivery_in_progress'], 409);
        }

        $this->startAndEstimate($assignDeliveries, $position, $googleRoutesApiService, $driverItinaryService);

        return $this->json([
            'deliveries' => array_map($this->serializeStarted(...), $assignDeliveries),
        ]);
    }

    #[Route('/complete-delivery/{id}', name: 'app_driver_actions_complete_delivery', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function completeDelivery(
        int $id,
        Request $request,
        AssignDeliveryRepository $assignDeliveryRepository,
        OrderService $orderService,
    ): JsonResponse {
        $user = $this->requireDriver();

        $assignDelivery = $assignDeliveryRepository->find($id);
        if (null === $assignDelivery || $assignDelivery->getDriver() !== $user) {
            throw new NotFoundHttpException();
        }

        $data = json_decode($request->getContent(), true);

        try {
            $assignDelivery = $orderService->completeDelivery($assignDelivery, is_array($data) ? $data : []);
        } catch (InvalidArgumentException $e) {
            // What the driver entered is wrong (PIN, order number, name, collector, item checks, refusal reason): they can fix it and retry.
            return $this->json(['error' => $e->getMessage()], 400);
        } catch (LogicException $e) {
            // The delivery or its order is not in a state that can be completed.
            return $this->json(['error' => $e->getMessage()], 409);
        }

        return $this->json([
            'id' => $assignDelivery->getId(),
            'isCompleted' => $assignDelivery->isCompleted(),
            'completedAt' => $assignDelivery->getCompletedAt()?->format(DATE_ATOM),
            'signedName' => $assignDelivery->getSignedName(),
            'collectedBy' => $assignDelivery->getCollectedBy(),
            'orderStatus' => $assignDelivery->getAssignOrder()?->getStatus(),
            'returnStatus' => $assignDelivery->getProductReturn()?->getStatus(),
            'isReturnDenied' => (bool) $assignDelivery->isReturnDenied(),
            'isDeniedCollection' => (bool) $assignDelivery->getProductReturn()?->isDeniedCollection(),
        ]);
    }

    #[Route('/facility-drop-off', name: 'app_driver_actions_facility_drop_off', methods: ['GET'])]
    public function facilityDropOff(FacilityDropOffService $facilityDropOffService): JsonResponse
    {
        $user = $this->requireDriver();

        return $this->json([
            'facilityAddress' => $facilityDropOffService->getFacilityAddress(),
            'items' => array_map($this->serializeDropOffItem(...), $facilityDropOffService->getItems($user, new DateTime())),
        ]);
    }

    #[Route('/facility-drop-off/{id}', name: 'app_driver_actions_facility_drop_off_item', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function dropOffItem(int $id, Request $request, FacilityDropOffService $facilityDropOffService): JsonResponse
    {
        $user = $this->requireDriver();

        $item = $facilityDropOffService->findDriverItem($user, $id);
        if (null === $item) {
            return $this->json(['error' => 'return_item_not_found'], 404);
        }

        try {
            $item = $facilityDropOffService->dropOff($item, $request->files->get('photo'), new DateTime());
        } catch (InvalidArgumentException $e) {
            // No photo, or not an image the driver can retake.
            return $this->json(['error' => $e->getMessage()], 400);
        } catch (LogicException $e) {
            return $this->json(['error' => $e->getMessage()], 409);
        }

        return $this->json([
            'id' => $item->getId(),
            'dropOffPhoto' => $item->getDropOffPhoto(),
            'droppedOffAt' => $item->getDroppedOffAt()?->format(DATE_ATOM),
        ]);
    }

    /** @return array<string, mixed> */
    private function serializeDropOffItem(ProductReturnItem $item): array
    {
        $orderItem = $item->getOrderItem();
        $product = $orderItem?->getProduct();

        return [
            'id' => $item->getId(),
            'quantity' => $item->getQuantity(),
            'returnUid' => $item->getProductReturn()?->getUid(),
            'customerName' => $item->getProductReturn()?->getReturnOrder()?->getFullName(),
            'orderItem' => null === $orderItem ? null : [
                'product' => null === $product ? null : ['title' => $product->getTitle(), 'coverImage' => $product->getCoverImage()],
                'productSerialNumber' => $orderItem->getProductSerialNumber(),
                'size' => $orderItem->getSize(),
            ],
            'dropOffPhoto' => $item->getDropOffPhoto(),
            'droppedOffAt' => $item->getDroppedOffAt()?->format(DATE_ATOM),
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<AssignDelivery> in the order of $ids
     *
     * @throws NotFoundHttpException when any id is missing or belongs to another driver
     */
    private function findDriverDeliveries(User $driver, array $ids, AssignDeliveryRepository $assignDeliveryRepository): array
    {
        $assignDeliveries = [];
        foreach ($ids as $id) {
            $assignDelivery = $assignDeliveryRepository->find($id);
            if (null === $assignDelivery || $assignDelivery->getDriver() !== $driver) {
                throw new NotFoundHttpException();
            }
            $assignDeliveries[] = $assignDelivery;
        }

        return $assignDeliveries;
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    private function readPosition(Request $request): ?array
    {
        $data = json_decode($request->getContent(), true);
        $lat = is_array($data) ? ($data['lat'] ?? null) : null;
        $lng = is_array($data) ? ($data['lng'] ?? null) : null;

        if (null === $lat || null === $lng) {
            return null;
        }

        return ['lat' => (float) $lat, 'lng' => (float) $lng];
    }

    /**
     * @param list<AssignDelivery>          $assignDeliveries
     * @param array{lat: float, lng: float} $position
     */
    private function startAndEstimate(
        array $assignDeliveries,
        array $position,
        GoogleRoutesApiService $googleRoutesApiService,
        DriverItinaryService $driverItinaryService,
    ): void {
        $stops = $googleRoutesApiService->mapAssignDeliveriesToStops($assignDeliveries);
        $itinary = $googleRoutesApiService->orderStopsByDistance($position['lat'], $position['lng'], $stops);

        $driverItinaryService->startDeliveries($assignDeliveries, $itinary);
    }

    /**
     * @return array{id: ?int, isStarted: ?bool, startedAt: ?string, estimatedArrivalTime: ?string}
     */
    private function serializeStarted(AssignDelivery $assignDelivery): array
    {
        return [
            'id' => $assignDelivery->getId(),
            'isStarted' => $assignDelivery->isStarted(),
            'startedAt' => $assignDelivery->getStartedAt()?->format(DATE_ATOM),
            'estimatedArrivalTime' => $assignDelivery->getEstimatedArrivalTime()?->format(DATE_ATOM),
        ];
    }

    private function requireDriver(): User
    {
        $user = $this->getUser();
        if (null === $user || !$user instanceof User) {
            throw new AccessDeniedException();
        }

        if (!in_array('ROLE_DRIVER', $user->getRoles(), true)) {
            throw new AccessDeniedException();
        }

        return $user;
    }
}

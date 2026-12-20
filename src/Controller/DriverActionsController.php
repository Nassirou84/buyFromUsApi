<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use App\Service\DriverItinaryService;
use App\Service\GoogleRoutesApiService;
use App\Service\OrderService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function in_array;
use function is_array;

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
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $user = $this->requireDriver();

        $assignDelivery = $assignDeliveryRepository->find($id);
        if (null === $assignDelivery || $assignDelivery->getDriver() !== $user) {
            throw new NotFoundHttpException();
        }

        $data = json_decode($request->getContent(), true);
        $lat = $data['lat'] ?? null;
        $lng = $data['lng'] ?? null;

        if (null === $lat || null === $lng) {
            return $this->json(['error' => 'lat and lng are required'], 400);
        }

        $stops = $googleRoutesApiService->mapAssignDeliveriesToStops([$assignDelivery]);
        $itinary = $googleRoutesApiService->orderStopsByDistance((float) $lat, (float) $lng, $stops);

        $assignDelivery->setIsStarted(true);
        $assignDelivery->setStartedAt(new DateTime());

        $stop = $itinary['stops'][0] ?? null;
        if (null !== $stop) {
            $assignDelivery->setEstimatedArrivalTime((new DateTime())->modify('+' . $stop['cumulativeDurationSeconds'] . ' seconds'));
        }

        $entityManager->flush();

        return $this->json([
            'id' => $assignDelivery->getId(),
            'isStarted' => $assignDelivery->isStarted(),
            'startedAt' => $assignDelivery->getStartedAt()?->format(DATE_ATOM),
            'estimatedArrivalTime' => $assignDelivery->getEstimatedArrivalTime()?->format(DATE_ATOM),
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
        $assignDelivery = $orderService->completeDelivery($assignDelivery, is_array($data) ? $data : []);

        return $this->json([
            'id' => $assignDelivery->getId(),
            'isCompleted' => $assignDelivery->isCompleted(),
            'completedAt' => $assignDelivery->getCompletedAt()?->format(DATE_ATOM),
            'signedName' => $assignDelivery->getSignedName(),
            'collectedBy' => $assignDelivery->getCollectedBy(),
            'orderStatus' => $assignDelivery->getAssignOrder()?->getStatus(),
        ]);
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

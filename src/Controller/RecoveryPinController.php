<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\RecoveryPinService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

use function is_array;
use function is_string;

/**
 * The signed-in customer's account recovery PIN.
 *
 * Access rule: authenticated user (JWT) AND the request signed by one of the user's TRUSTED
 * device keys (checked in RecoveryPinService).
 */
#[Route('/api/account/recovery-pin', name: 'api_recovery_pin_')]
final class RecoveryPinController extends AbstractController
{
    public function __construct(private RecoveryPinService $recoveryPinService)
    {
    }

    /** Body: pin (6 digits). Sets or replaces the PIN. */
    #[Route('', name: 'set', methods: ['POST'])]
    public function set(Request $request): JsonResponse
    {
        $data = json_decode((string) $request->getContent(), true);
        $pin = is_array($data) && is_string($data['pin'] ?? null) ? trim($data['pin']) : '';
        $result = $this->recoveryPinService->setPin($this->user(), $request, $pin);

        return $this->json($result['body'], $result['status']);
    }

    #[Route('', name: 'remove', methods: ['DELETE'])]
    public function remove(Request $request): JsonResponse
    {
        $result = $this->recoveryPinService->removePin($this->user(), $request);

        return $this->json($result['body'], $result['status']);
    }

    private function user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('authentication_required');
        }

        return $user;
    }
}

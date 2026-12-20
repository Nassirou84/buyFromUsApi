<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Message\ResetEmailMessage;
use App\Repository\UserRepository;
use App\Service\UserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function is_array;
use function is_string;

use const ENT_QUOTES;
use const FILTER_VALIDATE_EMAIL;

#[Route('/api/change_password')]
final class ChangePasswordController extends AbstractController
{
    #[Route('/{email}/request', name: 'app_change_password_request', methods: ['POST'])]
    public function request(
        string $email,
        UserRepository $userRepository,
        UserService $userService,
        MessageBusInterface $messageBusInterface,
        Request $request,
        #[Target('password_reset')]
        RateLimiterFactoryInterface $passwordResetLimiter,
    ): JsonResponse {
        // Throttle per client IP (anti-enumeration) and per target email
        // (anti inbox-bombing). Both buckets are consumed on every attempt.
        $ipAccepted = $passwordResetLimiter
            ->create('ip:' . ($request->getClientIp() ?? 'unknown'))
            ->consume(1)->isAccepted();
        $emailAccepted = $passwordResetLimiter
            ->create('email:' . $email)
            ->consume(1)->isAccepted();
        if (!$ipAccepted || !$emailAccepted) {
            return $this->json(['success' => false, 'error' => 'too_many_requests'], 429);
        }

        $email = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['success' => false, 'error' => 'Adresse e-mail invalide.'], 400);
        }

        $user = $userRepository->findOneBy(['email' => $email]);

        if (!$user) {
            return $this->json(['success' => false, 'error' => 'Cet email n\'est pas enregistré.'], 404);
        }

        $token = $userService->generateChangePasswordToken($user);

        $messageBusInterface->dispatch(
            new ResetEmailMessage(
                $user->getEmail(),
                $user->getFullName(),
                $token,
                15,
            ),
        );

        return $this->json(['success' => true, 'message' => 'Token de réinitialisation du mot de passe généré avec succès.'], 200);
    }

    #[Route('/{token}/validate', name: 'app_change_password_validate', methods: ['GET'])]
    public function validate(
        string $token,
        UserService $userService,
        Request $request,
        #[Target('password_reset_token')]
        RateLimiterFactoryInterface $passwordResetTokenLimiter,
    ): JsonResponse {
        // Throttle token checks per client IP to blunt brute-forcing.
        if (!$passwordResetTokenLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
            return $this->json(['success' => false, 'error' => 'too_many_requests'], 429);
        }

        $isValid = $userService->validateChangePasswordToken($token);
        if (!$isValid) {
            return $this->json(['success' => false, 'error' => 'Token invalide ou expiré.'], 400);
        }

        return $this->json(['success' => true, 'message' => 'Token valide.'], 200);
    }

    #[Route('/change', name: 'app_change_password', methods: ['POST'])]
    public function changePassword(
        UserService $userService,
        UserRepository $userRepository,
        Request $request,
        #[Target('password_reset_token')]
        RateLimiterFactoryInterface $passwordResetTokenLimiter,
    ): JsonResponse {
        // Throttle token submissions per client IP to blunt brute-forcing.
        if (!$passwordResetTokenLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
            return $this->json(['success' => false, 'error' => 'too_many_requests'], 429);
        }

        $data = json_decode($request->getContent(), true);
        $token = $data['token'] ?? null;
        $newPassword = $data['newPassword'] ?? null;

        if (!$token || !$newPassword) {
            return $this->json(['success' => false, 'error' => 'Token et nouveau mot de passe sont requis.'], 400);
        }
        $isValid = $userService->validateChangePasswordToken($token);
        if (!$isValid) {
            return $this->json(['success' => false, 'error' => 'Token invalide ou expiré.'], 400);
        }
        $userEmail = $userService->getEmailFromCachedToken($token);
        $user = $userRepository->findOneBy(['email' => $userEmail]);
        if (!$user) {
            return $this->json(['success' => false, 'error' => 'Utilisateur non trouvé.'], 404);
        }
        $userService->updateUserPassword($user, $newPassword);

        return $this->json(['success' => true, 'message' => 'Mot de passe changé avec succès.'], 200);
    }

    #[Route('/update', name: 'app_change_password_invalidate', methods: ['POST'])]
    public function UpdateUserPassword(
        UserService $userService,
        Request $request,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $newPassword = $data['password'] ?? null;

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['success' => false, 'error' => 'Utilisateur non authentifié.'], 401);
        }

        if (!$newPassword) {
            return $this->json(['success' => false, 'error' => 'Nouveau mot de passe est requis.'], 400);
        }

        $userService->updateUserPassword($user, $newPassword);

        return $this->json(['success' => true, 'message' => 'Mot de passe mis à jour avec succès.'], 200);
    }

    #[Route('/admin/update', name: 'app_change_password_admin_update', methods: ['POST'])]
    public function updateAdminPassword(
        UserService $userService,
        UserPasswordHasherInterface $passwordHasher,
        Request $request,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['success' => false, 'error' => 'user_not_authenticated'], 401);
        }

        if (!$this->isGranted(User::ROLE_ADMIN)) {
            return $this->json(['success' => false, 'error' => 'access_denied'], 403);
        }

        $data = json_decode($request->getContent(), true);
        $currentPassword = is_array($data) ? ($data['currentPassword'] ?? null) : null;
        $newPassword = is_array($data) ? ($data['newPassword'] ?? null) : null;

        if (!is_string($currentPassword) || !is_string($newPassword) || '' === $currentPassword || '' === $newPassword) {
            return $this->json(['success' => false, 'error' => 'current_password_and_new_password_are_required'], 400);
        }

        if (!$passwordHasher->isPasswordValid($user, $currentPassword)) {
            return $this->json(['success' => false, 'error' => 'current_password_is_incorrect'], 400);
        }

        if ($currentPassword === $newPassword) {
            return $this->json(['success' => false, 'error' => 'new_password_must_be_different_from_current_password'], 400);
        }

        $userService->updateUserPassword($user, $newPassword);

        return $this->json(['success' => true, 'message' => 'password_updated_successfully'], 200);
    }

    #[Route('/driver/update', name: 'app_change_password_driver_update', methods: ['POST'])]
    public function updateDriverPassword(
        UserService $userService,
        UserPasswordHasherInterface $passwordHasher,
        Request $request,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['success' => false, 'error' => 'user_not_authenticated'], 401);
        }

        if (!$this->isGranted(User::ROLE_DRIVER)) {
            return $this->json(['success' => false, 'error' => 'access_denied'], 403);
        }

        $data = json_decode($request->getContent(), true);
        $currentPassword = is_array($data) ? ($data['currentPassword'] ?? null) : null;
        $newPassword = is_array($data) ? ($data['newPassword'] ?? null) : null;

        if (!is_string($currentPassword) || !is_string($newPassword) || '' === $currentPassword || '' === $newPassword) {
            return $this->json(['success' => false, 'error' => 'current_password_and_new_password_are_required'], 400);
        }

        if (!$passwordHasher->isPasswordValid($user, $currentPassword)) {
            return $this->json(['success' => false, 'error' => 'current_password_is_incorrect'], 400);
        }

        if ($currentPassword === $newPassword) {
            return $this->json(['success' => false, 'error' => 'new_password_must_be_different_from_current_password'], 400);
        }

        $userService->updateUserPassword($user, $newPassword);

        return $this->json(['success' => true, 'message' => 'password_updated_successfully'], 200);
    }
}

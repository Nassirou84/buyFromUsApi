<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\UserProfile;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class EditCurrentUserController extends AbstractController
{
    public function __invoke(
        Request $request,
        TokenStorageInterface $tokenStorage,
        EntityManagerInterface $entityManager,
        NormalizerInterface $objectNormalizer,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!$data) {
            return $this->json(['error' => 'Invalid JSON'], 400);
        }

        $user = $tokenStorage->getToken()->getUser();

        if (!$user instanceof \App\Entity\User) {
            return $this->json(['error' => 'User not found'], 404);
        }

        if (isset($data['firstName'])) {
            if (!is_string($data['firstName']) || '' === trim($data['firstName'])) {
                return $this->json(['error' => 'Invalid firstName'], 400);
            }
            $user->setFirstName($data['firstName']);
        }
        if (isset($data['lastName'])) {
            if (!is_string($data['lastName']) || '' === trim($data['lastName'])) {
                return $this->json(['error' => 'Invalid lastName'], 400);
            }
            $user->setLastName($data['lastName']);
        }
        if (isset($data['phone'])) {
            if (!is_string($data['phone'])) {
                return $this->json(['error' => 'Invalid phone'], 400);
            }
            $user->setPhone($data['phone']);
        }
        if (isset($data['addresses'])) {
            if (!is_array($data['addresses'])) {
                return $this->json(['error' => 'Invalid addresses'], 400);
            }
            $user->setAddresses($data['addresses']);
        }
        if (isset($data['twoFactor'])) {
            if (!is_bool($data['twoFactor'])) {
                return $this->json(['error' => 'Invalid twoFactor'], 400);
            }
            $user->setTwoFactor($data['twoFactor']);
        }
        if (isset($data['twoFactorContactMethod'])) {
            if (!in_array($data['twoFactorContactMethod'], ['email', 'text'], true)) {
                return $this->json(['error' => 'Invalid twoFactorContactMethod'], 400);
            }
            $user->setTwoFactorContactMethod($data['twoFactorContactMethod']);
        }
        if (isset($data['userProfile'])) {
            if (!is_array($data['userProfile'])) {
                return $this->json(['error' => 'Invalid userProfile'], 400);
            }

            // Marketing/engagement notification toggles; key names match UserProfile's properties 1:1.
            $notificationFields = [
                'cartReminder' => 'setCartReminder',
                'cartPriceDrop' => 'setCartPriceDrop',
                'wishlistReminder' => 'setWishlistReminder',
                'promoCodeExpiring' => 'setPromoCodeExpiring',
                'promoCodeOffer' => 'setPromoCodeOffer',
                'personalizedRecommendations' => 'setPersonalizedRecommendations',
                'reviewRequest' => 'setReviewRequest',
                'inactivityReminder' => 'setInactivityReminder',
                'dealStarted' => 'setDealStarted',
            ];

            $userProfile = $user->getUserProfile();
            if (null === $userProfile) {
                $userProfile = new UserProfile();
                $user->setUserProfile($userProfile);
            }

            foreach ($notificationFields as $field => $setter) {
                if (!isset($data['userProfile'][$field])) {
                    continue;
                }
                if (!is_bool($data['userProfile'][$field])) {
                    return $this->json(['error' => sprintf('Invalid userProfile.%s', $field)], 400);
                }
                $userProfile->{$setter}($data['userProfile'][$field]);
            }
        }
        $entityManager->persist($user);
        $entityManager->flush();

        return $this->json(['user' => $objectNormalizer->normalize($user, null, ['groups' => ['user:login:read', 'user:read']])], 200);
    }
}
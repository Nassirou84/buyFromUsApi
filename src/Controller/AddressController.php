<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\GooglePlacesApiService;
use App\Service\RateLimiterService;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function is_numeric;

/**
 * Address lookup for the checkout form, backed by Google (Places autocomplete and
 * reverse geocoding).
 *
 * Access: public (guests check out too). Every call costs Google quota, so both
 * endpoints are rate-limited per user, or per IP for guests.
 */
#[Route('/api/address')]
final class AddressController extends AbstractController
{
    private const WINDOW_SECONDS = 60;
    private const AUTOCOMPLETE_MAX_PER_WINDOW = 60;
    private const REVERSE_MAX_PER_WINDOW = 20;
    private const DETAILS_MAX_PER_WINDOW = 30;
    private const MAX_INPUT_LENGTH = 200;
    private const MAX_SESSION_TOKEN_LENGTH = 100;

    public function __construct(
        private readonly GooglePlacesApiService $placesApiService,
        private readonly RateLimiterService $rateLimiter,
    ) {
    }

    /**
     * GET /api/address/autocomplete?input=&sessionToken=&lat=&lng=.
     *
     * input (required, max 200 chars); sessionToken (optional, the same random string
     * for every keystroke of one search, so Google bills one session); lat/lng
     * (optional, both or neither) rank nearby addresses first.
     */
    #[Route('/autocomplete', name: 'app_address_autocomplete', methods: ['GET'])]
    public function autocomplete(Request $request): JsonResponse
    {
        $input = trim((string) $request->query->get('input', ''));
        $sessionToken = trim((string) $request->query->get('sessionToken', ''));
        if ('' === $input || mb_strlen($input) > self::MAX_INPUT_LENGTH || mb_strlen($sessionToken) > self::MAX_SESSION_TOKEN_LENGTH) {
            return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
        }

        $lat = $request->query->get('lat');
        $lng = $request->query->get('lng');
        $hasLat = null !== $lat && '' !== $lat;
        $hasLng = null !== $lng && '' !== $lng;
        if ($hasLat !== $hasLng || ($hasLat && (!is_numeric($lat) || !is_numeric($lng)))) {
            return $this->json(['error' => 'invalid_coordinates'], Response::HTTP_BAD_REQUEST);
        }

        if (null !== ($limited = $this->throttle('autocomplete', self::AUTOCOMPLETE_MAX_PER_WINDOW, $request))) {
            return $limited;
        }

        try {
            $suggestions = $this->placesApiService->autocomplete(
                $input,
                '' === $sessionToken ? null : $sessionToken,
                $hasLat ? (float) $lat : null,
                $hasLng ? (float) $lng : null,
            );
        } catch (InvalidArgumentException) {
            return $this->json(['error' => 'invalid_coordinates'], Response::HTTP_BAD_REQUEST);
        } catch (RuntimeException) {
            return $this->json(['error' => 'address_lookup_failed'], Response::HTTP_BAD_GATEWAY);
        }

        return $this->json(['suggestions' => $suggestions]);
    }

    /**
     * GET /api/address/place/{placeId}?sessionToken=.
     *
     * Full address of the suggestion the user picked from /autocomplete, mapped to the
     * checkout fields (city = commune: Cocody, Yopougon, Bouaké...). Send the same
     * sessionToken as the autocomplete calls, so Google bills them as one session.
     */
    #[Route('/place/{placeId}', name: 'app_address_place', requirements: ['placeId' => '[A-Za-z0-9_-]{1,300}'], methods: ['GET'])]
    public function place(string $placeId, Request $request): JsonResponse
    {
        $sessionToken = trim((string) $request->query->get('sessionToken', ''));
        if (mb_strlen($sessionToken) > self::MAX_SESSION_TOKEN_LENGTH) {
            return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
        }

        if (null !== ($limited = $this->throttle('place', self::DETAILS_MAX_PER_WINDOW, $request))) {
            return $limited;
        }

        try {
            $address = $this->placesApiService->getPlaceDetails($placeId, '' === $sessionToken ? null : $sessionToken);
        } catch (RuntimeException) {
            return $this->json(['error' => 'address_lookup_failed'], Response::HTTP_BAD_GATEWAY);
        }

        return $this->json(['address' => $address]);
    }

    /**
     * GET /api/address/reverse?lat=&lng=.
     *
     * The address at a point (e.g. the device's location), mapped to the checkout
     * fields: street, city, state, country... 404 when Google has no address there.
     */
    #[Route('/reverse', name: 'app_address_reverse', methods: ['GET'])]
    public function reverse(Request $request): JsonResponse
    {
        $lat = $request->query->get('lat');
        $lng = $request->query->get('lng');
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return $this->json(['error' => 'invalid_coordinates'], Response::HTTP_BAD_REQUEST);
        }

        if (null !== ($limited = $this->throttle('reverse', self::REVERSE_MAX_PER_WINDOW, $request))) {
            return $limited;
        }

        try {
            $address = $this->placesApiService->getAddressFromCoordinates((float) $lat, (float) $lng);
        } catch (InvalidArgumentException) {
            return $this->json(['error' => 'invalid_coordinates'], Response::HTTP_BAD_REQUEST);
        } catch (RuntimeException) {
            return $this->json(['error' => 'address_lookup_failed'], Response::HTTP_BAD_GATEWAY);
        }

        if (null === $address) {
            return $this->json(['error' => 'address_not_found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['address' => $address]);
    }

    /**
     * Counts one call against the caller's window (user id when logged in, else IP).
     * Returns a 429 response when the caller is over the limit, null otherwise.
     */
    private function throttle(string $action, int $maxAttempts, Request $request): ?JsonResponse
    {
        $user = $this->getUser();
        $identity = $user instanceof User
            ? 'user_' . $user->getId()
            : 'ip_' . ($request->getClientIp() ?? 'unknown');
        $key = 'address_' . $action . '_' . $identity;

        if ($this->rateLimiter->tooManyAttempts($key, $maxAttempts)) {
            return $this->json(['error' => 'too_many_requests'], Response::HTTP_TOO_MANY_REQUESTS);
        }
        $this->rateLimiter->hit($key, self::WINDOW_SECONDS);

        return null;
    }
}

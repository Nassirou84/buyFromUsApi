<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\RefreshToken;
use DateTimeImmutable;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGeneratorInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;

use function is_array;
use function is_string;

/**
 * Creates and persists a refresh token for a user and builds the cookie that
 * carries it, so the JWT/GoogleAuthenticator login paths don't each
 * reimplement the same TTL and cookie settings.
 */
class RefreshTokenCookieFactory
{
    private const TTL = 2592000; // 30 days

    public function __construct(
        private RefreshTokenGeneratorInterface $refreshTokenGenerator,
        private RefreshTokenManagerInterface $refreshTokenManager,
        private RequestStack $requestStack,
        private TrustedDeviceService $trustedDeviceService,
        private string $environment,
    ) {
    }

    /**
     * Issues a refresh token bound to the device that signed the current request (if any).
     */
    public function createForUser(UserInterface $user): string
    {
        $refreshToken = $this->refreshTokenGenerator->createForUserWithTtl($user, self::TTL);

        $request = $this->requestStack->getCurrentRequest();
        if ($refreshToken instanceof RefreshToken && null !== $request) {
            $proof = $this->trustedDeviceService->readProof($request);
            $refreshToken->setDeviceKeyId($proof->valid ? $proof->keyId : null);
        }

        $this->refreshTokenManager->save($refreshToken);

        return $refreshToken->getRefreshToken();
    }

    /**
     * Whether this refresh token may be used by the device that signed the request: a bound
     * token only by its own device; an unbound one (issued before device binding, or to a
     * client that did not sign) only while device binding is not enforced.
     */
    public function isUsableFromRequest(RefreshTokenInterface $refreshToken, Request $request): bool
    {
        $boundKeyId = $refreshToken instanceof RefreshToken ? $refreshToken->getDeviceKeyId() : null;

        if (null === $boundKeyId) {
            return !$this->trustedDeviceService->isBindingEnforced();
        }

        $proof = $this->trustedDeviceService->readProof($request);

        return $proof->valid && null !== $proof->keyId && hash_equals($boundKeyId, $proof->keyId);
    }

    /**
     * Clients that cannot keep a cookie (the mobile app) announce themselves with `X-Client: mobile`
     * and get the refresh token in the JSON body. Everyone else keeps getting the HttpOnly cookie.
     */
    public function isMobileClient(Request $request): bool
    {
        return 'mobile' === strtolower(trim((string) $request->headers->get('X-Client')));
    }

    /**
     * The refresh token a client sent: the JSON body's `refresh_token` first (mobile), then the cookie (web).
     */
    public function extractRefreshToken(Request $request): ?string
    {
        $body = json_decode($request->getContent(), true);
        $token = is_array($body) ? ($body['refresh_token'] ?? null) : null;

        if (!is_string($token) || '' === $token) {
            $token = $request->cookies->get('refresh_token');
        }

        return is_string($token) && '' !== $token ? $token : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function respond(Request $request, array $payload, string $refreshTokenString, int $status = 200): JsonResponse
    {
        if ($this->isMobileClient($request)) {
            return new JsonResponse($payload + ['refresh_token' => $refreshTokenString], $status);
        }

        $response = new JsonResponse($payload, $status);
        $response->headers->setCookie($this->createCookie($refreshTokenString));

        return $response;
    }

    public function createCookie(string $refreshTokenString): Cookie
    {
        return Cookie::create('refresh_token')
            ->withValue($refreshTokenString)
            ->withExpires(new DateTimeImmutable('+30 days'))
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSecure($this->isSecureConnection())
            ->withSameSite($this->isSecureConnection() ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX);
    }

    /**
     * Clears the refresh_token cookie with the same attributes it was set with — a
     * mismatched Secure/SameSite would leave the browser holding the old cookie.
     */
    public function clearCookie(JsonResponse $response): void
    {
        $response->headers->clearCookie(
            name: 'refresh_token',
            path: '/',
            domain: null,
            secure: $this->isSecureConnection(),
            sameSite: $this->isSecureConnection() ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX,
        );
    }

    /**
     * SameSite=None requires Secure, which requires HTTPS. Whether that applies depends on
     * how THIS request actually arrived, not the environment name: local dev also runs over
     * HTTPS (symfony server:start's local cert), and a frontend calling it cross-site (e.g.
     * a plain-HTTP origin, under schemeful same-site) needs SameSite=None just as much as
     * production does, or the browser never attaches the cookie to the refresh request.
     */
    private function isSecureConnection(): bool
    {
        return $this->requestStack->getCurrentRequest()?->isSecure() ?? ('prod' === $this->environment);
    }
}

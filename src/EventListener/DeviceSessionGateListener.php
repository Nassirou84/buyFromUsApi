<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\TrustedDeviceService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * While DEVICE_BINDING_ENFORCED is on, the routes that hand out a session (access + refresh
 * token) refuse requests that are not signed by a device key: a token issued to an unsigned
 * client could not be bound to a device, and would be refused on first use anyway, so the
 * client gets a clear `device_proof_required` here instead of a confusing 401 later.
 *
 * Runs after routing (32) and before the firewall (8), so it also covers the Google sign-in
 * routes that GoogleAuthenticator handles inside the firewall.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 16)]
final class DeviceSessionGateListener
{
    /** Routes that issue a session (registration and /api/login are matched by path below). */
    private const SESSION_ROUTES = [
        'api_login',                       // POST /api/user_login
        'api_2fa_verify',                  // POST /api/2fa/verify (customers and admins)
        'api_google_login',                // POST /api/auth/google
        'app_refresh_token',               // POST /api/token/refresh
        'api_mobile_auth_register',
        'api_mobile_auth_login',
        'api_mobile_auth_two_factor_verify',
        'api_mobile_auth_google',
        'api_mobile_auth_refresh',
    ];

    public function __construct(private TrustedDeviceService $trustedDeviceService)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->trustedDeviceService->isBindingEnforced()) {
            return;
        }

        $request = $event->getRequest();
        if ('POST' !== $request->getMethod()) {
            return; // OPTIONS preflights and anything else pass through
        }

        $route = (string) $request->attributes->get('_route', '');
        // Registration (API Platform) and the json_login check path are matched by path.
        $byPath = \in_array(rtrim($request->getPathInfo(), '/'), ['/api/users', '/api/login'], true);
        if (!$byPath && !\in_array($route, self::SESSION_ROUTES, true)) {
            return;
        }

        $proof = $this->trustedDeviceService->readProof($request);
        if ($proof->valid) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'success' => false,
            'message' => $proof->present ? (string) $proof->error : 'device_proof_required',
            'deviceBlocked' => true,
        ], 403));
    }
}

<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\TrustedDeviceService;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;

use function is_string;

/**
 * Binds every access token (JWT) to the device that requested it.
 *
 * - On creation, the keyId of the device that signed the request (X-Device-* headers, see
 *   DeviceSignatureVerifier) is written into the token as the `dkid` claim. Every place
 *   that issues a JWT (password login, 2FA, Google, refresh, mobile auth) goes through
 *   JWTTokenManager::create(), so they are all covered here.
 * - On every authenticated request, the token is only accepted if that same request is
 *   signed by the device key named in `dkid`. A token copied to another browser, machine
 *   or tool is refused (401), because the private key never leaves the original device.
 * - Tokens without `dkid` (issued to a client that did not sign) are refused while
 *   DEVICE_BINDING_ENFORCED is on.
 * - Tokens of a device the user has blocked are refused at once, not when they expire.
 */
final class JwtDeviceBindingListener
{
    public const CLAIM = 'dkid';

    public function __construct(
        private RequestStack $requestStack,
        private TrustedDeviceService $trustedDeviceService,
    ) {
    }

    #[AsEventListener(event: Events::JWT_CREATED)]
    public function onJwtCreated(JWTCreatedEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return; // created outside an HTTP request (console): left unbound
        }

        $proof = $this->trustedDeviceService->readProof($request);
        if (!$proof->valid || null === $proof->keyId) {
            return;
        }

        $payload = $event->getData();
        $payload[self::CLAIM] = $proof->keyId;
        $event->setData($payload);
    }

    #[AsEventListener(event: Events::JWT_DECODED)]
    public function onJwtDecoded(JWTDecodedEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return;
        }

        $boundKeyId = $event->getPayload()[self::CLAIM] ?? null;

        if (!is_string($boundKeyId) || '' === $boundKeyId) {
            if ($this->trustedDeviceService->isBindingEnforced()) {
                $event->markAsInvalid();
            }

            return;
        }

        $proof = $this->trustedDeviceService->readProof($request);
        if (!$proof->valid || null === $proof->keyId || !hash_equals($boundKeyId, $proof->keyId)) {
            $event->markAsInvalid();

            return;
        }

        // A device blocked by the user (or support) loses its session immediately.
        $username = $event->getPayload()['username'] ?? null;
        if (is_string($username) && $this->trustedDeviceService->isDeviceKeyRevokedFor($boundKeyId, $username)) {
            $event->markAsInvalid();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Repository\UserRepository;
use App\Service\TrustedDeviceService;
use App\Service\UserService;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

class RegisterStateProcessor implements ProcessorInterface
{
    public function __construct(
        private UserService $userService,
        private UserRepository $userRepository,
        private RequestStack $requestStack,
        #[Target('register')]
        private RateLimiterFactoryInterface $registerLimiter,
        private TrustedDeviceService $trustedDeviceService,
    ) {
    }

    public function process(
        mixed $user,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): mixed {
        // Throttle registration per client IP to curb automated signups.
        $clientIp = $this->requestStack->getCurrentRequest()?->getClientIp() ?? 'unknown';
        $limit = $this->registerLimiter->create($clientIp)->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(
                $limit->getRetryAfter()->getTimestamp() - time(),
                'too_many_requests',
            );
        }

        $userExist = (bool) $this->userRepository->findOneBy(['email' => $user->getEmail()]);
        if ($userExist) {
            throw new BadRequestHttpException('existing_email');
        }

        // `fingerprint` and `subscribeToNewsletter` are not User fields, so read them raw off the request body.
        $request = $this->requestStack->getCurrentRequest();
        $body = null !== $request ? json_decode((string) $request->getContent(), true) : null;
        $body = \is_array($body) ? $body : null;

        $user = $this->userService->createUser($user, (bool) ($body['subscribeToNewsletter'] ?? false));

        // The device the account is created on (it signs this request with its key) becomes
        // the account's first trusted device.
        if (null !== $request) {
            $this->trustedDeviceService->enrollOnRegistration(
                $user,
                $request,
                TrustedDeviceService::fingerprintFrom($body['fingerprint'] ?? null),
            );
        }

        return $user;
    }
}

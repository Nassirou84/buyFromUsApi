<?php

declare(strict_types=1);

namespace App\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Entity\PaymentMethod;
use App\Entity\User;
use App\Service\TrustedDeviceService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows saved card details (last four digits, expiry) only to the user's TRUSTED devices.
 * Other devices (pending, blocked, or requests without a valid device signature) get the
 * card brand only.
 */
#[AsDecorator('api_platform.serializer.context_builder')]
final class PaymentMethodContextBuilder implements SerializerContextBuilderInterface
{
    public const DETAILS_GROUP = 'payment_method:read:details';

    public function __construct(
        #[AutowireDecorated]
        private SerializerContextBuilderInterface $decorated,
        private Security $security,
        private TrustedDeviceService $trustedDeviceService,
    ) {
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);

        if (!$normalization || PaymentMethod::class !== ($context['resource_class'] ?? null)) {
            return $context;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $context;
        }

        $device = $this->trustedDeviceService->findDeviceForRequest($user, $request);
        if (null !== $device && $device->isTrusted()) {
            $context['groups'] = array_values(array_unique([...((array) ($context['groups'] ?? [])), self::DETAILS_GROUP]));
        }

        return $context;
    }
}

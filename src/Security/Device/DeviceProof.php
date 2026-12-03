<?php

declare(strict_types=1);

namespace App\Security\Device;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Result of checking the X-Device-* headers of one request.
 *
 * - present = false: the client sent no device headers at all (old client, guest page...).
 * - valid   = true:  the signature checks out against the key named by keyId, so the request
 *                    really comes from the device holding that private key.
 * - error:          why a present proof is not valid (expired, replayed, bad signature...).
 *
 * A value object built through absent() / invalid() / valid(), not a service.
 */
#[Exclude]
final class DeviceProof
{
    private function __construct(
        public readonly bool $present,
        public readonly bool $valid,
        public readonly ?string $keyId = null,
        public readonly ?string $publicKeyPem = null,
        public readonly ?string $error = null,
        /** @var array{deviceType?: ?string, name?: ?string} */
        public readonly array $clientInfo = [],
    ) {
    }

    public static function absent(): self
    {
        return new self(false, false);
    }

    public static function invalid(string $error, ?string $keyId = null): self
    {
        return new self(true, false, $keyId, null, $error);
    }

    /**
     * @param array{deviceType?: ?string, name?: ?string} $clientInfo
     */
    public static function valid(string $keyId, string $publicKeyPem, array $clientInfo = []): self
    {
        return new self(true, true, $keyId, $publicKeyPem, null, $clientInfo);
    }
}

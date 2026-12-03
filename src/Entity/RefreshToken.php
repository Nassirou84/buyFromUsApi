<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

#[ORM\Entity]
#[ORM\Table(name: 'refresh_tokens')]
class RefreshToken extends BaseRefreshToken
{
    /**
     * keyId of the device the refresh token was issued to (see TrustedDeviceService).
     * A refresh is only honoured when the request is signed by that same device key, so a
     * stolen refresh cookie cannot mint access tokens on another machine. Null for tokens
     * issued before device binding or to a client that did not sign.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $deviceKeyId = null;

    public function getDeviceKeyId(): ?string
    {
        return $this->deviceKeyId;
    }

    public function setDeviceKeyId(?string $deviceKeyId): static
    {
        $this->deviceKeyId = $deviceKeyId;

        return $this;
    }
}

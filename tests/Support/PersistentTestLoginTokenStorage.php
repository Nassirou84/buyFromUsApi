<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Test\TestBrowserToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Test environment only (config/services.yaml, when@test): keeps a KernelBrowser::loginUser() login for the rest of
 * the test.
 *
 * The /api firewall is stateless, so loginUser() only puts the token in the current container's token storage. The
 * test client reboots the kernel before every request after the first (and resets the services when reboot is off),
 * so without this the login lasted for one request only, and a test that made an anonymous request first was never
 * logged in at all. The login is replayed in each new container, with the user reloaded through the user provider
 * (so it is managed by that container's entity manager) and the roles of the original token.
 *
 * Cleared before each test by ResetTestLoginExtension.
 */
final class PersistentTestLoginTokenStorage implements TokenStorageInterface, ResetInterface
{
    private static ?TestBrowserToken $login = null;

    public function __construct(
        private readonly TokenStorageInterface $inner,
        private readonly UserProviderInterface $userProvider,
    ) {
    }

    public static function clear(): void
    {
        self::$login = null;
    }

    public function getToken(): ?TokenInterface
    {
        $token = $this->inner->getToken();
        if (null !== $token || null === self::$login) {
            return $token;
        }

        $user = $this->userProvider->refreshUser(self::$login->getUser());
        $token = new TestBrowserToken(self::$login->getRoleNames(), $user, self::$login->getFirewallName());
        $token->setAttributes(self::$login->getAttributes());
        $this->inner->setToken($token);

        return $token;
    }

    public function setToken(?TokenInterface $token): void
    {
        if ($token instanceof TestBrowserToken) {
            self::$login = $token;
        }
        $this->inner->setToken($token);
    }

    public function reset(): void
    {
        if ($this->inner instanceof ResetInterface) {
            $this->inner->reset();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use DateTimeImmutable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function max;

/**
 * Abuse guards on public routes that cost money (Paystack, Google) or write rows
 * (guest baskets, FAQ votes). Limits are in config/packages/rate_limiter.yaml and sit well
 * above what a real shopper does, so only scripts reach them. Over the limit the
 * route answers 429 {"error": "too_many_requests"} with a Retry-After header.
 *
 * Two passes, because of where the firewall (kernel.request priority 8) sits:
 *  - before it (priority 9): the Google sign-in routes, which the firewall answers
 *    itself, and routes keyed by IP only;
 *  - after it (priority 7): basket/add, keyed by user id when logged in so one
 *    shopper isn't throttled by others sharing their IP.
 */
final class RouteRateLimitListener
{
    /** Routes checked before the firewall, keyed by client IP. */
    private const BEFORE_AUTH_ROUTES = [
        'api_google_login' => 'google_login',
        'api_mobile_auth_google' => 'google_login',
        'app_paystack_verify_payment' => 'payment_verify',
        'app_paystack_abort_payment' => 'payment_abort',
        'app_guest_actionapp_guest_action_create_or_retrieve' => 'guest_basket',
        'app_faq_vote' => 'faq_vote',
    ];

    /** Routes checked after the firewall, keyed by user id, or IP for guests. */
    private const AFTER_AUTH_ROUTES = [
        'app_add_to_basket' => 'basket_add',
    ];

    /**
     * @var array<string, RateLimiterFactoryInterface>
     */
    private readonly array $limiters;

    public function __construct(
        private readonly Security $security,
        #[Autowire(service: 'limiter.google_login')] RateLimiterFactoryInterface $googleLogin,
        #[Autowire(service: 'limiter.payment_verify')] RateLimiterFactoryInterface $paymentVerify,
        #[Autowire(service: 'limiter.payment_abort')] RateLimiterFactoryInterface $paymentAbort,
        #[Autowire(service: 'limiter.guest_basket')] RateLimiterFactoryInterface $guestBasket,
        #[Autowire(service: 'limiter.basket_add')] RateLimiterFactoryInterface $basketAdd,
        #[Autowire(service: 'limiter.faq_vote')] RateLimiterFactoryInterface $faqVote,
    ) {
        $this->limiters = [
            'google_login' => $googleLogin,
            'payment_verify' => $paymentVerify,
            'payment_abort' => $paymentAbort,
            'guest_basket' => $guestBasket,
            'basket_add' => $basketAdd,
            'faq_vote' => $faqVote,
        ];
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 9)]
    public function beforeAuthentication(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $limiter = self::BEFORE_AUTH_ROUTES[(string) $request->attributes->get('_route')] ?? null;
        if (null === $limiter || !$event->isMainRequest() || $request->isMethod('OPTIONS')) {
            return;
        }

        $this->consume($event, $limiter, 'ip_' . self::clientIp($request));
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function afterAuthentication(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $limiter = self::AFTER_AUTH_ROUTES[(string) $request->attributes->get('_route')] ?? null;
        if (null === $limiter || !$event->isMainRequest() || $request->isMethod('OPTIONS')) {
            return;
        }

        $user = $this->security->getUser();
        $key = $user instanceof User ? 'user_' . $user->getId() : 'ip_' . self::clientIp($request);

        $this->consume($event, $limiter, $key);
    }

    /**
     * 429 response for a limiter that refused a request, shared with controllers
     * that throttle only part of a route (e.g. guest basket creation).
     */
    public static function tooManyRequests(DateTimeImmutable $retryAfter): JsonResponse
    {
        $seconds = max(1, $retryAfter->getTimestamp() - time());

        return new JsonResponse(
            ['error' => 'too_many_requests'],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $seconds],
        );
    }

    public static function clientIp(Request $request): string
    {
        return $request->getClientIp() ?? 'unknown';
    }

    private function consume(RequestEvent $event, string $limiter, string $key): void
    {
        $limit = $this->limiters[$limiter]->create($key)->consume();
        if (!$limit->isAccepted()) {
            $event->setResponse(self::tooManyRequests($limit->getRetryAfter()));
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\GoodwillCreditService;
use DomainException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function is_int;

use const DATE_ATOM;

final class AdminGoodwillCreditController extends AbstractController
{
    /**
     * POST /api/admin/customers/{id}/goodwill-credit { amount }
     * Gives the customer a good faith store credit of 2500, 5000, 7500 or 10000 and emails them.
     * 201 { amount, balance, createdAt }.
     * Errors: invalid_amount / invalid_input / invalid_json (400), customer_not_found (404),
     * not_a_customer (422, staff account), recent_goodwill_credit (409, one was given less than a minute ago).
     */
    #[Route('/api/admin/customers/{id}/goodwill-credit', name: 'app_admin_customer_goodwill_credit', requirements: ['id' => '\d+'], methods: ['POST'], priority: 1)]
    #[IsGranted('ROLE_ADMIN')]
    public function grant(int $id, Request $request, UserRepository $userRepository, GoodwillCreditService $goodwillCreditService): JsonResponse
    {
        $customer = $userRepository->find($id);
        if (!$customer instanceof User) {
            return $this->json(['error' => 'customer_not_found'], Response::HTTP_NOT_FOUND);
        }
        try {
            $amount = $request->toArray()['amount'] ?? null;
        } catch (JsonException) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }
        if (!is_int($amount)) {
            return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
        }
        $admin = $this->getUser();
        if (!$admin instanceof User) {
            return $this->json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $trail = $goodwillCreditService->grant($customer, $amount, $admin);
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage(), 'allowedAmounts' => GoodwillCreditService::AMOUNTS], Response::HTTP_BAD_REQUEST);
        } catch (DomainException $e) {
            $status = 'recent_goodwill_credit' === $e->getMessage() ? Response::HTTP_CONFLICT : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->json(['error' => $e->getMessage()], $status);
        }

        return $this->json([
            'amount' => $trail->getAmount(),
            'balance' => $trail->getBalanceAfter(),
            'createdAt' => $trail->getCreatedAt()?->format(DATE_ATOM),
        ], Response::HTTP_CREATED);
    }
}

<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CreditTrail;
use App\Entity\User;
use App\Message\GoodwillCreditMessage;
use App\Repository\CreditTrailRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use InvalidArgumentException;
use Symfony\Component\Messenger\MessageBusInterface;

use function in_array;

/**
 * Good faith store credit an admin gives a customer from the manager (a gesture after a late delivery,
 * a problem with an order…). Only a few fixed amounts are allowed. The credit is recorded in the credit
 * trail as "goodwill" with the admin, and the customer is emailed.
 */
final class GoodwillCreditService
{
    /** The amounts an admin can choose from, in whole currency units. */
    public const AMOUNTS = [2500, 5000, 7500, 10000];

    /** A second goodwill credit for the same customer within this many seconds is refused as a double submit. */
    public const DUPLICATE_WINDOW_SECONDS = 60;

    public function __construct(
        private StoreCreditService $storeCreditService,
        private CreditTrailRepository $creditTrailRepository,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws InvalidArgumentException invalid_amount: not one of AMOUNTS
     * @throws DomainException          not_a_customer: the user is staff; recent_goodwill_credit: one was just given
     */
    public function grant(User $customer, int $amount, User $admin): CreditTrail
    {
        if (!in_array($amount, self::AMOUNTS, true)) {
            throw new InvalidArgumentException('invalid_amount');
        }
        if (UserRepository::isStaff($customer)) {
            throw new DomainException('not_a_customer');
        }
        $since = new \DateTime(sprintf('-%d seconds', self::DUPLICATE_WINDOW_SECONDS));
        if ($this->creditTrailRepository->hasCreditSince($customer, CreditTrail::ACTION_GOODWILL, $since)) {
            throw new DomainException('recent_goodwill_credit');
        }

        $trail = $this->entityManager->wrapInTransaction(
            fn (): CreditTrail => $this->storeCreditService->addStoreCredit($customer, $amount, $admin, null, null, CreditTrail::ACTION_GOODWILL),
        );

        // After the commit, so the email never announces a credit that was rolled back.
        $this->messageBus->dispatch(new GoodwillCreditMessage((int) $customer->getId(), $amount, (int) $trail->getBalanceAfter()));

        return $trail;
    }
}

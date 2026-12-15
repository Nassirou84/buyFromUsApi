<?php
namespace App\Service;

use App\Entity\CreditTrail;
use App\Entity\Order;
use App\Entity\ProductReturn;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

class StoreCreditService
{

  public function __construct(
    private EntityManagerInterface $entityManagerInterface
  ) {
  }

  /**
   * Adds credit under a row lock on the user, so two concurrent credits can't both read
   * the same balance and overwrite each other. The user is reloaded from the database:
   * unflushed changes to that User are discarded. Joins the caller's transaction if any.
   */
  public function addStoreCredit(
    User $user,
    int $amount,
    ?User $creditedBy = null,
    ?ProductReturn $productReturn = null,
    ?string $orderUid = null,
    string $action = CreditTrail::ACTION_CREDIT,
  ): CreditTrail {
    return $this->entityManagerInterface->wrapInTransaction(function () use ($user, $amount, $creditedBy, $productReturn, $orderUid, $action): CreditTrail {
      $this->entityManagerInterface->refresh($user, LockMode::PESSIMISTIC_WRITE);

      $balanceAfter = ($user->getCreditBalance() ?? 0) + $amount;
      $user->setCreditBalance($balanceAfter);

      $creditTrail = new CreditTrail();
      $creditTrail->setCustomer($user);
      $creditTrail->setAmount($amount);
      $creditTrail->setCreatedAt(new \DateTime());
      $creditTrail->setAction($action);
      $creditTrail->setCreditedBy($creditedBy);
      $creditTrail->setProductReturn($productReturn);
      $creditTrail->setBalanceAfter($balanceAfter);
      $creditTrail->setOrderUid($orderUid);

      $this->entityManagerInterface->persist($creditTrail);
      $this->entityManagerInterface->persist($user);

      return $creditTrail;
    });
  }

  /**
   * Applies the customer's store credit to a new order: takes up to the order total
   * from the balance (under a row lock on the user, so two checkouts can't spend the
   * same credit), writes a `purchase` CreditTrail entry and sets
   * Order::storeCreditUsed. Returns the amount taken, 0 when the balance is empty.
   *
   * Joins the caller's transaction, so a failed order insert rolls the debit back.
   * The user is reloaded from the database: unflushed changes to it are discarded.
   */
  public function applyToOrder(User $user, Order $order): int
  {
    return $this->entityManagerInterface->wrapInTransaction(function () use ($user, $order): int {
      $this->entityManagerInterface->refresh($user, LockMode::PESSIMISTIC_WRITE);

      $balance = $user->getCreditBalance() ?? 0;
      // Credit is held in whole units; round the total up so a balance that covers
      // the order fully leaves nothing (not a fraction) for the payment provider.
      $amount = min($balance, (int) ceil((float) $order->getOrderPrice()));
      if ($amount <= 0) {
        return 0;
      }

      $balanceAfter = $balance - $amount;
      $user->setCreditBalance($balanceAfter);
      $order->setStoreCreditUsed($amount);

      $creditTrail = new CreditTrail();
      $creditTrail->setCustomer($user);
      $creditTrail->setAmount($amount);
      $creditTrail->setCreatedAt(new \DateTime());
      $creditTrail->setAction(CreditTrail::ACTION_DEBIT);
      $creditTrail->setBalanceAfter($balanceAfter);
      $creditTrail->setOrderUid($order->getUid());

      $this->entityManagerInterface->persist($creditTrail);
      $this->entityManagerInterface->persist($user);

      return $amount;
    });
  }

  /**
   * Gives back the store credit applied to an order that will never be paid
   * (checkout aborted, initialization failed, amount mismatch). Idempotent:
   * storeCreditUsed is reset to 0, so a second call does nothing. The caller
   * flushes (or runs this inside its own transaction).
   */
  public function releaseFromOrder(Order $order): void
  {
    $amount = $order->getStoreCreditUsed();
    $customer = $order->getCustomer();
    if ($amount <= 0 || !$customer instanceof User) {
      return;
    }

    $this->addStoreCredit($customer, $amount, null, null, $order->getUid());
    $order->setStoreCreditUsed(0);
    $this->entityManagerInterface->persist($order);
  }
}

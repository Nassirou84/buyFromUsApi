<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Basket;
use App\Entity\PromoCode;
use App\Repository\OrderRepository;
use App\Repository\PromoCodeRepository;
use App\Repository\PromoCodeUsageRepository;
use App\Service\PromoCodeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A promo code with no "applies to" restriction chosen by the admin (a general code) must
 * apply to every basket, not silently fail to discount anything.
 */
final class PromoCodeServiceTermsApplicableTest extends TestCase
{
    private function service(): PromoCodeService
    {
        return new PromoCodeService(
            $this->createStub(PromoCodeRepository::class),
            $this->createStub(PromoCodeUsageRepository::class),
            $this->createStub(OrderRepository::class),
            $this->createStub(EntityManagerInterface::class),
        );
    }

    public function testAGeneralPromoCodeWithNoTermsAppliesToEveryBasket(): void
    {
        $promoCode = (new PromoCode())->setCode('GENERAL10')->setDiscount('10');

        self::assertTrue($this->service()->termsApplicable($promoCode, new Basket()));
    }

    public function testApplyAllUsersStillAppliesToEveryBasket(): void
    {
        $promoCode = (new PromoCode())->setCode('ALL10')->setDiscount('10')->setTerms(PromoCode::APPLY_ALL_USERS);

        self::assertTrue($this->service()->termsApplicable($promoCode, new Basket()));
    }

    public function testAnUnrecognizedTermsValueIsNotApplicable(): void
    {
        $promoCode = (new PromoCode())->setCode('WEIRD10')->setDiscount('10')->setTerms('not_a_real_term');

        self::assertFalse($this->service()->termsApplicable($promoCode, new Basket()));
    }
}

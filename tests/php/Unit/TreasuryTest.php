<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Treasury;
use PHPUnit\Framework\TestCase;

/** Règles pures de la trésorerie : sens des montants, écart de caisse, compte d'un mode de paiement, catégories. */
final class TreasuryTest extends TestCase
{
    public function testSignedAmountFollowsTheDirection(): void
    {
        self::assertSame(150.5, Treasury::signed(Treasury::IN, 150.5));
        self::assertSame(-150.5, Treasury::signed(Treasury::OUT, 150.5));
        self::assertSame(-20.0, Treasury::signed(Treasury::TRANSFER_OUT, -20));
        self::assertSame(20.0, Treasury::signed(Treasury::TRANSFER_IN, 20));
        self::assertSame(0.33, Treasury::signed(Treasury::IN, 0.333));
    }

    public function testCashDifferenceIsCountedMinusExpected(): void
    {
        self::assertSame(-10.0, Treasury::difference(600, 590));
        self::assertSame(5.25, Treasury::difference(100, 105.25));
        self::assertSame(0.0, Treasury::difference(99.99, 99.99));
    }

    public function testPaymentMethodGoesToTheMatchingKindOfAccount(): void
    {
        self::assertSame('cash', Treasury::kindForMethod('cash'));
        self::assertSame('mobile', Treasury::kindForMethod('mobile'));
        self::assertSame('bank', Treasury::kindForMethod('bank'));
        self::assertSame('bank', Treasury::kindForMethod('cheque'));
        self::assertSame('cash', Treasury::kindForMethod('other'));
        self::assertSame('cash', Treasury::kindForMethod('inconnu'));
    }

    public function testCategoriesAreDistinctAndReservedOnesCannotBeEntered(): void
    {
        $all = Treasury::allCategories();
        self::assertSame(count($all), count(array_unique($all)));
        foreach ([Treasury::CUSTOMER_PAYMENT, Treasury::TRANSFER, Treasury::CASH_DIFFERENCE] as $reserved) {
            self::assertContains($reserved, $all);
            self::assertNotContains($reserved, Treasury::CATEGORIES[Treasury::IN]);
            self::assertNotContains($reserved, Treasury::CATEGORIES[Treasury::OUT]);
        }
        self::assertSame([], array_intersect(Treasury::CATEGORIES[Treasury::IN], Treasury::CATEGORIES[Treasury::OUT]));
    }

    public function testDenominationCountKeepsKnownNotesOnly(): void
    {
        [$kept, $total] = Treasury::countDenominations(['20000' => '2', 10000 => 0, '500' => '3', '50' => 'abc', '7' => '9', '1' => '-4'], 'CDF');
        self::assertSame([20000 => 2, 500 => 3], $kept);
        self::assertSame(41500.0, $total);
        self::assertSame([[], 0.0], Treasury::countDenominations([], 'USD'));
        // Dollar : billets et pièces ; 3 × 0,25 + 2 × 0,10 + 1 × 20 = 20,95. Le billet de 20 000 n'existe pas en dollars.
        [$usd, $sum] = Treasury::countDenominations(['0.25' => '3', '0.1' => '2', '20' => '1', '20000' => '5'], 'usd');
        self::assertSame(['20' => 1, '0.25' => 3, '0.1' => 2], $usd);
        self::assertSame(20.95, $sum);
        self::assertSame(Treasury::DENOMINATIONS['USD'], Treasury::denominations('XYZ'), 'Devise inconnue : grille du dollar');
    }

    public function testNextMonthlyDueDateKeepsTheDayOrUsesTheMonthEnd(): void
    {
        self::assertSame('2027-01-15', Treasury::nextMonth('2026-12-15'));
        self::assertSame('2027-02-28', Treasury::nextMonth('2027-01-31'));
        self::assertSame('2028-02-29', Treasury::nextMonth('2028-01-31'));
        self::assertSame('2026-05-30', Treasury::nextMonth('2026-04-30'));
    }
}

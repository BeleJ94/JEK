<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Demand;
use PHPUnit\Framework\TestCase;

final class DemandTest extends TestCase
{
    private static function row(string $name, float $sold, float $previous = 0): array
    {
        return ['name' => $name, 'sold' => $sold, 'previous' => $previous];
    }

    public function testAbcClassesFollow80_15_5(): void
    {
        // Total 100 : A=50 (0→50 %), B=25 (50→75 %), C=10 (75→85 %, commence sous 80 % : forte),
        // D=8 (85→93 % : moyenne), E=5 (93→98 % : moyenne), F=2 (98→100 % : faible), G=0 (faible).
        $rows = Demand::rank([
            self::row('E', 5), self::row('A', 50), self::row('G', 0), self::row('C', 10),
            self::row('B', 25), self::row('F', 2), self::row('D', 8),
        ]);

        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_column($rows, 'name'));
        self::assertSame([1, 2, 3, 4, 5, 6, 7], array_column($rows, 'rank'));
        self::assertSame(['high', 'high', 'high', 'medium', 'medium', 'low', 'low'], array_column($rows, 'class'));
        self::assertSame(50.0, $rows[0]['share']);
    }

    public function testNoSalesAtAllIsLowDemand(): void
    {
        $rows = Demand::rank([self::row('A', 0), self::row('B', 0)]);

        self::assertSame(['low', 'low'], array_column($rows, 'class'));
        self::assertSame([0.0, 0.0], array_column($rows, 'share'));
    }

    public function testTrend(): void
    {
        self::assertSame([50.0, Demand::UP], Demand::trend(15, 10));
        self::assertSame([-50.0, Demand::DOWN], Demand::trend(5, 10));
        self::assertSame([10.0, Demand::STABLE], Demand::trend(11, 10));
        self::assertSame([null, Demand::NEW], Demand::trend(4, 0));
        self::assertSame([null, Demand::NONE], Demand::trend(0, 0));
    }
}

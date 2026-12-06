<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\BundlePairing;
use PHPUnit\Framework\TestCase;

class BundlePairingTest extends TestCase
{
    private const int MAIN = 1;
    private const int CANDIDATE = 2;
    private const int OTHER_MAIN = 3;

    private static function line(int $amount = 1, float $unitPrice = 100.0, bool $eligible = true): array
    {
        return ['amount' => $amount, 'unitPrice' => $unitPrice, 'eligible' => $eligible];
    }

    private static function pair(int $main, int $candidate, int $percent = 10, ?int $ruleId = null): array
    {
        return ['main' => $main, 'candidate' => $candidate, 'percent' => $percent, 'ruleId' => $ruleId];
    }

    private static function cover(int $main, int $percent, int $units, ?int $ruleId = null): array
    {
        return ['mainId' => $main, 'percent' => $percent, 'units' => $units, 'ruleId' => $ruleId];
    }

    public function testPairGivesDiscountToCandidate(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 10, 7)]
        );

        $this->assertSame([self::CANDIDATE => [self::cover(self::MAIN, 10, 1, 7)]], $result);
    }

    public function testMainRemovedDropsDiscount(): void
    {
        $this->assertSame([], BundlePairing::compute(
            [self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE)]
        ));
    }

    public function testPartialCoverageAveragesPerUnit(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(2, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE)]
        );

        $this->assertSame([self::cover(self::MAIN, 10, 1)], $result[self::CANDIDATE]);
    }

    /**
     * Рішення власника 06.12: строго по парах. Кожен основний покриває стільки одиниць, скільки
     * його самого, зі своїм відсотком; одиниці кандидата розподіляються від найбільшого відсотка.
     */
    public function testEachMainCoversItsOwnQuantityWithItsOwnPercent(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::OTHER_MAIN => self::line(5, 500.0), self::CANDIDATE => self::line(6, 400.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 30, 1), self::pair(self::OTHER_MAIN, self::CANDIDATE, 10, 2)]
        );

        $this->assertSame([self::cover(self::MAIN, 30, 1, 1), self::cover(self::OTHER_MAIN, 10, 5, 2)], $result[self::CANDIDATE]);
    }

    public function testHighestPercentTakesUnitsFirst(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(5, 500.0), self::OTHER_MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(2, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 5, 1), self::pair(self::OTHER_MAIN, self::CANDIDATE, 15, null)]
        );

        $this->assertSame([self::cover(self::OTHER_MAIN, 15, 1), self::cover(self::MAIN, 5, 1, 1)], $result[self::CANDIDATE]);
    }

    public function testMainsBeyondCandidateUnitsCoverNothing(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::OTHER_MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 5, 1), self::pair(self::OTHER_MAIN, self::CANDIDATE, 15, null)]
        );

        $this->assertSame([self::cover(self::OTHER_MAIN, 15, 1)], $result[self::CANDIDATE]);
    }

    /** Рівні відсотки: першим покриває основний з меншим id, тож вибір не залежить від порядку пар. */
    public function testEqualPercentsSmallerMainFirst(): void
    {
        $lines = [self::MAIN => self::line(1, 500.0), self::OTHER_MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0)];
        $pairs = [self::pair(self::OTHER_MAIN, self::CANDIDATE, 10, 2), self::pair(self::MAIN, self::CANDIDATE, 10, 1)];

        $this->assertSame([self::cover(self::MAIN, 10, 1, 1)], BundlePairing::compute($lines, $pairs)[self::CANDIDATE]);
        $this->assertSame([self::cover(self::MAIN, 10, 1, 1)], BundlePairing::compute($lines, array_reverse($pairs))[self::CANDIDATE]);
    }

    public function testMutualPairOnlyCheaperDiscounted(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 10), self::pair(self::CANDIDATE, self::MAIN, 20)]
        );

        $this->assertSame([self::CANDIDATE], array_keys($result));
    }

    public function testMutualPairWithEqualPricesDiscountsSmallerId(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 380.0), self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE), self::pair(self::CANDIDATE, self::MAIN)]
        );

        $this->assertSame([self::MAIN], array_keys($result));
    }

    /** Дешевший у Promo знижки набору не отримає, тож подвійної знижки немає і дорожчий її не втрачає. */
    public function testMutualPairWithIneligibleCheaperDiscountsDearer(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0, false)],
            [self::pair(self::MAIN, self::CANDIDATE), self::pair(self::CANDIDATE, self::MAIN)]
        );

        $this->assertSame([self::MAIN], array_keys($result));
    }

    /**
     * Направлений цикл A→B→C→A: як у взаємній парі, найдорожчий лишається за повною ціною,
     * інакше в кошику немає основного без знижки.
     */
    public function testCycleKeepsMostExpensiveAtFullPrice(): void
    {
        $a = 11;
        $b = 12;
        $c = 13;
        $result = BundlePairing::compute(
            [$a => self::line(1, 300.0), $b => self::line(1, 200.0), $c => self::line(1, 100.0)],
            [self::pair($a, $b), self::pair($b, $c), self::pair($c, $a)]
        );

        $this->assertSame([$b => [self::cover($a, 10, 1)], $c => [self::cover($b, 10, 1)]], $result);
    }

    /** Після найдорожчого в компоненті лишився взаємний цикл — його розриває той самий принцип. */
    public function testNestedCyclesCutUntilNoneLeft(): void
    {
        $a = 11;
        $b = 12;
        $c = 13;
        $result = BundlePairing::compute(
            [$a => self::line(1, 100.0), $b => self::line(1, 200.0), $c => self::line(1, 300.0)],
            [self::pair($a, $b), self::pair($b, $a), self::pair($b, $c), self::pair($c, $b)]
        );

        $this->assertSame([$a => [self::cover($b, 10, 1)], $b => [self::cover($c, 10, 1)]], $result);
    }

    /** Цикл, у якому один товар у Promo: він знижки набору не отримує, цикл уже розірвано. */
    public function testCycleWithIneligibleMemberDiscountsTheRest(): void
    {
        $a = 11;
        $b = 12;
        $c = 13;
        $result = BundlePairing::compute(
            [$a => self::line(1, 300.0), $b => self::line(1, 200.0), $c => self::line(1, 100.0, false)],
            [self::pair($a, $b), self::pair($b, $c), self::pair($c, $a)]
        );

        $this->assertSame([$a => [self::cover($c, 10, 1)], $b => [self::cover($a, 10, 1)]], $result);
    }

    public function testPromoLineNeverGetsBundle(): void
    {
        $this->assertSame([], BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0, false)],
            [self::pair(self::MAIN, self::CANDIDATE)]
        ));
    }

    /** Основний з акцією Promo лишається в кошику справжньою покупкою і покриває кандидата. */
    public function testPromoMainStillCovers(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0, false), self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE)]
        );

        $this->assertSame([self::CANDIDATE], array_keys($result));
    }

    public function testHiddenCandidateInCartNoDiscount(): void
    {
        $this->assertSame([], BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0, false)],
            [self::pair(self::MAIN, self::CANDIDATE, 25)]
        ));
    }

    public function testZeroPercentSkipped(): void
    {
        $this->assertSame([], BundlePairing::compute(
            [self::MAIN => self::line(1, 500.0), self::CANDIDATE => self::line(1, 380.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 0)]
        ));
    }

    /** Нульова пара не перебиває ненульову і не блокує взаємну. */
    public function testZeroPercentMutualDoesNotBlock(): void
    {
        $result = BundlePairing::compute(
            [self::MAIN => self::line(1, 380.0), self::CANDIDATE => self::line(1, 500.0)],
            [self::pair(self::MAIN, self::CANDIDATE, 10), self::pair(self::CANDIDATE, self::MAIN, 0)]
        );

        $this->assertSame([self::CANDIDATE], array_keys($result));
    }

    public function testProductIsNeverItsOwnMain(): void
    {
        $this->assertSame([], BundlePairing::compute(
            [self::CANDIDATE => self::line(2, 380.0)],
            [self::pair(self::CANDIDATE, self::CANDIDATE)]
        ));
    }
}

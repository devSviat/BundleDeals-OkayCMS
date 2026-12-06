<?php

namespace Tests\Modules\Sviat\BundleDeals;

use Okay\Core\Money;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;
use PHPUnit\Framework\TestCase;

class ShownPriceTest extends TestCase
{
    private mixed $previousCurrency = null;

    protected function setUp(): void
    {
        $this->previousCurrency = new \ReflectionProperty(Money::class, 'currentCurrency')->getValue();
    }

    protected function tearDown(): void
    {
        new \ReflectionProperty(Money::class, 'currentCurrency')->setValue(null, $this->previousCurrency);
    }

    private function shownPrice(float $rateFrom, float $rateTo, int $cents): ShownPrice
    {
        $money = new \ReflectionClass(Money::class)->newInstanceWithoutConstructor();
        $money->configure(',', ' ');
        new \ReflectionProperty(Money::class, 'currentCurrency')->setValue(null, (object) [
            'id' => 1,
            'rate_from' => $rateFrom,
            'rate_to' => $rateTo,
            'cents' => $cents,
        ]);

        return new ShownPrice($money);
    }

    public function testDifferenceOfShownPricesAddsUp(): void
    {
        $shown = $this->shownPrice(1, 1, 0);

        // 2674,4 і 2641,6 видно як 2 674 і 2 642, тож економія 32, а не round(32,8) = 33.
        $this->assertSame('32', $shown->difference(2674.4, 2641.6));
        $this->assertSame('3', $shown->difference(33.4, 29.6));
        $this->assertSame('1 000', $shown->difference(1500.0, 500.0));
    }

    public function testDifferenceInAnotherCurrencyWithCents(): void
    {
        $shown = $this->shownPrice(1, 40, 2);

        // 100 ₴ = 2,50; 33 ₴ = 0,825 → 0,83; різниця 1,67.
        $this->assertSame('1,67', $shown->difference(100.0, 33.0));
    }

    /** Різниця, менша за точність показу, — це «Економія 0 ₴»; такий рядок ховаємо. */
    public function testDiffersOnlyWhenShownPricesDiffer(): void
    {
        $shown = $this->shownPrice(1, 1, 0);

        $this->assertFalse($shown->differs(380.0, 379.6), '380 і 379,6 видно однаково');
        $this->assertFalse($shown->differs(100.0, 100.0));
        $this->assertTrue($shown->differs(380.0, 342.0));
        $this->assertTrue($shown->differs(33.4, 29.6));

        $this->assertTrue($this->shownPrice(1, 1, 2)->differs(380.0, 379.6), 'з копійками різницю видно');
    }
}

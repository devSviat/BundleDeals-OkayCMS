<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use PHPUnit\Framework\TestCase;

class BundlePriceTest extends TestCase
{
    public function testRoundingAndPartial(): void
    {
        $this->assertSame(38.0, BundlePrice::discount(380, 10, 1, 2));
        $this->assertSame(19.0, BundlePrice::discount(380, 10, 2, 2), 'покрито 1 з 2 — знижка усереднюється на одиницю');
        $this->assertSame(0.0, BundlePrice::discount(380, 0, 1, 2));
        $this->assertSame(4.17, BundlePrice::discount(124.99, 10, 3, 2), 'округлення до копійок');
    }

    /**
     * Округлюється ціна, а знижка — різниця: ціна одиниці в кошику вже така, яку замовлення
     * запише в гривнях, тож сума кошика = сума замовлення = сума до сплати.
     */
    public function testPriceRoundedToMainCurrencyPrecision(): void
    {
        $this->assertSame(38.0, BundlePrice::discount(379, 10, 1, 0), '341,1 → 341');
        $this->assertSame(24.0, BundlePrice::discount(245, 10, 1, 0), '220,5 → 221');
        $this->assertSame(13.0, BundlePrice::discount(379, 10, 3, 0), '1 з 3: 366,37 → 366');
        $this->assertSame(37.9, BundlePrice::discount(379, 10, 1, 2));
        $this->assertSame(12.63, BundlePrice::discount(379, 10, 3, 2));
    }

    public function testNoDiscountWithoutPercentOrAmount(): void
    {
        $this->assertSame(0.0, BundlePrice::discount(380, 10, 0, 2));
        $this->assertSame(0.0, BundlePrice::discount(380, -10, 1, 2));
        $this->assertSame(0.0, BundlePrice::discount(0, 10, 1, 2));
    }
}

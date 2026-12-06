<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\CheaperOnly;
use PHPUnit\Framework\TestCase;

class CheaperOnlyTest extends TestCase
{
    public function testEqualPriceIsNotPricier(): void
    {
        $this->assertTrue(CheaperOnly::allows(500.0, 500.0));
        $this->assertFalse(CheaperOnly::allows(500.01, 500.0));
    }

    /** Варіанти основного, з якими пропозиція ще дешевша; ціни з getList — до копійок. */
    public function testMainVariantsHoldingTheOffer(): void
    {
        $this->assertSame([2, 3], CheaperOnly::mainVariantsHolding([1 => 399.99, 2 => 400.0, 3 => 400.004], 400.0));
        $this->assertSame([], CheaperOnly::mainVariantsHolding([1 => 100.0], 400.0));
    }

    public function testCanEverHoldComparesCheapestOfferWithDearestMain(): void
    {
        $this->assertTrue(CheaperOnly::canEverHold(['min' => 250.0, 'max' => 400.0], ['min' => 100.0, 'max' => 300.0]));
        $this->assertFalse(CheaperOnly::canEverHold(['min' => 400.0, 'max' => 400.0], ['min' => 100.0, 'max' => 300.0]));
        $this->assertTrue(CheaperOnly::canEverHold(null, ['min' => 100.0, 'max' => 300.0]), 'без ціни — перевірить показ');
        $this->assertTrue(CheaperOnly::canEverHold(['min' => 400.0, 'max' => 400.0], null));
    }
}

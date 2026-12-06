<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\Money;

final readonly class ShownPrice
{
    public function __construct(private Money $money)
    {
    }

    /**
     * «Було − стало» у поточній валюті з форматуванням |convert. Рахуємо від уже округлених цін,
     * щоб показані «було», «стало» й різниця завжди сходилися.
     */
    public function difference(float $from, float $to): string
    {
        $shown = (float) $this->money->convert($from, null, false) - (float) $this->money->convert($to, null, false);
        // Назад в основну валюту без округлення: тоді convert лише відформатує різницю, а не перерахує її.
        $inMainCurrency = (float) $this->money->convert($shown, null, false, true, 12);

        return $this->money->convert($inMainCurrency);
    }

    /** Чи відрізняються ціни так, як їх видно після |convert: менша різниця дала б «Економія 0 ₴». */
    public function differs(float $from, float $to): bool
    {
        return (float) $this->money->convert($from, null, false) !== (float) $this->money->convert($to, null, false);
    }
}

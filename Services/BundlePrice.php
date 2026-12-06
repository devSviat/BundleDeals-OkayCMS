<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\EntityFactory;
use Okay\Entities\CurrenciesEntity;

/**
 * Єдина формула знижки набору для блоку на сторінці товару й для кошика, щоб обіцяна ціна
 * збігалася з тією, що порахує кошик, запише замовлення й спише оплата.
 */
final class BundlePrice
{
    private ?int $precision = null;

    public function __construct(private readonly EntityFactory $entityFactory)
    {
    }

    /** Ціна одиниці з блоку: одна одиниця, повністю покрита основним. */
    public function offerPrice(float $unitPrice, int $percent): float
    {
        return round($unitPrice - $this->unitDiscount($unitPrice, $percent, 1), $this->precision());
    }

    /** {@see discount} у точності основної валюти магазину. */
    public function unitDiscount(float $unitPrice, int $percentUnits, int $amount): float
    {
        return self::discount($unitPrice, $percentUnits, $amount, $this->precision());
    }

    /**
     * Знижка на одну одиницю позиції. Ядро множить знижку одиниці на кількість, тому при
     * частковому покритті її усереднюємо. Округлюється ціна, а не знижка: замовлення пише ціну
     * позиції в точності основної валюти й рахує суму з неї (як Promo), тож кошик рахує з тієї самої.
     *
     * @param int $percentUnits сума «відсоток × покриті одиниці» за всіма основними; не більша
     *        за відсоток × $amount
     * @param int $precision знаків після коми основної валюти (cents)
     */
    public static function discount(float $unitPrice, int $percentUnits, int $amount, int $precision): float
    {
        if ($unitPrice <= 0 || $percentUnits <= 0 || $amount <= 0) {
            return 0.0;
        }
        $after = round($unitPrice * (1 - $percentUnits / (100 * $amount)), $precision);

        // Ціна варіанта в іншій валюті після перерахунку має копійки й у гривневому магазині:
        // різницю не округлюємо до $precision, інакше ціна після знижки їх зберегла б.
        return round($unitPrice - $after, max(2, $precision));
    }

    private function precision(): int
    {
        return $this->precision ??= max(0, (int) ($this->entityFactory->get(CurrenciesEntity::class)->getMainCurrency()->cents ?? 2));
    }
}

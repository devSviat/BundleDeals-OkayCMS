<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

/**
 * Налаштування «лише дешевші»: пропозиція не дорожча за основний товар. Обидві ціни — до акцій
 * Promo в основній валюті: у кошику undiscounted_price, на вітрині й у перевірці — ціна варіанта
 * з бази. Блок, перевірка в адмінці й кошик питають це правило, тож показ не розходиться з кошиком.
 */
final class CheaperOnly
{
    public static function allows(float $candidatePrice, float $mainPrice): bool
    {
        return $candidatePrice <= $mainPrice;
    }

    /**
     * Найвища ціна основного, з якою пропозиція ще проходить «лише дешевші»: ціна найдорожчого варіанта.
     * Блок і перевірка відсіюють за нею, як і перерахунок у canEverHold; решту варіантів розбирає
     * mainVariantsHolding.
     *
     * @param array<int, float> $mainPrices id варіанта → ціна до акцій
     */
    public static function ceiling(array $mainPrices): float
    {
        return $mainPrices === [] ? 0.0 : round(max($mainPrices), 2);
    }

    /**
     * Чи може пропозиція колись пройти «лише дешевші» хоч з одним варіантом основного: її
     * найдешевший варіант не дорожчий за найдорожчий варіант основного. Без цін (null) — може:
     * показ перевірить сам.
     *
     * @param ?array{min: float, max: float} $candidatePrices
     * @param ?array{min: float, max: float} $mainPrices
     */
    public static function canEverHold(?array $candidatePrices, ?array $mainPrices): bool
    {
        return $candidatePrices === null || $mainPrices === null || self::allows($candidatePrices['min'], $mainPrices['max']);
    }

    /**
     * Варіанти основного, з якими пропозиція за $offerPrice ще дешевша. Ціни тут із getList, тож
     * округлюємо до копійок, як вітрина округлює ціни з бази.
     *
     * @param array<int, float> $mainPrices id варіанта → ціна до акцій
     * @return int[]
     */
    public static function mainVariantsHolding(array $mainPrices, float $offerPrice): array
    {
        $ids = [];
        foreach ($mainPrices as $variantId => $price) {
            if (self::allows(round($offerPrice, 2), round($price, 2))) {
                $ids[] = (int) $variantId;
            }
        }

        return $ids;
    }
}

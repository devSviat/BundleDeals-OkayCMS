<?php

namespace Okay\Modules\Sviat\BundleDeals\Helpers;

use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CheaperOnly;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;

class BundleOffersHelper
{
    public function __construct(
        private readonly StoredCandidates $storedCandidates,
        private readonly ProductsHelper $productsHelper,
        private readonly BundleSettings $settings,
        private readonly PromoCampaigns $promoCampaigns,
        private readonly BundlePrice $bundlePrice,
    ) {
    }

    /**
     * Пропозиції блоку «Разом дешевше» для сторінки товару. Ціни й наявність читаються наживо:
     * таблиця кандидатів може пам'ятати товари, які відтоді сховали, видалили чи розпродали.
     *
     * Кожна пропозиція — товар з ProductsHelper::getList з полями bundle_percent, bundle_price
     * (ціна першого варіанта зі знижкою набору), bundle_universal (з правила, що не перевіряє
     * сумісність) і bundle_main_variant_ids: варіанти основного через кому, з якими кошик дасть
     * цю ціну, або null, коли підходить будь-який.
     *
     * $ignoreDisabled — для перевірки в адмінці: показати, що побачать покупці, ще до ввімкнення модуля.
     *
     * @return array{offers: object[]}
     */
    public function forProduct(object $product, bool $ignoreDisabled = false): array
    {
        $result = ['offers' => []];

        // Кошик без знижки набору поруч із Promo (CartBundleDiscounts) — блок її теж не обіцяє.
        if ((!$ignoreDisabled && !$this->settings->enabled()) || empty($product->id) || empty($product->variant->id)
            || !$this->promoCampaigns->promoHasCartContract()) {
            return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
        }

        $mainPrices = $this->settings->cheaperOnly() ? $this->mainPrices($product) : null;
        $candidates = $this->liveCandidates((int) $product->id, $mainPrices);
        if ($candidates === []) {
            return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
        }

        // Які товари в акції Promo, щоразу питаємо наживо: область дії акції змінюється й без скидання
        // тегів кешу (зв'язки товару з категоріями пишуться повз сутність), а кошик поруч з акцією
        // знижки набору не дасть. Без кешу блок довший на 1,9 мс p50 (замір 06.12.2026).
        foreach ($this->loadOffers($candidates, $this->settings->showLimit(), $mainPrices) as $offer) {
            $percent = $candidates[(int) $offer->id]['percent'];
            $offer->bundle_percent = $percent;
            $offer->bundle_universal = $candidates[(int) $offer->id]['universal'];
            $offer->bundle_price = $this->bundlePrice->offerPrice((float) $offer->variant->price, $percent);
            $result['offers'][] = $offer;
        }

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    public function showLimit(): int
    {
        return $this->settings->showLimit();
    }

    /**
     * Пропозиції, які блок показує з варіантом основного $mainVariantId: перші $showLimit з тих, що
     * цей варіант тримає за «лише дешевшими» (bundle_main_variant_ids null — усі). Те саме рахує JS
     * під час зміни варіанта.
     *
     * @param object[] $offers результат forProduct()
     * @return object[]
     */
    public static function shownFor(array $offers, int $mainVariantId, int $showLimit): array
    {
        $fitting = array_filter(
            $offers,
            static fn(object $offer): bool => $offer->bundle_main_variant_ids === null
                || in_array((string) $mainVariantId, explode(',', (string) $offer->bundle_main_variant_ids), true)
        );

        return array_values(array_slice($fitting, 0, $showLimit));
    }

    /**
     * Товари пропозицій без акцій Promo в порядку позиції: по $showLimit на кожен варіант основного,
     * якщо діє «лише дешевші» ($mainPrices), інакше $showLimit усього. Найдорожче тут — Promo, що на
     * кожен товар списку визначає його акції; тому getList порціями (nextChunk), а наступна — лише
     * поки якомусь варіанту бракує пропозицій і є кандидат, що його тримає.
     *
     * Ціна — з живого варіанта, а не зі списку товарів: Redis кешує список, і запис ціни повз Entity
     * (SQL, імпорт) там не видно до кінця строку, а кошик рахує від живої. Інший перший варіант, ніж
     * наживо, — список застарів; таку пропозицію не показуємо.
     *
     * @param array<int, array{percent: int, variant: int, price: string, universal: bool}> $candidates у порядку позиції
     * @param ?array<int, float> $mainPrices
     * @return object[] з bundle_main_variant_ids
     */
    private function loadOffers(array $candidates, int $showLimit, ?array $mainPrices): array
    {
        $holding = [];
        foreach ($candidates as $id => $candidate) {
            $holding[$id] = $mainPrices === null ? [0] : CheaperOnly::mainVariantsHolding($mainPrices, (float) $candidate['price']);
        }
        $shown = array_fill_keys($mainPrices === null ? [0] : array_keys($mainPrices), 0);
        $pending = array_keys($candidates);
        $offers = [];
        while (($chunk = self::nextChunk($pending, $holding, $shown, $showLimit)) !== []) {
            $products = $this->productsHelper->getList(['id' => $chunk]);
            $inPromo = $this->promoCampaigns->inPromo($products);
            foreach ($chunk as $id) {
                $offer = $products[$id] ?? null;
                if ($offer === null || empty($offer->variant) || isset($inPromo[$id]) || (int) $offer->variant->id !== $candidates[$id]['variant']) {
                    continue;
                }
                if (!self::isNeeded($holding[$id], $shown, $showLimit)) {
                    continue;
                }
                foreach ($holding[$id] as $variantId) {
                    $shown[$variantId]++;
                }
                $offer->variant->price = (float) $candidates[$id]['price'];
                $offer->bundle_main_variant_ids = $mainPrices === null ? null : implode(',', $holding[$id]);
                $offers[] = $offer;
            }
        }

        return $offers;
    }

    /**
     * Наступна порція getList із $pending: кандидати в порядку позиції, доки блок наповнився б, якби
     * жоден не випав через Promo, але не менше $showLimit, щоб порцій не було більше, ніж частинами
     * по $showLimit. Кандидата, якого не тримає жоден варіант, що недобрав, викидаємо назавжди:
     * лічильники лише ростуть. Решту не пропускаємо, навіть якщо порція наповнилася б без неї: її
     * знадобиться, коли раніший випаде, а порядок показу — порядок позиції.
     *
     * @param int[] $pending
     * @param array<int, int[]> $holding id кандидата → варіанти основного, що його тримають
     * @param array<int, int> $shown варіант → скільки пропозицій уже показано
     * @return int[]
     */
    private static function nextChunk(array &$pending, array $holding, array $shown, int $showLimit): array
    {
        $chunk = [];
        $expected = $shown;
        while ($pending !== [] && (min($expected) < $showLimit || count($chunk) < $showLimit)) {
            $id = array_shift($pending);
            if (!self::isNeeded($holding[$id], $shown, $showLimit)) {
                continue;
            }
            $chunk[] = $id;
            foreach ($holding[$id] as $variantId) {
                $expected[$variantId]++;
            }
        }

        return $chunk;
    }

    /**
     * @param int[] $holding
     * @param array<int, int> $shown
     */
    private static function isNeeded(array $holding, array $shown, int $showLimit): bool
    {
        foreach ($holding as $variantId) {
            if ($shown[$variantId] < $showLimit) {
                return true;
            }
        }

        return false;
    }

    /**
     * Кандидати, яких можна показати зараз (StoredCandidates::rejection). Беремо всі збережені, а не
     * showLimit: частину ще відкине фільтр акцій Promo.
     *
     * @param ?array<int, float> $mainPrices ціни варіантів основного для «лише дешевші»; null — налаштування вимкнене
     * @return array<int, array{percent: int, variant: int, price: string, universal: bool}> id кандидата → дані, у порядку позиції
     */
    private function liveCandidates(int $productId, ?array $mainPrices): array
    {
        $ceiling = $mainPrices === null ? null : CheaperOnly::ceiling($mainPrices);
        $candidates = [];
        foreach ($this->storedCandidates->forMain($productId) as $id => $row) {
            if (StoredCandidates::rejection($row, $ceiling) === null) {
                $candidates[$id] = ['percent' => $row->percent, 'variant' => (int) $row->variant_id, 'price' => (string) $row->price, 'universal' => $row->universal];
            }
        }

        return $candidates;
    }

    /**
     * Ціни до акцій Promo тих варіантів основного, які можна купити (у наявності, як вважає блок).
     * «Лише дешевші» кошик перевіряє за купленим варіантом, тож пропозиція лишається, якщо її тримає
     * хоч один такий варіант, а JS ховає її, поки обрано дешевший. Розпроданий варіант не купиш, і
     * межу він не розширює. Розпродано все — усі варіанти: блоку тоді й так немає.
     *
     * @return array<int, float> id варіанта → ціна
     */
    public function mainPrices(object $product): array
    {
        $all = $buyable = [];
        foreach ((array) ($product->variants ?? [$product->variant]) as $variant) {
            $all[(int) $variant->id] = $this->promoCampaigns->basePrice($variant);
            if ((int) ($variant->stock ?? 0) > 0) {
                $buyable[(int) $variant->id] = $all[(int) $variant->id];
            }
        }

        return $buyable !== [] ? $buyable : $all;
    }
}

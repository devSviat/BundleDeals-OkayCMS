<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\EntityFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Psr\Log\LoggerInterface;

/**
 * Знижка набору в кошику. Виводиться лише з вмісту кошика й таблиці кандидатів, не з даних
 * запиту; одне джерело і для знижки позицій, і для позначки в замовленні, тож позначка не може
 * розійтися з тим, що отримав покупець.
 */
final class CartBundleDiscounts
{
    public const string SIGN = 'sviat_bundle';

    private bool $contractWarned = false;

    public function __construct(
        private readonly BundleSettings $settings,
        private readonly EntityFactory $entityFactory,
        private readonly BundlePrice $bundlePrice,
        private readonly PromoCampaigns $promoCampaigns,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Знижка на одиницю кожної позиції-кандидата. Покриття кожного основного розподіляється між
     * позиціями товару; позиція дорожча за стелю «лише дешевші» свого основного його покриття не
     * бере. mainId, percent і ruleId — основного з найбільшим відсотком серед тих, що покрили
     * позицію: від нього назва знижки й рядок звіту.
     *
     * @return array<int|string, array{value: float, mainId: int, percent: int, ruleId: ?int}> ключ позиції в $cart->purchases
     */
    public function perPurchase(Cart $cart): array
    {
        $covers = $this->forCart($cart);
        if ($covers === []) {
            return [];
        }

        $result = [];
        foreach (self::dearestFirst($cart->purchases) as $key) {
            $purchase = $cart->purchases[$key];
            $productId = (int) $purchase->product_id;
            if (!isset($covers[$productId]) || !self::isLive($purchase)) {
                continue;
            }
            $price = (float) $purchase->undiscounted_price;
            $amount = (int) $purchase->amount;
            $left = $amount;
            $percentUnits = 0;
            $top = null;
            foreach ($covers[$productId] as $i => $cover) {
                if ($left <= 0) {
                    break;
                }
                if ($cover['units'] <= 0 || ($cover['priceCap'] !== null && $price > $cover['priceCap'])) {
                    continue;
                }
                $units = min($cover['units'], $left);
                $covers[$productId][$i]['units'] -= $units;
                $left -= $units;
                $percentUnits += $cover['percent'] * $units;
                $top ??= $cover;
            }

            $value = $this->bundlePrice->unitDiscount($price, $percentUnits, $amount);
            if ($top !== null && $value > 0) {
                $result[$key] = ['value' => $value, 'mainId' => $top['mainId'], 'percent' => $top['percent'], 'ruleId' => $top['ruleId']];
            }
        }

        // У порядку кошика.
        return array_replace(array_intersect_key($cart->purchases, $result), $result);
    }

    /**
     * Ключі позицій від найдорожчої одиниці (при рівних — менший variant_id, потім ключ), щоб розподіл
     * не залежав від порядку кошика. Стелі «лише дешевші» вкладені: основний, що покриває дорожчу
     * одиницю, покриває й дешевшу. Тож дорожча позиція бере найбільший відсоток, який їй дозволено,
     * а дешевшим лишаються основні з нижчою стелею, яких дорожча взяти й не могла.
     *
     * @param Purchase[] $purchases
     * @return list<int|string>
     */
    private static function dearestFirst(array $purchases): array
    {
        $keys = array_keys($purchases);
        usort($keys, static fn(int|string $a, int|string $b): int => [
            -(float) $purchases[$a]->undiscounted_price, (int) $purchases[$a]->variant_id, (string) $a,
        ] <=> [
            -(float) $purchases[$b]->undiscounted_price, (int) $purchases[$b]->variant_id, (string) $b,
        ]);

        return $keys;
    }

    /**
     * Покриття кожного товару-кандидата в кошику від його основних ({@see BundlePairing::compute}).
     *
     * priceCap — за «лише дешевші» найбільша ціна одиниці, яку ще можна знизити: найдорожчий
     * варіант цього основного в кошику. Покупець міг обрати в кошику дорожчий варіант кандидата,
     * ніж той, що показав блок.
     *
     * @return array<int, list<array{mainId:int, percent:int, units:int, ruleId:?int, priceCap:?float}>>
     */
    private function forCart(Cart $cart): array
    {
        if ($cart->isEmpty || !$this->settings->enabled() || !$this->promoAllows()) {
            return [];
        }

        $lines = $this->lines($cart->purchases);
        if (count($lines) < 2) {
            return [];
        }
        $productIds = array_keys($lines);
        $pairs = $this->pairs($productIds, $productIds);
        $ceilings = $this->settings->cheaperOnly() ? $this->priceCeilings($cart->purchases) : null;
        if ($ceilings !== null) {
            $pairs = array_values(array_filter(
                $pairs,
                static fn(array $pair): bool => CheaperOnly::allows($lines[$pair['candidate']]['unitPrice'], $ceilings[$pair['main']] ?? 0.0)
            ));
        }
        // Акції Promo коштують запитів кампаній на кожен перерахунок, тож кошик без пар їх не питає.
        // Кандидатів з акцією BundlePairing::compute відкидає за eligible.
        if ($pairs === []) {
            return [];
        }
        $takenByPromo = $this->promoCampaigns->productIdsRewardedInCart($cart) + $this->promoCampaigns->productIdsDiscountedInCart($cart);
        foreach (array_intersect_key($takenByPromo, $lines) as $productId => $_) {
            $lines[$productId]['eligible'] = false;
        }

        $covers = [];
        foreach (BundlePairing::compute($lines, $pairs) as $productId => $productCovers) {
            foreach ($productCovers as $cover) {
                $covers[$productId][] = $cover + ['priceCap' => $ceilings !== null ? $ceilings[$cover['mainId']] : null];
            }
        }

        return $covers;
    }

    /**
     * Живі позиції, згруповані за товаром. Кілька варіантів одного товару — одна лінія: кількості
     * сумуються, ціна для взаємної пари — найменша. Товари з акцією Promo (знижка позиції,
     * подарунок, безкоштовна одиниця) forCart() знімає окремо, за контрактом Promo: його питаємо
     * лише для кошика, де є пара.
     *
     * @param Purchase[] $purchases
     * @return array<int, array{amount:int, unitPrice:float, eligible:bool}>
     */
    public function lines(array $purchases): array
    {
        $lines = [];
        foreach ($purchases as $purchase) {
            if (!self::isLive($purchase)) {
                continue;
            }
            $productId = (int) $purchase->product_id;
            $price = (float) $purchase->undiscounted_price;
            if (isset($lines[$productId])) {
                $lines[$productId]['amount'] += (int) $purchase->amount;
                $lines[$productId]['unitPrice'] = min($lines[$productId]['unitPrice'], $price);
            } else {
                $lines[$productId] = ['amount' => (int) $purchase->amount, 'unitPrice' => $price, 'eligible' => true];
            }
        }

        return $lines;
    }

    /**
     * Promo без контракту CartRewards: знижки набору немає (див. PromoCampaigns::promoHasCartContract),
     * а в лозі — попередження раз на запит.
     */
    private function promoAllows(): bool
    {
        if ($this->promoCampaigns->promoHasCartContract()) {
            return true;
        }
        if (!$this->contractWarned) {
            $this->contractWarned = true;
            $this->logger->warning('Sviat/BundleDeals: bundle discounts are off; Sviat/Promo must be 2.3.0+');
        }

        return false;
    }

    /** Позиція передзамовлення (stock = 0 без «безліч») ціни набору не дає й не тримає. */
    public static function inStock(Purchase $purchase): bool
    {
        return !empty($purchase->variant->infinity) || (float) ($purchase->variant->stock ?? 0) > 0;
    }

    /**
     * Позиція, що дає й отримує ціну набору. Таблиця кандидатів може пам'ятати товар, який відтоді
     * сховали чи розпродали, а кошик — зберігати його з минулого візиту, тож видимість, наявність і
     * ціну перевіряємо тут. Подарунок Promo й безкоштовна одиниця 3=2 — не покупка: ні знижки, ні
     * покриття. Блок на сторінці товару вважає «у кошику» лише такі позиції.
     */
    public static function isLive(Purchase $purchase): bool
    {
        return !empty($purchase->product->visible)
            && !PromoCampaigns::isGiftLine($purchase)
            && self::inStock($purchase)
            && (float) $purchase->undiscounted_price > 0
            && (int) $purchase->amount > 0;
    }

    /**
     * Найбільша ціна одиниці живих позицій кожного товару.
     *
     * @param Purchase[] $purchases
     * @return array<int, float>
     */
    private function priceCeilings(array $purchases): array
    {
        $ceilings = [];
        foreach ($purchases as $purchase) {
            if (self::isLive($purchase)) {
                $productId = (int) $purchase->product_id;
                $ceilings[$productId] = max($ceilings[$productId] ?? 0.0, (float) $purchase->undiscounted_price);
            }
        }

        return $ceilings;
    }

    /**
     * Один запит на весь кошик.
     *
     * @param int[] $mainIds
     * @param int[] $candidateIds
     * @return list<array{main:int, candidate:int, percent:int, ruleId:?int}>
     */
    private function pairs(array $mainIds, array $candidateIds): array
    {
        $rows = $this->entityFactory->get(BundleCandidatesEntity::class)
            ->cols(['product_id', 'candidate_product_id', 'percent', 'rule_id'])
            ->find(['product_id' => $mainIds, 'candidate_product_id' => $candidateIds, 'with_discount' => true]);

        $pairs = [];
        foreach ((array) $rows as $row) {
            $pairs[] = [
                'main' => (int) $row->product_id,
                'candidate' => (int) $row->candidate_product_id,
                'percent' => (int) $row->percent,
                'ruleId' => $row->rule_id !== null ? (int) $row->rule_id : null,
            ];
        }
        return $pairs;
    }
}

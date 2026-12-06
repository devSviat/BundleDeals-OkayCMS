<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\Cart;
use Okay\Core\Classes\Discount;
use Okay\Core\Classes\Purchase;
use Okay\Core\EntityFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleOrderLinesEntity;

/**
 * Рядки звіту для оформленого замовлення: позиції зі знижкою набору й додані кнопкою блоку.
 * Інший варіант того самого товару, подарунок і безкоштовна одиниця Promo позначки не отримують.
 */
final readonly class OrderLinesRecorder
{
    public function __construct(
        private BundleSettings $settings,
        private EntityFactory $entityFactory,
        private CartBundleDiscounts $bundleDiscounts,
        private BundleOrigins $origins,
    ) {
    }

    /**
     * Позиції вже записані: purchasesToDB[*]->id відомі. Повторний виклик рядків не дублює.
     */
    public function record(Cart $cart, int $orderId): void
    {
        if (!$this->settings->enabled()) {
            return;
        }

        $discounted = [];
        foreach ($cart->purchases as $i => $purchase) {
            foreach ((array) $purchase->discounts as $discount) {
                if ($discount instanceof Discount && $discount->sign === CartBundleDiscounts::SIGN) {
                    $discounted[$i] = true;
                }
            }
        }
        $discounts = $discounted !== [] ? array_intersect_key($this->bundleDiscounts->perPurchase($cart), $discounted) : [];
        $origins = $this->confirmedOrigins($cart->purchases);
        if ($discounts === [] && $origins === []) {
            return;
        }

        /** @var BundleOrderLinesEntity $entity */
        $entity = $this->entityFactory->get(BundleOrderLinesEntity::class);
        $recorded = array_flip(array_map(intval(...), (array) $entity->cols(['purchase_id'])->find(['order_id' => $orderId])));

        // Звіт сумує позначені позиції. Позначка блоку стоїть на товарі, а не на варіанті, тож дістається
        // одній позиції товару без жодної знижки і лише коли знижку набору не отримав жоден його варіант.
        $marked = [];
        foreach ($discounts as $i => $_) {
            $marked[(int) $cart->purchases[$i]->product_id] = true;
        }
        foreach ($cart->purchases as $i => $purchase) {
            $purchaseId = (int) ($cart->purchasesToDB[$i]->id ?? 0);
            $productId = (int) $purchase->product_id;
            $line = $discounts[$i] ?? null;
            if ($line === null && isset($origins[$productId]) && !isset($marked[$productId])
                && CartBundleDiscounts::isLive($purchase) && (array) $purchase->discounts === []) {
                $line = $origins[$productId];
                $marked[$productId] = true;
            }
            if ($line === null || $purchaseId <= 0 || isset($recorded[$purchaseId])) {
                continue;
            }

            $entity->add([
                'order_id' => $orderId,
                'purchase_id' => $purchaseId,
                'main_product_id' => $line['mainId'],
                'rule_id' => $line['ruleId'],
                'percent' => $line['percent'],
            ]);
            $recorded[$purchaseId] = true;
        }
    }

    /**
     * Позначки «Купити разом», підтверджені замовленням і таблицею кандидатів: основний — у цьому ж
     * замовленні, а пара основний → товар — у таблиці кандидатів (за будь-якого відсотка, зокрема 0).
     *
     * @param Purchase[] $purchases
     * @return array<int, array{percent:int, mainId:int, ruleId:?int}>
     */
    private function confirmedOrigins(array $purchases): array
    {
        $claimed = $this->origins->claimed($purchases);
        if ($claimed === []) {
            return [];
        }

        $rows = $this->entityFactory->get(BundleCandidatesEntity::class)
            ->cols(['product_id', 'candidate_product_id', 'rule_id'])
            ->find(['product_id' => array_values(array_unique($claimed)), 'candidate_product_id' => array_keys($claimed)]);

        $confirmed = [];
        foreach ((array) $rows as $row) {
            $productId = (int) $row->candidate_product_id;
            if (($claimed[$productId] ?? null) === (int) $row->product_id) {
                $confirmed[$productId] = [
                    'percent' => 0,
                    'mainId' => (int) $row->product_id,
                    'ruleId' => $row->rule_id !== null ? (int) $row->rule_id : null,
                ];
            }
        }

        return $confirmed;
    }
}

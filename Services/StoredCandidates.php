<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\QueryFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;

/**
 * Збережені пропозиції основного товару з живим станом першого варіанта кандидата і правило,
 * за яким пропозицію можна показати зараз. Одне джерело для блоку на вітрині й для перевірки
 * в адмінці: причини відмови в адмінці за побудовою ті самі, що відсікають блок.
 */
final readonly class StoredCandidates
{
    public const string HIDDEN = 'hidden';
    public const string OUT_OF_STOCK = 'out_of_stock';
    public const string NO_PRICE = 'no_price';
    public const string PRICIER = 'pricier';

    // Той самий порядок, що й VariantsEntity::order('in_stock_first'), яким ProductsHelper обирає $product->variant.
    private const string FIRST_VARIANT_ORDER = 'IF(%1$s.stock = 0, 0, 1) DESC, %1$s.position, %1$s.id';
    // Як MoneyHelper::convertVariantPriceToMainCurrency: без курсу ціну не перераховуємо.
    public const string MAIN_CURRENCY_PRICE = 'ROUND(%1$s.price * IFNULL(%2$s.rate_to / %2$s.rate_from, 1), 2)';

    public function __construct(private QueryFactory $queryFactory)
    {
    }

    /**
     * Один запит на сторінку товару.
     *
     * @return array<int, object> id кандидата → {id, exists, visible, stock: ?int, price: float,
     *         variant_id: ?int, sku, percent, rule_id: ?int, universal: bool}, у порядку показу;
     *         universal — пропозиція з правила, що не перевіряє сумісність
     */
    public function forMain(int $productId): array
    {
        // Сирий запит: Aura береться лапкувати імена в підзапиті умови JOIN і ламає його.
        // LIMIT стоїть до відсіву в PHP (rejection). Нічого не губить, поки перерахунок зберігає
        // не більше PER_PRODUCT рядків на основний товар.
        $rows = $this->queryFactory->newSqlQuery()->setStatement(
            'SELECT bc.candidate_product_id AS id, bc.rule_id, bc.percent, IFNULL(br.universal, 0) AS universal,
                    p.id AS product_exists, p.visible, v.id AS variant_id, v.sku, v.stock,
                    ' . sprintf(self::MAIN_CURRENCY_PRICE, 'v', 'c') . ' AS price
             FROM ' . BundleCandidatesEntity::getTable() . ' AS bc
             LEFT JOIN ' . BundleRulesEntity::getTable() . ' AS br ON br.id = bc.rule_id
             LEFT JOIN __products AS p ON p.id = bc.candidate_product_id
             LEFT JOIN __variants AS v ON v.id = (
                 SELECT fv.id FROM __variants AS fv
                 WHERE fv.product_id = bc.candidate_product_id
                 ORDER BY ' . sprintf(self::FIRST_VARIANT_ORDER, 'fv') . ' LIMIT 1
             )
             LEFT JOIN __currencies AS c ON c.id = v.currency_id
             WHERE bc.product_id = :product_id
             ORDER BY bc.position
             LIMIT ' . BundleCandidatesEntity::PER_PRODUCT
        )->bindValue('product_id', $productId)->results();

        $candidates = [];
        foreach ((array) $rows as $row) {
            $candidates[(int) $row->id] = (object) [
                'id' => (int) $row->id,
                'exists' => $row->product_exists !== null,
                'visible' => (bool) (int) $row->visible,
                'stock' => $row->stock === null ? null : (int) $row->stock,
                'price' => (float) $row->price,
                'variant_id' => $row->variant_id === null ? null : (int) $row->variant_id,
                'sku' => (string) $row->sku,
                'percent' => (int) $row->percent,
                'rule_id' => $row->rule_id === null ? null : (int) $row->rule_id,
                'universal' => (bool) (int) $row->universal,
            ];
        }

        return $candidates;
    }

    /**
     * Чому збережену пропозицію зараз не показати; null — можна (акції Promo перевіряються окремо).
     * Таблиця кандидатів може пам'ятати товари, які відтоді сховали, видалили чи розпродали.
     *
     * @param object $row рядок forMain()
     * @param ?float $mainPrice ціна основного для «лише дешевші»; null — налаштування вимкнене
     */
    public static function rejection(object $row, ?float $mainPrice): ?string
    {
        return match (true) {
            !$row->exists || !$row->visible => self::HIDDEN,
            $row->stock !== null && $row->stock <= 0 => self::OUT_OF_STOCK,
            $row->price <= 0 => self::NO_PRICE,
            $mainPrice !== null && !CheaperOnly::allows($row->price, $mainPrice) => self::PRICIER,
            default => null,
        };
    }
}

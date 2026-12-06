<?php

namespace Okay\Modules\Sviat\BundleDeals\Extenders;

use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Core\QueryFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Init\Init;

class BackendExtender implements ExtensionInterface
{
    public function __construct(private readonly QueryFactory $queryFactory)
    {
    }

    /**
     * Queue на BackendProductsHelper::add і ::update: ставить товар у чергу перерахунку,
     * сам перерахунок — у фоновій задачі, не в запиті адмінки.
     * Для add id приходить результатом, для update — у самому товарі.
     */
    public function markProductDirty($result, $product = null): void
    {
        $id = is_object($product) && isset($product->id) ? (int) $product->id : 0;
        if ($id <= 0 && (is_int($result) || (is_string($result) && ctype_digit($result)))) {
            $id = (int) $result;
        }
        if ($id > 0) {
            $this->markDirty([$id]);
        }
    }

    /**
     * Queue на дії над вибраними в списку товарів (BackendProductsHelper::enable, ::disable,
     * ::actionAddSecondCategories, ::actionMoveToCategory, ::actionMoveToBrand): видимість, категорії
     * й бренд змінюють, що й кому пропонується.
     *
     * @param mixed $ids id товарів, як їх передав контролер списку
     */
    public function markProductsDirty($result, $ids = null): void
    {
        $this->markDirty(self::ids($ids));
    }

    /**
     * Queue на ProductsEntity::delete (після видалення; true — видалено): рядки кандидатів видаленого
     * товару прибираються одразу, щоб не рахуватися в «Збережено пропозицій» до ночі, а основні, яким
     * він був кандидатом, стають у чергу заповнити місце.
     *
     * @param mixed $ids
     */
    public function forgetDeletedProducts($result, $ids = null): void
    {
        $ids = self::ids($ids);
        if ($result !== true || $ids === []) {
            return;
        }
        $mainIds = $this->mainsOf($ids);

        $this->queryFactory->newDelete()
            ->from(BundleCandidatesEntity::getTable())
            ->where('product_id IN (:ids) OR candidate_product_id IN (:ids)')
            ->bindValue('ids', $ids)
            ->execute();
        $this->queryFactory->newDelete()
            ->from('__' . Init::DIRTY_TABLE)
            ->where('product_id IN (:ids)')
            ->bindValue('ids', $ids)
            ->execute();
        $this->markDirty(array_values(array_diff($mainIds, $ids)), withMains: false);
    }

    /**
     * Разом з товарами — основні, для яких вони вже кандидати: зі зміною сумісності чи типу товар може
     * їм більше не підходити. Нових основних, яким він став підходити, знайде лише повний перерахунок.
     *
     * @param int[] $ids
     */
    private function markDirty(array $ids, bool $withMains = true): void
    {
        if ($ids === []) {
            return;
        }
        $rows = array_unique([...$ids, ...($withMains ? $this->mainsOf($ids) : [])]);

        $this->queryFactory->newInsert()
            ->into('__' . Init::DIRTY_TABLE)
            ->ignore()
            ->addRows(array_map(static fn(int $productId): array => ['product_id' => $productId], array_values($rows)))
            ->execute();
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    private function mainsOf(array $ids): array
    {
        return array_map(intval(...), (array) $this->queryFactory->newSelect()
            ->distinct()
            ->cols(['product_id'])
            ->from(BundleCandidatesEntity::getTable())
            ->where('candidate_product_id IN (:ids)')
            ->bindValue('ids', $ids)
            ->results('product_id'));
    }

    /** @return int[] */
    private static function ids(mixed $raw): array
    {
        $ids = [];
        foreach ((array) $raw as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }
}

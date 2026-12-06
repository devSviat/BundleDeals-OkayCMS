<?php

namespace Okay\Modules\Sviat\BundleDeals\Entities;

use Okay\Core\Entity\Entity;

/**
 * Підібрані пропозиції: основний товар → кандидат. rule_id NULL — кандидат з автопідбору.
 * Сторінка товару лише читає цю таблицю, наповнює її фонова задача.
 */
class BundleCandidatesEntity extends Entity
{
    /** Скільки пропозицій перерахунок зберігає на основний товар. */
    public const int PER_PRODUCT = 10;

    #[\Override]
    protected static $fields = [
        'product_id',
        'candidate_product_id',
        'rule_id',
        'percent',
        'position',
    ];

    #[\Override]
    protected static $defaultOrderFields = ['position'];
    #[\Override]
    protected static $table = 'sviat__bundle_candidates';
    #[\Override]
    protected static $tableAlias = 'bc';

    /** @param int[] $ruleIds */
    public function deleteByRules(array $ruleIds): void
    {
        if ($ruleIds === []) {
            return;
        }
        $this->db->query($this->queryFactory->newDelete()
            ->from($this->getTable())
            ->where('rule_id IN (:rule_ids)')
            ->bindValue('rule_ids', $ruleIds));
    }

    /** Пари зі знижкою: пару з 0 % блок показує, але знижки набору вона не дає. */
    protected function filter__with_discount(): void
    {
        $this->select->where($this->getTableAlias() . '.percent > 0');
    }
}

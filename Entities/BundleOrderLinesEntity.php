<?php

namespace Okay\Modules\Sviat\BundleDeals\Entities;

use Okay\Core\Entity\Entity;

/**
 * Позиції замовлень, куплені через пропозицію «Разом дешевше»: для звіту в адмінці.
 */
class BundleOrderLinesEntity extends Entity
{
    #[\Override]
    protected static $fields = [
        'id',
        'order_id',
        'purchase_id',
        'main_product_id',
        'rule_id',
        'percent',
    ];

    #[\Override]
    protected static $defaultOrderFields = ['id'];
    #[\Override]
    protected static $table = 'sviat__bundle_order_lines';
    #[\Override]
    protected static $tableAlias = 'bol';
}

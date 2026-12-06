<?php

namespace Okay\Modules\Sviat\BundleDeals\Entities;

use Okay\Core\Entity\Entity;

/**
 * Правила підбору пропозицій. Списки id у полях *_ids — JSON-масиви цілих, наприклад [3,5].
 */
class BundleRulesEntity extends Entity
{
    #[\Override]
    protected static $fields = [
        'id',
        'name',
        'main_category_ids',
        'main_brand_ids',
        'main_kind_value_ids',
        'offer_kind_value_ids',
        'percent',
        'universal',
        'universal_category_id',
        'enabled',
        'position',
    ];

    #[\Override]
    protected static $defaultOrderFields = ['position', 'id'];
    #[\Override]
    protected static $table = 'sviat__bundle_rules';
    #[\Override]
    protected static $tableAlias = 'br';
}

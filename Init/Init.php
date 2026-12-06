<?php

namespace Okay\Modules\Sviat\BundleDeals\Init;

use Okay\Admin\Helpers\BackendProductsHelper;
use Okay\Core\Cart;
use Okay\Core\Config;
use Okay\Core\Modules\AbstractInit;
use Okay\Core\Modules\EntityField;
use Okay\Core\QueryFactory;
use Okay\Core\Scheduler\Schedule;
use Okay\Core\ServiceLocator;
use Okay\Entities\ProductsEntity;
use Okay\Helpers\CartHelper;
use Okay\Helpers\DiscountsHelper;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleOrderLinesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Extenders\BackendExtender;
use Okay\Modules\Sviat\BundleDeals\Extenders\CartExtender;
use Okay\Modules\Sviat\BundleDeals\Extenders\FrontExtender;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateRebuilder;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;

class Init extends AbstractInit
{
    public const string MODULE = 'Sviat/BundleDeals';
    public const PERMISSION = 'sviat_bundle_deals';
    public const DIRTY_TABLE = 'sviat__bundle_dirty';

    #[\Override]
    public function install(): void
    {
        $this->setBackendMainController('BundleDealsAdmin');

        // Видалення модуля в адмінці таблиць не прибирає, а ядро створює таблицю
        // без IF NOT EXISTS: при повторному встановленні в лозі була б SQL-помилка.
        $existing = $this->existingTables();

        if (!isset($existing[BundleRulesEntity::getTable()])) {
            $this->migrateEntityTable(BundleRulesEntity::class, [
                new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
                new EntityField('name')->setTypeVarchar(255, false),
                new EntityField('main_category_ids')->setTypeText()->setNullable(),
                new EntityField('main_brand_ids')->setTypeText()->setNullable(),
                new EntityField('main_kind_value_ids')->setTypeText()->setNullable(),
                new EntityField('offer_kind_value_ids')->setTypeText()->setNullable(),
                new EntityField('percent')->setTypeTinyInt(3, false)->setDefault(0),
                new EntityField('universal')->setTypeTinyInt(1, false)->setDefault(0),
                new EntityField('universal_category_id')->setTypeInt(11)->setNullable(),
                new EntityField('enabled')->setTypeTinyInt(1, false)->setDefault(1),
                new EntityField('position')->setTypeInt(11, false)->setDefault(0),
            ]);
        }

        if (!isset($existing[BundleCandidatesEntity::getTable()])) {
            $candidateId = new EntityField('candidate_product_id')->setTypeInt(11, false)->setIndex();
            // Складений первинний ключ ядро не вміє, тож пара — унікальний складений індекс.
            $this->migrateEntityTable(BundleCandidatesEntity::class, [
                new EntityField('product_id')->setTypeInt(11, false)->setIndexUnique(null, $candidateId),
                $candidateId,
                // Перерахунок і видалення правила видаляють за rule_id: без індексу DELETE блокує всю таблицю.
                new EntityField('rule_id')->setTypeInt(11)->setNullable()->setIndex(),
                new EntityField('percent')->setTypeTinyInt(3, false)->setDefault(0),
                new EntityField('position')->setTypeTinyInt(3, false)->setDefault(0),
            ]);
        }

        if (!isset($existing[BundleOrderLinesEntity::getTable()])) {
            $this->migrateEntityTable(BundleOrderLinesEntity::class, [
                new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
                new EntityField('order_id')->setTypeInt(11, false)->setIndex(),
                new EntityField('purchase_id')->setTypeInt(11, false),
                new EntityField('main_product_id')->setTypeInt(11, false),
                new EntityField('rule_id')->setTypeInt(11)->setNullable(),
                new EntityField('percent')->setTypeTinyInt(3, false)->setDefault(0),
            ]);
        }

        if (!isset($existing['__' . self::DIRTY_TABLE])) {
            $this->migrateCustomTable(self::DIRTY_TABLE, [
                new EntityField('product_id')->setIndexPrimaryKey()->setTypeInt(11, false),
            ]);
        }
    }

    /** @return array<string, true> таблиці БД у вигляді Entity::getTable(), тобто з «__» замість префікса */
    protected function existingTables(): array
    {
        $serviceLocator = ServiceLocator::getInstance();
        $prefix = (string) $serviceLocator->getService(Config::class)->get('db_prefix');
        $tables = [];
        foreach ($serviceLocator->getService(QueryFactory::class)->newSqlQuery()->setStatement('SHOW TABLES')->results() as $row) {
            $name = (string) current((array) $row);
            if (str_starts_with($name, $prefix)) {
                $tables['__' . substr($name, strlen($prefix))] = true;
            }
        }

        return $tables;
    }

    #[\Override]
    public function init(): void
    {
        // init() іде до контролера кошика, тож знімок кошика до «Купити разом» береться тут; ядро ще не
        // злило кошик з кукою чи кабінетом, і BundleOrigins::snapshotCart() зливає їх сам.
        if (isset($_POST[BundleOrigins::POST_KEY])) {
            ServiceLocator::getInstance()->getService(BundleOrigins::class)->snapshotCart();
        }
        $this->addPermission(self::PERMISSION);
        $this->registerBackendController('BundleDealsAdmin');
        $this->addBackendControllerPermission('BundleDealsAdmin', self::PERMISSION);
        $this->extendBackendMenu('left_catalog', [
            'sviat_bundle_menu' => ['BundleDealsAdmin'],
        ]);

        $this->registerPurchaseDiscountSign(
            CartBundleDiscounts::SIGN,
            'discount_sviat_bundle_name',
            'discount_sviat_bundle_description'
        );
        $this->registerChainExtension(
            [Cart::class, 'attachDiscounts'],
            [CartExtender::class, 'attachBundleDiscounts']
        );
        $this->registerChainExtension(
            [DiscountsHelper::class, 'getPurchaseSets'],
            [CartExtender::class, 'appendBundleSet']
        );

        $this->registerChainExtension(
            [CartHelper::class, 'cartToOrder'],
            [CartExtender::class, 'recordOrderLines']
        );

        $this->registerQueueExtension(
            [Cart::class, 'addItem'],
            [FrontExtender::class, 'acceptBundleAdd']
        );
        $this->registerChainExtension(
            [CartHelper::class, 'getAjaxCartResult'],
            [FrontExtender::class, 'reportBundleAdd']
        );

        $this->registerQueueExtension(
            [BackendProductsHelper::class, 'add'],
            [BackendExtender::class, 'markProductDirty']
        );
        $this->registerQueueExtension(
            [BackendProductsHelper::class, 'update'],
            [BackendExtender::class, 'markProductDirty']
        );
        foreach (['enable', 'disable', 'actionAddSecondCategories', 'actionMoveToCategory', 'actionMoveToBrand'] as $bulkAction) {
            $this->registerQueueExtension(
                [BackendProductsHelper::class, $bulkAction],
                [BackendExtender::class, 'markProductsDirty']
            );
        }
        $this->registerQueueExtension(
            [ProductsEntity::class, 'delete'],
            [BackendExtender::class, 'forgetDeletedProducts']
        );

        $this->registerSchedule(
            new Schedule([CandidateRebuilder::class, 'rebuildAll'])
                ->name('BundleDeals: rebuild all candidates')
                ->time('30 3 * * *')
                ->overlap(false)
                ->timeout(1800)
        );
        $this->registerSchedule(
            new Schedule([CandidateRebuilder::class, 'rebuildDirty'])
                ->name('BundleDeals: rebuild changed products')
                ->time('*/10 * * * *')
                ->overlap(false)
                ->timeout(1800)
        );
    }
}

<?php

namespace Okay\Modules\Sviat\BundleDeals;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Core\Money;
use Okay\Core\OkayContainer\Reference\ServiceReference as SR;
use Okay\Core\QueryFactory;
use Okay\Core\Request;
use Okay\Core\Settings;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Backend\AdminOptions;
use Okay\Modules\Sviat\BundleDeals\Backend\BundleReport;
use Okay\Modules\Sviat\BundleDeals\Backend\ModuleStateView;
use Okay\Modules\Sviat\BundleDeals\Extenders\BackendExtender;
use Okay\Modules\Sviat\BundleDeals\Extenders\CartExtender;
use Okay\Modules\Sviat\BundleDeals\Extenders\FrontExtender;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateRebuilder;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\CatalogSnapshot;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use Okay\Modules\Sviat\BundleDeals\Services\OrderLinesRecorder;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;
use Psr\Log\LoggerInterface;

return [
    BundlePrice::class => [
        'class' => BundlePrice::class,
        'arguments' => [
            new SR(EntityFactory::class),
        ],
    ],
    ShownPrice::class => [
        'class' => ShownPrice::class,
        'arguments' => [
            new SR(Money::class),
        ],
    ],
    BundleSettings::class => [
        'class' => BundleSettings::class,
        'arguments' => [
            new SR(Settings::class),
            new SR(EntityFactory::class),
        ],
    ],
    BundleRules::class => [
        'class' => BundleRules::class,
        'arguments' => [
            new SR(EntityFactory::class),
        ],
    ],
    CandidateMatcher::class => [
        'class' => CandidateMatcher::class,
    ],
    CatalogSnapshot::class => [
        'class' => CatalogSnapshot::class,
        'arguments' => [
            new SR(QueryFactory::class),
            new SR(Database::class),
        ],
    ],
    CandidateRebuilder::class => [
        'class' => CandidateRebuilder::class,
        'arguments' => [
            new SR(QueryFactory::class),
            new SR(ExtendedPdo::class),
            new SR(BundleRules::class),
            new SR(BundleSettings::class),
            new SR(CandidateMatcher::class),
            new SR(CatalogSnapshot::class),
            new SR(Database::class),
        ],
    ],
    StoredCandidates::class => [
        'class' => StoredCandidates::class,
        'arguments' => [
            new SR(QueryFactory::class),
        ],
    ],
    BundleOffersHelper::class => [
        'class' => BundleOffersHelper::class,
        'arguments' => [
            new SR(StoredCandidates::class),
            new SR(ProductsHelper::class),
            new SR(BundleSettings::class),
            new SR(PromoCampaigns::class),
            new SR(BundlePrice::class),
        ],
    ],
    OfferExplainer::class => [
        'class' => OfferExplainer::class,
        'arguments' => [
            new SR(QueryFactory::class),
            new SR(EntityFactory::class),
            new SR(ProductsHelper::class),
            new SR(BundleOffersHelper::class),
            new SR(BundleSettings::class),
            new SR(CandidateMatcher::class),
            new SR(PromoCampaigns::class),
            new SR(StoredCandidates::class),
            new SR(CatalogSnapshot::class),
            new SR(BundleRules::class),
        ],
    ],
    PromoCampaigns::class => [
        'class' => PromoCampaigns::class,
        'arguments' => [
            new SR(Modules::class),
        ],
    ],
    CartBundleDiscounts::class => [
        'class' => CartBundleDiscounts::class,
        'arguments' => [
            new SR(BundleSettings::class),
            new SR(EntityFactory::class),
            new SR(BundlePrice::class),
            new SR(PromoCampaigns::class),
            new SR(LoggerInterface::class),
        ],
    ],
    AdminOptions::class => [
        'class' => AdminOptions::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(BundleSettings::class),
        ],
    ],
    BundleReport::class => [
        'class' => BundleReport::class,
        'arguments' => [
            new SR(QueryFactory::class),
        ],
    ],
    ModuleStateView::class => [
        'class' => ModuleStateView::class,
        'arguments' => [
            new SR(BundleSettings::class),
            new SR(QueryFactory::class),
            new SR(PromoCampaigns::class),
        ],
    ],
    BackendExtender::class => [
        'class' => BackendExtender::class,
        'arguments' => [
            new SR(QueryFactory::class),
        ],
    ],
    CartExtender::class => [
        'class' => CartExtender::class,
        'arguments' => [
            new SR(CartBundleDiscounts::class),
            new SR(OrderLinesRecorder::class),
            new SR(BundleOrigins::class),
            new SR(LoggerInterface::class),
        ],
    ],
    BundleOrigins::class => [
        'class' => BundleOrigins::class,
        'arguments' => [
            new SR(Request::class),
            new SR(EntityFactory::class),
        ],
    ],
    OrderLinesRecorder::class => [
        'class' => OrderLinesRecorder::class,
        'arguments' => [
            new SR(BundleSettings::class),
            new SR(EntityFactory::class),
            new SR(CartBundleDiscounts::class),
            new SR(BundleOrigins::class),
        ],
    ],
    FrontExtender::class => [
        'class' => FrontExtender::class,
        'arguments' => [
            new SR(BundleSettings::class),
            new SR(BundleOrigins::class),
        ],
    ],
];

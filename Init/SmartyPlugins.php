<?php

use Okay\Core\Design;
use Okay\Core\OkayContainer\Reference\ServiceReference as SR;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Plugins\BundleDealsBlockPlugin;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;

return [
    BundleDealsBlockPlugin::class => [
        'class' => BundleDealsBlockPlugin::class,
        'arguments' => [
            new SR(Design::class),
            new SR(BundleOffersHelper::class),
            new SR(ShownPrice::class),
        ],
    ],
];

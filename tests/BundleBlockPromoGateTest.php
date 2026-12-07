<?php

namespace Modules\Sviat\BundleDeals;

use Composer\Autoload\ClassLoader;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Entities\CurrenciesEntity;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Блок на сторінці товару не обіцяє ціни набору, коли кошик її не дасть: Promo запущено, а
 * контракту CartRewards (Promo до 2.3.0) немає. Те саме правило, що й у кошику.
 */
class BundleBlockPromoGateTest extends TestCase
{
    private const int MAIN = 1;
    private const int CANDIDATE = 5;

    public function testBlockShowsOfferBesidePromoWithContract(): void
    {
        $this->assertCount(1, $this->helper()->forProduct($this->main())['offers']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBlockHiddenBesidePromoWithoutContract(): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $missing = new \ReflectionProperty(ClassLoader::class, 'missingClasses');
            $missing->setValue($loader, [CartRewards::class => true] + $missing->getValue($loader));
        }
        $this->assertFalse(class_exists(CartRewards::class), 'контракту Promo немає');

        $this->assertSame([], $this->helper()->forProduct($this->main())['offers']);
    }

    private function helper(): BundleOffersHelper
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static fn($name): ?string => match ($name) {
            BundleSettings::PREFIX . 'enabled' => '1',
            BundleSettings::PREFIX . 'cheaper_only' => '0',
            default => null,
        });

        $query = $this->createStub(SqlQuery::class);
        $query->method('setStatement')->willReturnSelf();
        $query->method('bindValue')->willReturnSelf();
        $query->method('results')->willReturn([
            (object) [
                'id' => self::CANDIDATE, 'rule_id' => null, 'percent' => 10, 'universal' => '0', 'product_exists' => self::CANDIDATE, 'visible' => '1',
                'variant_id' => 50, 'sku' => '', 'stock' => null, 'price' => '80.00',
            ],
        ]);
        $queries = $this->createStub(QueryFactory::class);
        $queries->method('newSqlQuery')->willReturn($query);

        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturn([
            self::CANDIDATE => (object) ['id' => self::CANDIDATE, 'variant' => (object) ['id' => 50, 'price' => 80.0]],
        ]);

        // Promo вище за модуль у списку, як і треба; сервісу Promo в контейнері немає — акцій немає.
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([
            'Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1],
            'Sviat/BundleDeals' => ['vendor' => 'Sviat', 'module_name' => 'BundleDeals', 'is_active' => 1],
        ]);

        return new BundleOffersHelper(new StoredCandidates($queries), $products, new BundleSettings($settings), new PromoCampaigns($modules, static fn(): null => null), new BundlePrice($this->entitiesWithMainCurrency()));
    }

    private function entitiesWithMainCurrency(): EntityFactory
    {
        $currencies = $this->createStub(CurrenciesEntity::class);
        $currencies->method('getMainCurrency')->willReturn((object) ['cents' => 2]);
        $entities = $this->createStub(EntityFactory::class);
        $entities->method('get')->willReturn($currencies);

        return $entities;
    }

    private function main(): object
    {
        return (object) ['id' => self::MAIN, 'variant' => (object) ['id' => 10, 'price' => 100.0]];
    }
}

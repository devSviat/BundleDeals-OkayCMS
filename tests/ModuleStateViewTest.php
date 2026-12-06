<?php

namespace Modules\Sviat\BundleDeals;

use Composer\Autoload\ClassLoader;
use Okay\Core\Modules\Modules;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\Select;
use Okay\Core\Settings;
use Okay\Modules\Sviat\BundleDeals\Backend\ModuleStateView;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Адмінка попереджає про ту саму причину, з якої кошик і блок вимикають знижку набору. */
class ModuleStateViewTest extends TestCase
{
    /** Порядок модулів знижки набору не вимикає, тож і попередження про нього немає. */
    public function testCurrentPromoInAnyOrderRaisesNoWarning(): void
    {
        foreach ([true, false] as $promoFirst) {
            $state = $this->state(promoFirst: $promoFirst);

            $this->assertTrue($state->promo_contract);
            $this->assertObjectNotHasProperty('below_promo', $state);
            $this->assertTrue($state->working);
        }
    }

    /** Promo 2.2.x без CartRewards: знижки набору вимкнено, адмінка має про це сказати. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOldPromoIsReported(): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $missing = new \ReflectionProperty(ClassLoader::class, 'missingClasses');
            $missing->setValue($loader, [CartRewards::class => true] + $missing->getValue($loader));
        }

        $state = $this->state();

        $this->assertFalse($state->promo_contract);
        $this->assertFalse($state->working, 'кошик знижки набору не дає — не «Працює»');
    }

    /** «Працює» лише тоді, коли кошик справді дає знижку набору. */
    public function testWorkingNeedsModuleEnabled(): void
    {
        $this->assertTrue($this->state()->working);
        $this->assertFalse($this->state(enabled: false)->working);
    }

    private function state(bool $promoFirst = true, bool $enabled = true): object
    {
        $promo = ['Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1]];
        $own = ['Sviat/BundleDeals' => ['vendor' => 'Sviat', 'module_name' => 'BundleDeals', 'is_active' => 1]];
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn($promoFirst ? $promo + $own : $own + $promo);

        $queryFactory = $this->createStub(QueryFactory::class);
        $queryFactory->method('newSelect')->willReturnCallback(function (): Select {
            $select = $this->createStub(Select::class);
            foreach (['cols', 'from'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->method('result')->willReturn(null);

            return $select;
        });

        $stored = [BundleSettings::PREFIX . 'enabled' => (int) $enabled, BundleSettings::PREFIX . 'model_feature_id' => 4];
        $stub = $this->createStub(Settings::class);
        $stub->method('get')->willReturnCallback(static fn($name) => $stored[$name] ?? null);
        $settings = new BundleSettings($stub);

        return new ModuleStateView($settings, $queryFactory, new PromoCampaigns($modules))->build();
    }
}

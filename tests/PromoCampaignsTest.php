<?php

namespace Modules\Sviat\BundleDeals;

use Composer\Autoload\ClassLoader;
use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\Modules\Modules;
use Okay\Core\ServiceLocator;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\Promo\Init\Init as PromoInit;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class PromoCampaignsTest extends TestCase
{
    /** CLI без старту модулів: Promo ввімкнений у базі, а сервісу в контейнері немає — не падати. */
    public function testPromoActiveButServiceNotRegistered(): void
    {
        if (ServiceLocator::getInstance()->hasService(CartRewards::class)) {
            $this->markTestSkipped('сервіс Promo зареєстрований у цьому середовищі');
        }
        $modules = $this->createStub(Modules::class);
        $modules->method('isActiveModule')->willReturn(true);

        $this->assertSame([], new PromoCampaigns($modules)->productIdsInCampaigns([(object) ['id' => 1]]));
    }

    public function testPromoDisabledNeverTouchesService(): void
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('isActiveModule')->willReturn(false);
        $called = false;
        $campaigns = new PromoCampaigns($modules, static function () use (&$called): void {
            $called = true;

            throw new \LogicException('сервіс Promo не мав братися');
        });

        $this->assertSame([], $campaigns->productIdsInCampaigns([(object) ['id' => 1]]));
        $this->assertFalse($called);
    }

    /** @return array<string, array{list<string>, array<string, int>}> */
    public static function moduleOrders(): array
    {
        return [
            'Promo вище' => [['Sviat/Promo', 'Sviat/BundleDeals'], []],
            'Promo нижче' => [['Sviat/BundleDeals', 'Sviat/Promo'], []],
            'Promo нижче, але вимкнений' => [['Sviat/BundleDeals', 'Sviat/Promo'], ['Sviat/Promo' => 0]],
            'Promo не запущено' => [['Sviat/BundleDeals'], []],
        ];
    }

    /**
     * Promo з контрактом: знижки набору можливі за будь-якого порядку модулів — акції визначає
     * контракт, а не позначки в позиціях (див. PromoInterplayDatabaseTest, матриця порядків).
     *
     * @param list<string> $order
     * @param array<string, int> $active
     */
    #[DataProvider('moduleOrders')]
    public function testBundleDiscountsDoNotDependOnModuleOrder(array $order, array $active): void
    {
        $running = [];
        foreach ($order as $module) {
            $running[$module] = ['vendor' => 'Sviat', 'module_name' => substr($module, 6), 'is_active' => $active[$module] ?? 1];
        }
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn($running);

        $this->assertTrue(new PromoCampaigns($modules)->promoHasCartContract());
    }

    /**
     * Promo ввімкнений у ok_modules, а файлів модуля немає: розширень Promo теж немає, тож набори
     * не вимикаються. Окремий процес — щоб клас Promo ще не був завантажений.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPromoEnabledWithoutFilesKeepsBundles(): void
    {
        $running = [
            'Sviat/BundleDeals' => ['vendor' => 'Sviat', 'module_name' => 'BundleDeals', 'is_active' => 1],
            'Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1],
        ];
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn($running);

        self::hideClasses(PromoInit::class, CartRewards::class, PromotionEligibility::class);
        $this->assertFalse(class_exists(PromotionEligibility::class), 'клас Promo недоступний');

        $this->assertTrue(new PromoCampaigns($modules)->promoHasCartContract());
    }

    /**
     * Promo ввімкнений, але старий, без контракту CartRewards: знижка набору не має накластися на
     * його акції, тож нагородженим вважається кожен товар кошика. Окремий процес — щоб клас ще не
     * був завантажений.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPromoWithoutCartRewardsFailsClosed(): void
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([
            'Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1],
        ]);
        self::hideClasses(CartRewards::class);
        $this->assertFalse(class_exists(CartRewards::class), 'контракту Promo немає');
        $campaigns = new PromoCampaigns($modules, static function (): never {
            throw new \LogicException('без контракту Promo не питаємо');
        });

        $cart = new \ReflectionClass(Cart::class)->newInstanceWithoutConstructor();
        $cart->purchases = [$this->purchase(1), $this->purchase(2)];

        $this->assertSame([1 => true, 2 => true], $campaigns->productIdsRewardedInCart($cart));
    }

    /** Без Promo в контейнері — лише позиції-подарунки: товар, за який дано подарунок. */
    public function testRewardedByGiftLines(): void
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('isActiveModule')->willReturn(false);
        $gift = $this->purchase(7);
        $gift->variant->gift_product_id = 2;

        $cart = new \ReflectionClass(Cart::class)->newInstanceWithoutConstructor();
        $cart->purchases = [$this->purchase(1), $this->purchase(2), $gift];

        $this->assertSame([2 => true], new PromoCampaigns($modules)->productIdsRewardedInCart($cart));
    }

    /**
     * Старий Promo без контракту вимикає знижки набору й у кошику, і в блоці: обидва питають одне
     * правило. Той самий Promo з контрактом — testBundleDiscountsDoNotDependOnModuleOrder.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPromoWithoutCartRewardsTurnsBundlesOff(): void
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([
            'Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1],
            'Sviat/BundleDeals' => ['vendor' => 'Sviat', 'module_name' => 'BundleDeals', 'is_active' => 1],
        ]);
        self::hideClasses(CartRewards::class);

        $this->assertFalse(new PromoCampaigns($modules)->promoHasCartContract());
    }

    /** Окремий процес: позначає класи відсутніми до першого завантаження, як модуль без цих файлів. */
    private static function hideClasses(string ...$classes): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $missing = new \ReflectionProperty(ClassLoader::class, 'missingClasses');
            $missing->setValue($loader, array_fill_keys($classes, true) + $missing->getValue($loader));
        }
    }

    private function purchase(int $productId): Purchase
    {
        $purchase = new \ReflectionClass(Purchase::class)->newInstanceWithoutConstructor();
        $purchase->product_id = $productId;
        $purchase->variant = (object) ['id' => $productId * 10];

        return $purchase;
    }

    /**
     * Promo з класом CartRewards, але без productIdsDiscounted (проміжна збірка 2.3.0) — контракт
     * неповний: знижки набору вимикаються, а не падає кошик.
     */
    public function testPartialCartRewardsContractIsNotEnough(): void
    {
        $partial = new class {
            public function productIdsRewarded(): array { return []; }
            public function productIdsInCampaigns(): array { return []; }
        };

        $this->assertTrue(PromoCampaigns::contractComplete(CartRewards::class));
        $this->assertFalse(PromoCampaigns::contractComplete($partial::class));
        $this->assertFalse(PromoCampaigns::contractComplete('Okay\\Modules\\Sviat\\Promo\\Integration\\Missing'));
    }

    /**
     * Збірка Promo з усіма методами контракту, але старшої ревізії (до пошуку за фіксованою акцією,
     * більшою за ціну, і одного знімка кампаній на перерахунок) знижки набору не вмикає.
     */
    public function testContractNeedsCurrentRevision(): void
    {
        $noRevision = new class {
            public function productIdsRewarded(): array { return []; }
            public function productIdsDiscounted(): array { return []; }
            public function productIdsInCampaigns(): array { return []; }
        };
        $oldRevision = new class {
            public const int REVISION = 1;
            public function productIdsRewarded(): array { return []; }
            public function productIdsDiscounted(): array { return []; }
            public function productIdsInCampaigns(): array { return []; }
        };

        $this->assertFalse(PromoCampaigns::contractComplete($noRevision::class));
        $this->assertFalse(PromoCampaigns::contractComplete($oldRevision::class));
        $this->assertTrue(PromoCampaigns::contractComplete(CartRewards::class));
        $this->assertGreaterThanOrEqual(2, CartRewards::REVISION);
    }
}

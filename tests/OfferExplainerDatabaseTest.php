<?php

namespace Modules\Sviat\BundleDeals;

use Aura\Sql\ExtendedPdo;
use Composer\Autoload\ClassLoader;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\CatalogSnapshot;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * «Перевірка» на живій MariaDB: показане збігається з BundleOffersHelper, решта — з причиною.
 * Фікстура в транзакції, що відкочується; без бази тест пропускається.
 */
class OfferExplainerDatabaseTest extends TestCase
{
    private const int MAIN = 990_000_201;
    private const int CHEAP = 990_000_202;
    private const int HIDDEN = 990_000_203;
    private const int OUT_OF_STOCK = 990_000_204;
    private const int PRICIER = 990_000_205;
    private const int RESERVE = 990_000_206;
    private const int DELETED = 990_000_207;

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private int $currencyId;
    /** @var array<string, mixed> */
    private array $stored = [];

    protected function setUp(): void
    {
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->prefix = (string) ServiceLocator::getInstance()->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__bundle_candidates LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць BundleDeals: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id BETWEEN :from AND :to",
            ['from' => self::MAIN, 'to' => self::DELETED]
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;
        $this->currencyId = (int) $this->pdo->fetchValue(
            "SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1"
        );

        $this->product(self::MAIN, 500, 3);
        $this->product(self::CHEAP, 380, 5);
        $this->product(self::HIDDEN, 100, 5, false);
        $this->product(self::OUT_OF_STOCK, 100, 0);
        $this->product(self::PRICIER, 600, 5);
        $this->product(self::RESERVE, 200, null);

        $position = 0;
        foreach ([self::CHEAP, self::HIDDEN, self::OUT_OF_STOCK, self::DELETED, self::PRICIER, self::RESERVE] as $candidate) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}sviat__bundle_candidates (product_id, candidate_product_id, rule_id, percent, position)
                 VALUES (:p, :c, NULL, 10, :position)",
                ['p' => self::MAIN, 'c' => $candidate, 'position' => $position++]
            );
        }

        $this->stored = [
            BundleSettings::PREFIX . 'enabled' => '0',
            BundleSettings::PREFIX . 'cheaper_only' => '1',
            BundleSettings::PREFIX . 'show_limit' => '1',
        ];
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
    }

    public function testShownReserveAndReasons(): void
    {
        $result = $this->explainer()->explain(self::MAIN);

        $this->assertSame(self::MAIN, (int) $result['main']->id);
        $this->assertSame([self::CHEAP], $this->ids($result['offers']), 'вимкнений модуль не ховає перевірку');
        $this->assertSame([self::RESERVE], $this->ids($result['reserve']));
        $this->assertSame([
            self::HIDDEN => OfferExplainer::HIDDEN,
            self::OUT_OF_STOCK => OfferExplainer::OUT_OF_STOCK,
            self::DELETED => OfferExplainer::HIDDEN,
            self::PRICIER => OfferExplainer::PRICIER,
        ], $result['rejected']);
        $this->assertCount(6, $result['candidates']);
    }

    /**
     * Сторінка товару відкривається з першим варіантом за in_stock_first (як getList), а блок з розпроданим
     * відкритим варіантом не показується. Від'ємний залишок in_stock_first рахує наявністю, тож перший —
     * розпроданий варіант 1000, хоч варіант 500 є: перевірка каже, що блоку немає, а не показує його для 500.
     */
    public function testSoldOutOpeningVariantShowsNoBlock(): void
    {
        $buyable = (int) $this->pdo->fetchValue("SELECT id FROM {$this->prefix}variants WHERE product_id = :p", ['p' => self::MAIN]);
        $this->pdo->perform("UPDATE {$this->prefix}variants SET position = 1 WHERE id = :id", ['id' => $buyable]);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id) VALUES (:p, 'bundle-test-sold', 1000, -1, 0, :currency)",
            ['p' => self::MAIN, 'currency' => $this->currencyId]
        );
        $sold = (int) $this->pdo->lastInsertId();
        $this->assertSame($sold, (int) ServiceLocator::getInstance()->getService(ProductsHelper::class)->getList(['id' => [self::MAIN]])[self::MAIN]->variant->id, 'контроль: getList відкриває розпроданий');

        $result = $this->explainer()->explain(self::MAIN);

        $this->assertTrue($result['main_sold_out']);
        $this->assertSame($sold, (int) $result['main']->variant->id);
        $this->assertSame([], $result['offers']);
        $this->assertSame([], $result['reserve']);
        $this->assertCount(6, $result['candidates']);
    }

    /** Контроль: основний у наявності — блок є, позначки немає. */
    public function testOpeningVariantInStockIsNotSoldOut(): void
    {
        $result = $this->explainer()->explain(self::MAIN);

        $this->assertFalse($result['main_sold_out']);
        $this->assertSame([self::CHEAP], $this->ids($result['offers']));
    }

    public function testPromoCandidateRejected(): void
    {
        $real = ServiceLocator::getInstance()->getService(ProductsHelper::class);
        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturnCallback(static function (...$args) use ($real) {
            $list = $real->getList(...$args);
            if (isset($list[self::RESERVE])) {
                $list[self::RESERVE]->sviat_promo_price_display_applied = true;
            }

            return $list;
        });

        $result = $this->explainer($products)->explain(self::MAIN);

        $this->assertSame([], $result['reserve']);
        $this->assertSame(OfferExplainer::PROMO, $result['rejected'][self::RESERVE] ?? null);
    }

    /**
     * Старий Promo без контракту CartRewards: кошик знижки набору не дає, вітрина блоку не показує.
     * Перевірка називає саме цю причину, а не «у запасі». Окремий процес — щоб клас контракту ще не
     * був завантажений.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOldPromoBlockingBundlesIsTheReason(): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $missing = new \ReflectionProperty(ClassLoader::class, 'missingClasses');
            $missing->setValue($loader, [CartRewards::class => true] + $missing->getValue($loader));
        }
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([
            'Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1],
            'Sviat/BundleDeals' => ['vendor' => 'Sviat', 'module_name' => 'BundleDeals', 'is_active' => 1],
        ]);

        $result = $this->explainer(promo: new PromoCampaigns($modules, static fn(): null => null))->explain(self::MAIN);

        $this->assertSame([], $result['offers']);
        $this->assertSame([], $result['reserve']);
        $this->assertSame(OfferExplainer::PROMO_OFF, $result['rejected'][self::CHEAP] ?? null);
        $this->assertSame(OfferExplainer::PROMO_OFF, $result['rejected'][self::RESERVE] ?? null);
        $this->assertSame(OfferExplainer::HIDDEN, $result['rejected'][self::HIDDEN] ?? null, 'власна причина товару важливіша');
    }

    /** Promo нижче за модуль у списку модулів пропозицій не вимикає: акції визначає контракт. */
    public function testPromoBelowModuleKeepsOffers(): void
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([
            'Sviat/BundleDeals' => ['vendor' => 'Sviat', 'module_name' => 'BundleDeals', 'is_active' => 1],
            'Sviat/Promo' => ['vendor' => 'Sviat', 'module_name' => 'Promo', 'is_active' => 1],
        ]);

        $result = $this->explainer(promo: new PromoCampaigns($modules, static fn(): null => null))->explain(self::MAIN);

        $this->assertNotSame(OfferExplainer::PROMO_OFF, $result['rejected'][self::CHEAP] ?? null);
        $this->assertNotSame([], $result['offers']);
    }

    /** Основний без варіанта: блоку немає, і перевірка каже про варіант, а не про відкинуті пропозиції. */
    public function testMainWithoutVariantSaysSo(): void
    {
        $this->pdo->perform("DELETE FROM {$this->prefix}variants WHERE product_id = :id", ['id' => self::MAIN]);

        $result = $this->explainer()->explain(self::MAIN);

        $this->assertTrue($result['no_variant']);
        $this->assertSame([], $result['offers']);
        $this->assertFalse($this->explainer()->explain(self::CHEAP)['no_variant']);
    }

    /** Прихованому основному перерахунок пропозицій не зберігає: причина — він сам, а не «ще не перераховано». */
    public function testPairForHiddenMainNamesTheMain(): void
    {
        $this->stored[BundleSettings::PREFIX . 'model_feature_id'] = '999999999';
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_candidates WHERE product_id = :id", ['id' => self::MAIN]);
        $this->assertNotSame(OfferExplainer::MAIN_HIDDEN, $this->explainer()->explainPair(self::MAIN, self::CHEAP), 'контроль: основний видно');

        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 0 WHERE id = :id", ['id' => self::MAIN]);

        $this->assertSame(OfferExplainer::MAIN_HIDDEN, $this->explainer()->explainPair(self::MAIN, self::CHEAP));
    }

    public function testFindProductsByIdAndSku(): void
    {
        $explainer = $this->explainer();

        $this->assertSame([self::CHEAP], array_keys($explainer->findProducts((string) self::CHEAP)));
        $this->assertSame([self::PRICIER], array_keys($explainer->findProducts('bundle-test-' . self::PRICIER)));
        $this->assertSame([], $explainer->findProducts('   '));
    }

    public function testPairAlreadyStoredHasNoReason(): void
    {
        $this->assertNull($this->explainer()->explainPair(self::MAIN, self::CHEAP));
        $this->assertSame(OfferExplainer::NOT_CONFIGURED, $this->explainer()->explainPair(self::MAIN, self::MAIN));
    }

    private function explainer(?ProductsHelper $products = null, ?PromoCampaigns $promo = null): OfferExplainer
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->stored[$name] ?? null);
        $bundleSettings = new BundleSettings($settings);
        $locator = ServiceLocator::getInstance();
        $products ??= $locator->getService(ProductsHelper::class);
        $modules = $this->createStub(Modules::class);
        $modules->method('isActiveModule')->willReturn(false);
        $promo ??= new PromoCampaigns($modules, static fn(): null => null);

        return new OfferExplainer(
            $locator->getService(QueryFactory::class),
            $locator->getService(EntityFactory::class),
            $products,
            new BundleOffersHelper(new StoredCandidates($locator->getService(QueryFactory::class)), $products, $bundleSettings, $promo, new BundlePrice($locator->getService(EntityFactory::class))),
            $bundleSettings,
            new CandidateMatcher(),
            $promo,
            new StoredCandidates($locator->getService(QueryFactory::class)),
            new CatalogSnapshot($locator->getService(QueryFactory::class), $locator->getService(Database::class)),
            new BundleRules($locator->getService(EntityFactory::class)),
        );
    }

    /**
     * @param object[] $products
     * @return int[]
     */
    private function ids(array $products): array
    {
        return array_map(static fn(object $product): int => (int) $product->id, $products);
    }

    private function product(int $id, float $price, ?int $stock, bool $visible = true): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products (id, url, brand_id, name, visible, meta_title, meta_keywords, meta_description, external_id, main_category_id)
             VALUES (:id, :url, 0, 'bundle-test', :visible, '', '', '', '', 0)",
            ['id' => $id, 'url' => 'bundle-test-' . $id, 'visible' => (int) $visible]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id)
             VALUES (:p, :sku, :price, :stock, 0, :currency)",
            ['p' => $id, 'sku' => 'bundle-test-' . $id, 'price' => $price, 'stock' => $stock, 'currency' => $this->currencyId]
        );
    }
}

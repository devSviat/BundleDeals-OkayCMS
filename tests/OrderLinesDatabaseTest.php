<?php

namespace Modules\Sviat\BundleDeals;

require_once __DIR__ . '/Support/ModuleTestCase.php';

use Aura\Sql\ExtendedPdo;
use Okay\Core\Cart;
use Okay\Core\Config;
use Okay\Core\Discounts;
use Okay\Core\EntityFactory;
use Okay\Core\FrontTranslations;
use Okay\Core\Modules\Extender\ChainExtender;
use Okay\Core\Modules\Modules;
use Okay\Core\QueryFactory;
use Okay\Core\Request;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Helpers\CartHelper;
use Okay\Helpers\DiscountsHelper;
use Okay\Helpers\MainHelper;
use Okay\Helpers\MoneyHelper;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Extenders\CartExtender;
use Okay\Modules\Sviat\BundleDeals\Extenders\FrontExtender;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\OrderLinesRecorder;
use Psr\Log\NullLogger;
use Modules\Sviat\BundleDeals\Support\ModuleTestCase;

/**
 * Позначка набору в замовленні: CartHelper::prepareCart + cartToOrder ядра на живій MariaDB.
 * Замовлення, позиції й позначки — у транзакції, що відкочується; листів і оплат немає.
 * Без бази чи таблиць модуля тест пропускається.
 */
class OrderLinesDatabaseTest extends ModuleTestCase
{
    private const int MAIN = 990_000_301;
    private const int DISCOUNTED = 990_000_302;
    private const int FROM_BLOCK = 990_000_303;
    private const int PLAIN = 990_000_304;
    private const int ABSENT_MAIN = 990_000_305;

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private int $currencyId;
    private int $orderId;
    /** @var array<int, int> товар → варіант */
    private array $variants = [];
    /** @var array<string, mixed>|null */
    private ?array $savedTriggers = null;
    private ?array $savedSession = null;
    /** @var list<string> */
    private array $addedTranslations = [];
    /** @var array<string, mixed>|null */
    private ?array $savedSigns = null;

    protected function setUp(): void
    {
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->prefix = (string) ServiceLocator::getInstance()->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__bundle_order_lines LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць BundleDeals: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);
        $ids = implode(',', [self::MAIN, self::DISCOUNTED, self::FROM_BLOCK, self::PLAIN, self::ABSENT_MAIN]);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id IN ($ids)"
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->currencyId = (int) $this->pdo->fetchValue(
            "SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1"
        );
        $this->product(self::MAIN, 500);
        $this->product(self::DISCOUNTED, 380);
        $this->product(self::FROM_BLOCK, 200);
        $this->product(self::PLAIN, 100);
        $this->product(self::ABSENT_MAIN, 600);
        $this->candidate(self::MAIN, self::DISCOUNTED, 10, 7);
        $this->candidate(self::MAIN, self::FROM_BLOCK, 0, 8);
        $this->candidate(self::ABSENT_MAIN, self::PLAIN, 0, null);

        $this->pdo->perform(
            "INSERT INTO {$this->prefix}orders (name, email, url, analytics_sent, date) VALUES ('bundle-test', '', :url, 1, NOW())",
            ['url' => 'bundle-test-' . bin2hex(random_bytes(6))]
        );
        $this->orderId = (int) $this->pdo->lastInsertId();

        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];

        $locator = ServiceLocator::getInstance();
        $translations = $locator->getService(FrontTranslations::class);
        foreach (['name', 'description'] as $part) {
            $key = 'discount_' . CartBundleDiscounts::SIGN . "_{$part}";
            if (!isset($translations->$key)) {
                $translations->addTranslation($key, CartBundleDiscounts::SIGN . " {$part}");
                $this->addedTranslations[] = $key;
            }
        }
        $discounts = $locator->getService(Discounts::class);
        $this->savedSigns = new \ReflectionProperty(Discounts::class, 'signs')->getValue($discounts);
        if (!isset($this->savedSigns['purchase'][CartBundleDiscounts::SIGN])) {
            $discounts->registerPurchaseSign(CartBundleDiscounts::SIGN, 'discount_' . CartBundleDiscounts::SIGN . '_name', 'discount_' . CartBundleDiscounts::SIGN . '_description');
        }

        $this->savedTriggers = \Closure::bind(static fn() => ChainExtender::$triggers, null, ChainExtender::class)();
        $this->replaceServiceInContainer(CartExtender::class, $this->extender());
    }

    protected function tearDown(): void
    {
        if ($this->savedTriggers !== null) {
            $saved = $this->savedTriggers;
            \Closure::bind(static function () use ($saved): void {
                ChainExtender::$triggers = $saved;
            }, null, ChainExtender::class)();
        }
        if ($this->savedSigns !== null) {
            new \ReflectionProperty(Discounts::class, 'signs')->setValue(ServiceLocator::getInstance()->getService(Discounts::class), $this->savedSigns);
        }
        if ($this->savedSession !== null) {
            $_SESSION = $this->savedSession;
        }
        unset($_COOKIE['shopping_cart']);
        if ($this->addedTranslations !== []) {
            $translations = ServiceLocator::getInstance()->getService(FrontTranslations::class);
            foreach ($this->addedTranslations as $key) {
                unset($translations->$key);
            }
        }
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
        parent::tearDown();
    }

    public function testOrderLinesWrittenForDiscountAndOrigin(): void
    {
        $cart = $this->cartOf(self::MAIN, self::DISCOUNTED, self::FROM_BLOCK, self::PLAIN);
        $_SESSION[BundleOrigins::SESSION_KEY] = [self::FROM_BLOCK => self::MAIN];

        $prepared = $this->toOrder($cart);

        $this->assertSame([
            [$this->purchaseIdOf($prepared, self::DISCOUNTED), self::MAIN, 7, 10],
            [$this->purchaseIdOf($prepared, self::FROM_BLOCK), self::MAIN, 8, 0],
        ], $this->lines());
    }

    public function testOriginsOfOrderedProductsAreForgotten(): void
    {
        $cart = $this->cartOf(self::MAIN, self::FROM_BLOCK);
        $_SESSION[BundleOrigins::SESSION_KEY] = [self::FROM_BLOCK => self::MAIN, self::ABSENT_MAIN + 1 => self::MAIN];

        $this->toOrder($cart);

        $this->assertSame([self::ABSENT_MAIN + 1 => self::MAIN], $_SESSION[BundleOrigins::SESSION_KEY]);
    }

    /** Сесію пише браузер: основний, якого немає в замовленні, чи пара поза таблицею кандидатів — не позначка. */
    public function testSpoofedOriginsAreIgnored(): void
    {
        $cart = $this->cartOf(self::MAIN, self::FROM_BLOCK, self::PLAIN);
        $_SESSION[BundleOrigins::SESSION_KEY] = [
            self::PLAIN => self::ABSENT_MAIN,
            self::MAIN => self::FROM_BLOCK,
        ];

        $this->toOrder($cart);

        $this->assertSame([], $this->lines());
    }

    /** Пара із сесії справжня, але позиція отримала знижку від іншого основного: позначка — за знижкою. */
    public function testDiscountLineTakesMainFromCartNotSession(): void
    {
        $this->candidate(self::FROM_BLOCK, self::DISCOUNTED, 0, null);
        $cart = $this->cartOf(self::MAIN, self::DISCOUNTED, self::FROM_BLOCK);
        $_SESSION[BundleOrigins::SESSION_KEY] = [self::DISCOUNTED => self::FROM_BLOCK];

        $prepared = $this->toOrder($cart);

        $this->assertSame([[$this->purchaseIdOf($prepared, self::DISCOUNTED), self::MAIN, 7, 10]], $this->lines());
    }

    /**
     * Звіт сумує позначені позиції, тож позначка лише там, де покупка справді з набору: знижку
     * набору отримав один варіант із двох, другий без знижки не позначається; позначка блоку — одна
     * позиція товару, а не кожен його варіант.
     */
    public function testOnlyBundleLinesAreMarked(): void
    {
        $cart = $this->cartOf(self::MAIN, self::DISCOUNTED, self::FROM_BLOCK);
        $cart->addItem($this->extraVariant(self::DISCOUNTED, 350));
        $cart->addItem($this->extraVariant(self::FROM_BLOCK, 210));
        $_SESSION[BundleOrigins::SESSION_KEY] = [self::DISCOUNTED => self::MAIN, self::FROM_BLOCK => self::MAIN];

        $this->toOrder($cart);

        $byProduct = $this->pdo->fetchPairs(
            "SELECT pu.product_id, COUNT(*) FROM {$this->prefix}sviat__bundle_order_lines bol
             INNER JOIN {$this->prefix}purchases pu ON pu.id = bol.purchase_id
             WHERE bol.order_id = :order GROUP BY pu.product_id",
            ['order' => $this->orderId]
        );
        $this->assertEquals([self::DISCOUNTED => 1, self::FROM_BLOCK => 1], $byProduct);
    }

    public function testRepeatedCallDoesNotDuplicate(): void
    {
        $cart = $this->cartOf(self::MAIN, self::DISCOUNTED, self::FROM_BLOCK);
        $_SESSION[BundleOrigins::SESSION_KEY] = [self::FROM_BLOCK => self::MAIN];

        $prepared = $this->toOrder($cart);
        $_SESSION[BundleOrigins::SESSION_KEY] = [self::FROM_BLOCK => self::MAIN];
        $this->extender()->recordOrderLines($prepared, $prepared, $this->orderId);

        $this->assertCount(2, $this->lines());
    }

    private function toOrder(Cart $cart): Cart
    {
        new ChainExtender()->newExtension(CartHelper::class, 'cartToOrder', CartExtender::class, 'recordOrderLines');
        // Повний CartHelper тестовий контейнер не збирає (плагіни Smarty), а цим двом методам
        // потрібна лише фабрика сутностей.
        $helper = new \ReflectionClass(CartHelper::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty(CartHelper::class, 'entityFactory')->setValue($helper, ServiceLocator::getInstance()->getService(EntityFactory::class));

        return $helper->cartToOrder($helper->prepareCart($cart, $this->orderId), $this->orderId);
    }

    /** @return list<array{int, int, ?int, int}> */
    private function lines(): array
    {
        $rows = $this->pdo->fetchAll(
            "SELECT purchase_id, main_product_id, rule_id, percent FROM {$this->prefix}sviat__bundle_order_lines
             WHERE order_id = :order ORDER BY purchase_id",
            ['order' => $this->orderId]
        );

        return array_map(static fn(array $row): array => [
            (int) $row['purchase_id'],
            (int) $row['main_product_id'],
            $row['rule_id'] !== null ? (int) $row['rule_id'] : null,
            (int) $row['percent'],
        ], $rows);
    }

    private function purchaseIdOf(Cart $cart, int $productId): int
    {
        foreach ($cart->purchases as $i => $purchase) {
            if ((int) $purchase->product_id === $productId) {
                return (int) $cart->purchasesToDB[$i]->id;
            }
        }
        $this->fail("у замовленні немає товару $productId");
    }

    private function cartOf(int ...$productIds): Cart
    {
        $chain = new ChainExtender();
        $chain->newExtension(Cart::class, 'attachDiscounts', CartExtender::class, 'attachBundleDiscounts');
        $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', CartExtender::class, 'appendBundleSet');

        $locator = ServiceLocator::getInstance();
        $cart = new Cart(
            $locator->getService(EntityFactory::class),
            $locator->getService(Settings::class),
            $locator->getService(ProductsHelper::class),
            $locator->getService(MoneyHelper::class),
            $locator->getService(MainHelper::class),
            $locator->getService(Discounts::class),
            $locator->getService(DiscountsHelper::class),
        );
        foreach ($productIds as $productId) {
            $cart->addItem($this->variants[$productId]);
        }

        return $cart;
    }

    private function extender(): CartExtender
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static fn($name): ?string => $name === BundleSettings::PREFIX . 'enabled' ? '1' : null);
        $locator = ServiceLocator::getInstance();

        $bundleSettings = new BundleSettings($settings);
        $entities = $locator->getService(EntityFactory::class);
        $discounts = new CartBundleDiscounts($bundleSettings, $entities, new BundlePrice($entities), $this->noPromo(), new NullLogger());
        $origins = new BundleOrigins(new Request());

        return new CartExtender($discounts, new OrderLinesRecorder($bundleSettings, $entities, $discounts, $origins), $origins, new NullLogger());
    }

    /** Promo не запущено: порядок модулів не заважає, подарунків Promo немає. */
    private function noPromo(): PromoCampaigns
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([]);
        $modules->method('isActiveModule')->willReturn(false);

        return new PromoCampaigns($modules);
    }

    private function candidate(int $main, int $candidate, int $percent, ?int $ruleId): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__bundle_candidates (product_id, candidate_product_id, rule_id, percent, position)
             VALUES (:p, :c, :rule, :percent, 0)",
            ['p' => $main, 'c' => $candidate, 'rule' => $ruleId, 'percent' => $percent]
        );
    }

    private function product(int $id, float $price): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products (id, url, brand_id, name, visible, meta_title, meta_keywords, meta_description, external_id, main_category_id)
             VALUES (:id, :url, 0, :name, 1, '', '', '', '', 0)",
            ['id' => $id, 'url' => 'bundle-test-' . $id, 'name' => 'bundle-test-' . $id]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id)
             VALUES (:p, :sku, :price, 5, 0, :currency)",
            ['p' => $id, 'sku' => 'bundle-test-' . $id, 'price' => $price, 'currency' => $this->currencyId]
        );
        $variantId = (int) $this->pdo->lastInsertId();
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}lang_products (lang_id, product_id, name)
             SELECT id, :id, :name FROM {$this->prefix}languages",
            ['id' => $id, 'name' => 'bundle-test-' . $id]
        );
        $this->variants[$id] = $variantId;
    }

    private function extraVariant(int $productId, float $price): int
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id)
             VALUES (:p, :sku, :price, 5, 1, :currency)",
            ['p' => $productId, 'sku' => 'bundle-test-extra-' . $productId, 'price' => $price, 'currency' => $this->currencyId]
        );

        return (int) $this->pdo->lastInsertId();
    }
}

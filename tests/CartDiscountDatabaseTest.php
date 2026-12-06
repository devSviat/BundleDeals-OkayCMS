<?php

namespace Modules\Sviat\BundleDeals;

require_once __DIR__ . '/Support/ModuleTestCase.php';

use Aura\Sql\ExtendedPdo;
use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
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
use Okay\Helpers\DiscountsHelper;
use Okay\Helpers\MainHelper;
use Okay\Helpers\MoneyHelper;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Extenders\CartExtender;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\OrderLinesRecorder;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;
use Psr\Log\NullLogger;
use Modules\Sviat\BundleDeals\Support\ModuleTestCase;

/**
 * Знижка набору в справжньому кошику ядра (Cart::addItem, сесія тесту) на живій MariaDB.
 * Фікстури — у транзакції, що відкочується; замовлень не створює, назовні нічого не шле.
 * Без бази чи таблиць модуля тест пропускається.
 */
class CartDiscountDatabaseTest extends ModuleTestCase
{
    private const int MAIN = 990_000_201;
    private const int CANDIDATE = 990_000_202;
    private const int HIDDEN = 990_000_203;
    private const int OTHER_MAIN = 990_000_204;

    private const array TRIGGERS = [
        Cart::class . '::attachDiscounts',
        DiscountsHelper::class . '::getPurchaseSets',
    ];

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private int $currencyId;
    /** @var array<int, int> товар → варіант */
    private array $variants = [];
    /** @var array<string, mixed> */
    private array $stored = [];
    /** @var array<string, mixed>|null тригери ChainExtender до тесту */
    private ?array $savedTriggers = null;
    private ?array $savedSession = null;
    /** @var list<string> */
    private array $addedTranslations = [];
    /** @var array<string, mixed>|null знаки знижок ядра до тесту */
    private ?array $savedSigns = null;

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
        $ids = implode(',', [self::MAIN, self::CANDIDATE, self::HIDDEN, self::OTHER_MAIN]);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id IN ($ids)"
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->currencyId = (int) $this->pdo->fetchValue(
            "SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1"
        );
        $this->product(self::MAIN, 500, 3);
        $this->product(self::CANDIDATE, 380, 5);
        $this->product(self::HIDDEN, 100, 5, false);
        $this->product(self::OTHER_MAIN, 450, 3);
        $this->candidate(self::MAIN, self::CANDIDATE, 10);
        $this->candidate(self::MAIN, self::HIDDEN, 10);
        $this->candidate(self::OTHER_MAIN, self::CANDIDATE, 20);

        $this->stored = [BundleSettings::PREFIX . 'enabled' => '1'];

        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];

        $locator = ServiceLocator::getInstance();
        // Переклади модулів тестовий контейнер не вантажить, а без назви знижки ядро кличе strtr(null).
        $translations = $locator->getService(FrontTranslations::class);
        foreach ([CartBundleDiscounts::SIGN, 'sviat_promo'] as $sign) {
            foreach (['name', 'description'] as $part) {
                $key = "discount_{$sign}_{$part}";
                if (!isset($translations->$key)) {
                    $translations->addTranslation($key, "{$sign} {$part}");
                    $this->addedTranslations[] = $key;
                }
            }
        }
        $this->replaceServiceInContainer(CartExtender::class, $this->cartExtender());
        $discounts = $locator->getService(Discounts::class);
        $this->savedSigns = new \ReflectionProperty(Discounts::class, 'signs')->getValue($discounts);
        foreach ([CartBundleDiscounts::SIGN, 'sviat_promo'] as $sign) {
            if (!isset($this->savedSigns['purchase'][$sign])) {
                $discounts->registerPurchaseSign($sign, 'discount_' . $sign . '_name', 'discount_' . $sign . '_description');
            }
        }

        $this->savedTriggers = \Closure::bind(static fn() => ChainExtender::$triggers, null, ChainExtender::class)();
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

    public function testPairGetsDiscount(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);

        $candidate = $this->purchaseOf($cart, self::CANDIDATE);
        $this->assertSame(342.0, (float) $candidate->price);
        $this->assertSame([CartBundleDiscounts::SIGN], array_map(static fn($d) => $d->sign, $candidate->discounts));
        $this->assertSame('bundle-test-' . self::MAIN, $candidate->availableDiscounts[CartBundleDiscounts::SIGN]->langParts['main']);
        $this->assertSame(500.0, (float) $this->purchaseOf($cart, self::MAIN)->price, 'основний за повну ціну');
        $this->assertSame(842.0, (float) $cart->undiscounted_total_price);
    }

    /**
     * Тема друкує назву знижки без |escape (кошик, замовлення, лист), а адмінка — з |escape.
     * Тож розмітку з назви товару прибираємо, а не кодуємо: інакше в адмінці було б «&amp;lt;».
     */
    public function testMarkupInMainNameNeverReachesDiscountName(): void
    {
        $this->pdo->perform(
            "UPDATE {$this->prefix}lang_products SET name = :name WHERE product_id = :id",
            ['id' => self::MAIN, 'name' => 'Набір <img src=x onerror=alert(1)> & "подарунок"']
        );
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);

        $main = $this->purchaseOf($cart, self::CANDIDATE)->availableDiscounts[CartBundleDiscounts::SIGN]->langParts['main'];
        $this->assertSame('Набір img src=x onerror=alert(1) & "подарунок"', $main);
    }

    public function testMainRemovedDropsDiscount(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);
        $cart->deleteItem($this->variants[self::MAIN]);

        $candidate = $this->purchaseOf($cart, self::CANDIDATE);
        $this->assertSame(380.0, (float) $candidate->price);
        $this->assertArrayNotHasKey(CartBundleDiscounts::SIGN, $candidate->availableDiscounts);
    }

    public function testPartialCoverage(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE], 2);

        $this->assertSame(361.0, (float) $this->purchaseOf($cart, self::CANDIDATE)->price, '38 грн на одну з двох одиниць');
    }

    /**
     * Ціна одиниці зі знижкою набору — у точності основної валюти: замовлення пише ціну позиції
     * в ній і рахує суму з неї, тож сума кошика мусить бути з тих самих цін. Два кандидати по
     * 245 ₴ −10 % у гривневому магазині: 221 + 221, а не 220,5 + 220,5.
     */
    public function testCartTotalEqualsOrderTotal(): void
    {
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_candidates WHERE product_id = :id", ['id' => self::OTHER_MAIN]);
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 1500 WHERE id = :id", ['id' => $this->variants[self::MAIN]]);
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 245 WHERE id IN (:a, :b)", ['a' => $this->variants[self::CANDIDATE], 'b' => $this->variants[self::OTHER_MAIN]]);
        $this->candidate(self::MAIN, self::OTHER_MAIN, 10);
        $precision = (int) $this->pdo->fetchValue("SELECT cents FROM {$this->prefix}currencies WHERE id = :id", ['id' => $this->currencyId]);

        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);
        $cart->addItem($this->variants[self::OTHER_MAIN]);

        $order = 0.0;
        foreach ($cart->purchases as $purchase) {
            $this->assertSame(round((float) $purchase->price, $precision), round((float) $purchase->price, 6), 'ціна одиниці в точності валюти');
            $order += round((float) $purchase->price, $precision) * (int) $purchase->amount;
        }
        $this->assertSame([CartBundleDiscounts::SIGN], array_map(static fn($d) => $d->sign, $this->purchaseOf($cart, self::OTHER_MAIN)->discounts));
        $this->assertEqualsWithDelta($order, (float) $cart->total_price, 0.000001, 'сума кошика = сума замовлення');
        $this->assertEqualsWithDelta(1500 + 2 * round(220.5, $precision), (float) $cart->total_price, 0.000001);
    }

    /**
     * Рішення власника 06.12, строго по парах: основний ×1 з 30 % і інший ×5 з 10 % покривають
     * шість одиниць кандидата по 400 ₴ на 1 × 120 + 5 × 40 = 320 ₴, а не 6 × 120.
     */
    public function testSeveralMainsCoverStrictlyPerPair(): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 400, stock = 10 WHERE id = :id", ['id' => $this->variants[self::CANDIDATE]]);
        $this->pdo->perform("UPDATE {$this->prefix}variants SET stock = 10 WHERE id = :id", ['id' => $this->variants[self::OTHER_MAIN]]);
        $this->pdo->perform("UPDATE {$this->prefix}sviat__bundle_candidates SET percent = 30 WHERE product_id = :id", ['id' => self::MAIN]);
        $this->pdo->perform("UPDATE {$this->prefix}sviat__bundle_candidates SET percent = 10 WHERE product_id = :id", ['id' => self::OTHER_MAIN]);

        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::OTHER_MAIN], 5);
        $cart->addItem($this->variants[self::CANDIDATE], 6);

        $precision = (int) $this->pdo->fetchValue("SELECT cents FROM {$this->prefix}currencies WHERE id = :id", ['id' => $this->currencyId]);
        $candidate = $this->purchaseOf($cart, self::CANDIDATE);
        // Знижка усереднюється на одиницю, ціна одиниці — в точності валюти.
        $this->assertEqualsWithDelta(6 * round(400 - 320 / 6, $precision), (float) $candidate->meta->total_price, 0.000001);
        $this->assertSame('bundle-test-' . self::MAIN, $candidate->availableDiscounts[CartBundleDiscounts::SIGN]->langParts['main'], 'назва — від основного з найбільшим відсотком');
    }

    public function testMaxPercentOfSeveralMains(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::OTHER_MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);

        $candidate = $this->purchaseOf($cart, self::CANDIDATE);
        $this->assertSame(304.0, (float) $candidate->price);
        $this->assertSame('bundle-test-' . self::OTHER_MAIN, $candidate->availableDiscounts[CartBundleDiscounts::SIGN]->langParts['main']);
    }

    public function testHiddenCandidateInCartNoDiscount(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::HIDDEN]);

        $this->assertSame(100.0, (float) $this->purchaseOf($cart, self::HIDDEN)->price);
    }

    /** Таблиця кандидатів застаріла: основний відтоді сховали, а кошик пам'ятає його з минулого візиту. */
    public function testHiddenMainGivesNoDiscountOnNextVisit(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);
        $this->assertSame(342.0, (float) $this->purchaseOf($cart, self::CANDIDATE)->price, 'контроль: до приховування знижка є');

        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 0 WHERE id = :id", ['id' => self::MAIN]);
        $cart->getPurchases($_SESSION['shopping_cart']);

        $this->assertSame(380.0, (float) $this->purchaseOf($cart, self::CANDIDATE)->price);
    }

    public function testSoldOutCandidateLosesDiscountOnNextVisit(): void
    {
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);

        $this->pdo->perform("UPDATE {$this->prefix}variants SET stock = 0 WHERE product_id = :id", ['id' => self::CANDIDATE]);
        $cart->getPurchases($_SESSION['shopping_cart']);

        $this->assertSame(380.0, (float) $this->purchaseOf($cart, self::CANDIDATE)->price);
    }

    public function testDisabledModuleNoDiscount(): void
    {
        $this->stored[BundleSettings::PREFIX . 'enabled'] = '0';
        $cart = $this->cart();
        $cart->addItem($this->variants[self::MAIN]);
        $cart->addItem($this->variants[self::CANDIDATE]);

        $this->assertSame(380.0, (float) $this->purchaseOf($cart, self::CANDIDATE)->price);
    }

    /**
     * Ціна, обіцяна блоком на сторінці товару, — та сама, що порахує кошик. Пара зі справжніх
     * товарів каталогу стенда; у таблицю кандидатів вона пишеться лише в цій транзакції.
     */
    public function testBlockPriceEqualsCartPrice(): void
    {
        $percent = 15;
        $live = "FROM {$this->prefix}products p
             INNER JOIN {$this->prefix}variants v ON v.id = (
                 SELECT fv.id FROM {$this->prefix}variants fv WHERE fv.product_id = p.id
                 ORDER BY IF(fv.stock = 0, 0, 1) DESC, fv.position, fv.id LIMIT 1
             )
             WHERE p.visible = 1 AND p.id < :fixtures AND v.stock > 0 AND v.price > 0 AND v.currency_id = :currency";
        $bind = ['currency' => $this->currencyId, 'fixtures' => self::MAIN];
        $main = $this->pdo->fetchOne("SELECT p.id AS product_id, v.id AS variant_id, v.price {$live} ORDER BY v.price DESC LIMIT 1", $bind);
        // Найкраще перевіряє округлення ціна, у якої знижка набору дає дробові копійки.
        $offer = $main ? $this->pdo->fetchOne(
            "SELECT p.id AS product_id, v.id AS variant_id, v.price {$live} AND p.id <> :main AND v.price <= :main_price
             ORDER BY ROUND(v.price * {$percent}) % 100 <> 0 DESC, v.price DESC LIMIT 1",
            $bind + ['main' => $main['product_id'], 'main_price' => $main['price']]
        ) : false;
        if (!$main || !$offer) {
            $this->markTestSkipped('на стенді немає двох видимих товарів у наявності');
        }
        $this->candidate((int) $main['product_id'], (int) $offer['product_id'], $percent);

        $block = $this->offersHelper()->forProduct((object) [
            'id' => (int) $main['product_id'],
            'variant' => (object) ['id' => (int) $main['variant_id'], 'price' => (float) $main['price']],
        ]);
        $this->assertCount(1, $block['offers']);
        $this->assertSame((int) $offer['variant_id'], (int) $block['offers'][0]->variant->id);

        $cart = $this->cart();
        $cart->addItem((int) $main['variant_id']);
        $cart->addItem((int) $offer['variant_id']);

        $line = $this->purchaseOf($cart, (int) $offer['product_id']);
        $this->assertSame([CartBundleDiscounts::SIGN], array_map(static fn($d) => $d->sign, $line->discounts));
        $this->assertSame($block['offers'][0]->bundle_price, round((float) $line->price, 2));
    }

    private function cart(): Cart
    {
        $chain = new ChainExtender();
        $chain->newExtension(Cart::class, 'attachDiscounts', CartExtender::class, 'attachBundleDiscounts');
        $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', CartExtender::class, 'appendBundleSet');

        $locator = ServiceLocator::getInstance();

        return new Cart(
            $locator->getService(EntityFactory::class),
            $locator->getService(Settings::class),
            $locator->getService(ProductsHelper::class),
            $locator->getService(MoneyHelper::class),
            $locator->getService(MainHelper::class),
            $locator->getService(Discounts::class),
            $locator->getService(DiscountsHelper::class),
        );
    }

    private function settings(): BundleSettings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->stored[$name] ?? null);

        return new BundleSettings($settings);
    }

    private function offersHelper(): BundleOffersHelper
    {
        $locator = ServiceLocator::getInstance();
        $modules = $this->createStub(Modules::class);
        $modules->method('isActiveModule')->willReturn(false);

        return new BundleOffersHelper(
            new StoredCandidates($locator->getService(QueryFactory::class)),
            $locator->getService(ProductsHelper::class),
            $this->settings(),
            new PromoCampaigns($modules),
            new BundlePrice($locator->getService(EntityFactory::class)),
        );
    }

    private function cartExtender(): CartExtender
    {
        $entities = ServiceLocator::getInstance()->getService(EntityFactory::class);
        $discounts = new CartBundleDiscounts($this->settings(), $entities, new BundlePrice($entities), $this->noPromo(), new NullLogger());
        $origins = new BundleOrigins(new Request());

        return new CartExtender($discounts, new OrderLinesRecorder($this->settings(), $entities, $discounts, $origins), $origins, new NullLogger());
    }

    /** Promo не запущено: порядок модулів не заважає, подарунків Promo немає. */
    private function noPromo(): PromoCampaigns
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([]);
        $modules->method('isActiveModule')->willReturn(false);

        return new PromoCampaigns($modules);
    }

    private function purchaseOf(Cart $cart, int $productId): Purchase
    {
        foreach ($cart->purchases as $purchase) {
            if ((int) $purchase->product_id === $productId) {
                return $purchase;
            }
        }
        $this->fail("у кошику немає товару $productId");
    }

    private function candidate(int $main, int $candidate, int $percent): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__bundle_candidates (product_id, candidate_product_id, rule_id, percent, position)
             VALUES (:p, :c, NULL, :percent, 0)",
            ['p' => $main, 'c' => $candidate, 'percent' => $percent]
        );
    }

    private function product(int $id, float $price, ?int $stock, bool $visible = true): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products (id, url, brand_id, name, visible, meta_title, meta_keywords, meta_description, external_id, main_category_id)
             VALUES (:id, :url, 0, :name, :visible, '', '', '', '', 0)",
            ['id' => $id, 'url' => 'bundle-test-' . $id, 'name' => 'bundle-test-' . $id, 'visible' => (int) $visible]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id)
             VALUES (:p, :sku, :price, :stock, 0, :currency)",
            ['p' => $id, 'sku' => 'bundle-test-' . $id, 'price' => $price, 'stock' => $stock, 'currency' => $this->currencyId]
        );
        $variantId = (int) $this->pdo->lastInsertId();
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}lang_products (lang_id, product_id, name)
             SELECT id, :id, :name FROM {$this->prefix}languages",
            ['id' => $id, 'name' => 'bundle-test-' . $id]
        );
        $this->variants[$id] = $variantId;
    }
}

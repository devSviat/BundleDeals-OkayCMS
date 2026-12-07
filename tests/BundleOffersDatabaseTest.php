<?php

namespace Modules\Sviat\BundleDeals;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;
use PHPUnit\Framework\TestCase;

/**
 * Дані блоку на живій MariaDB: власні товари з id, яких немає в каталозі, у транзакції,
 * що відкочується; без бази чи таблиць модуля тест пропускається.
 */
class BundleOffersDatabaseTest extends TestCase
{
    private const int MAIN = 990_000_101;
    private const int CHEAP = 990_000_102;
    private const int HIDDEN = 990_000_103;
    private const int OUT_OF_STOCK = 990_000_104;
    private const int PRICIER = 990_000_105;
    private const int UNLIMITED = 990_000_106;
    private const int DELETED = 990_000_107;
    private const int CHEAPEST = 990_000_108;

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private int $currencyId;
    private int $mainVariantId;
    /** @var array<string, mixed> */
    private array $stored = [];
    private bool $promoActive = true;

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
        $ids = implode(',', [self::MAIN, self::CHEAP, self::HIDDEN, self::OUT_OF_STOCK, self::PRICIER, self::UNLIMITED, self::DELETED, self::CHEAPEST]);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id IN ($ids)"
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->currencyId = (int) $this->pdo->fetchValue(
            "SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1"
        );

        $this->mainVariantId = $this->product(self::MAIN, 500, 3);
        $this->product(self::CHEAP, 380, 5);
        $this->product(self::HIDDEN, 100, 5, false);
        $this->product(self::OUT_OF_STOCK, 100, 0);
        $this->product(self::PRICIER, 600, 5);
        $this->product(self::UNLIMITED, 200, null);
        $this->product(self::CHEAPEST, 50, 1);

        $position = 0;
        foreach ([
            self::CHEAP => 10,
            self::HIDDEN => 10,
            self::OUT_OF_STOCK => 10,
            self::DELETED => 10,
            self::PRICIER => 10,
            self::UNLIMITED => 15,
            self::CHEAPEST => 0,
        ] as $candidate => $percent) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}sviat__bundle_candidates (product_id, candidate_product_id, rule_id, percent, position)
                 VALUES (:p, :c, NULL, :percent, :position)",
                ['p' => self::MAIN, 'c' => $candidate, 'percent' => $percent, 'position' => $position++]
            );
        }

        $this->stored = [
            BundleSettings::PREFIX . 'enabled' => '1',
            BundleSettings::PREFIX . 'cheaper_only' => '0',
            BundleSettings::PREFIX . 'show_limit' => '6',
        ];
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
    }

    public function testHiddenOrOutOfStockCandidateSkipped(): void
    {
        $result = $this->helper()->forProduct($this->main());

        $this->assertSame([self::CHEAP, self::PRICIER, self::UNLIMITED, self::CHEAPEST], $this->ids($result['offers']));
    }

    /** Контроль: той самий товар, щойно його показали й поповнили, повертається в блок. */
    public function testHiddenCandidateReturnsWhenVisibleAndInStock(): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 1 WHERE id = :id", ['id' => self::HIDDEN]);
        $this->pdo->perform("UPDATE {$this->prefix}variants SET stock = 2 WHERE product_id = :id", ['id' => self::OUT_OF_STOCK]);

        $result = $this->helper()->forProduct($this->main());

        $this->assertSame(
            [self::CHEAP, self::HIDDEN, self::OUT_OF_STOCK, self::PRICIER, self::UNLIMITED, self::CHEAPEST],
            $this->ids($result['offers'])
        );
    }

    public function testCheaperOnly(): void
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';

        $result = $this->helper()->forProduct($this->main());

        $this->assertSame([self::CHEAP, self::UNLIMITED, self::CHEAPEST], $this->ids($result['offers']));
    }

    /**
     * «Лише дешевші» — те саме правило, що й у перерахунку: пропозиція лишається, якщо її тримає хоч один
     * варіант основного. Для решти варіантів її ховає JS за bundle_main_variant_ids, як і кошик не дасть знижки.
     */
    public function testCheaperOnlyHoldsWithDearerMainVariant(): void
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id) VALUES (:p, 'bundle-test-dear', 700, 3, 1, :currency)",
            ['p' => self::MAIN, 'currency' => $this->currencyId]
        );
        $dearId = (int) $this->pdo->lastInsertId();
        $main = $this->main();
        $main->variants = [$this->mainVariantId => $main->variant, $dearId => (object) ['id' => $dearId, 'price' => 700.0, 'stock' => 3]];

        $offers = [];
        foreach ($this->helper()->forProduct($main)['offers'] as $offer) {
            $offers[(int) $offer->id] = $offer->bundle_main_variant_ids;
        }

        $this->assertSame([self::CHEAP, self::PRICIER, self::UNLIMITED, self::CHEAPEST], array_keys($offers));
        $this->assertSame((string) $dearId, $offers[self::PRICIER], 'з варіантом за 500 дорожчу пропозицію сховано');
        $this->assertSame($this->mainVariantId . ',' . $dearId, $offers[self::CHEAP]);
    }

    /**
     * Перші за позицією пропозиції дорожчі за відкритий варіант основного (300) і підходять лише до
     * дорожчого (1000). Блок для варіанта 300 все одно повний: ліміт показу рахується на кожен варіант.
     */
    public function testCheaperOnlyFillsBlockForEveryMainVariant(): void
    {
        [$main, $cheapId, $dearId] = $this->twoVariantMain(dearStock: 3);

        $offers = $this->helper()->forProduct($main)['offers'];

        $this->assertSame([self::CHEAP, self::PRICIER, self::UNLIMITED, self::CHEAPEST], $this->ids($offers));
        $this->assertSame([self::UNLIMITED, self::CHEAPEST], $this->ids(BundleOffersHelper::shownFor($offers, $cheapId, 2)));
        $this->assertSame([self::CHEAP, self::PRICIER], $this->ids(BundleOffersHelper::shownFor($offers, $dearId, 2)));
    }

    /**
     * Ціни кандидатів відомі до getList: якщо жоден не випаде через Promo, блок для обох варіантів
     * набирається за один getList (і одну перевірку Promo, вона йде на кожен getList).
     */
    public function testCheaperOnlyFillsEveryMainVariantInOneFetch(): void
    {
        [$main, $cheapId, $dearId] = $this->twoVariantMain(dearStock: 3);
        $fetched = [];

        $offers = $this->helper($this->recordingProducts($fetched))->forProduct($main)['offers'];

        $this->assertSame([self::CHEAP, self::PRICIER, self::UNLIMITED, self::CHEAPEST], $this->ids($offers));
        $this->assertSame([self::UNLIMITED, self::CHEAPEST], $this->ids(BundleOffersHelper::shownFor($offers, $cheapId, 2)));
        $this->assertSame([self::CHEAP, self::PRICIER], $this->ids(BundleOffersHelper::shownFor($offers, $dearId, 2)));
        $this->assertSame([[self::CHEAP, self::PRICIER, self::UNLIMITED, self::CHEAPEST]], $fetched);
    }

    /**
     * Показ по 1: дорожчому варіанту досить CHEAP, дешевшому — UNLIMITED. PRICIER між ними нікому
     * не потрібен, CHEAPEST після них уже не читається.
     */
    public function testCheaperOnlyStopsWhenNoVariantNeedsTheRest(): void
    {
        [$main, $cheapId, $dearId] = $this->twoVariantMain(dearStock: 3);
        $this->stored[BundleSettings::PREFIX . 'show_limit'] = '1';
        $fetched = [];

        $offers = $this->helper($this->recordingProducts($fetched))->forProduct($main)['offers'];

        $this->assertSame([self::CHEAP, self::UNLIMITED], $this->ids($offers));
        $this->assertSame([self::UNLIMITED], $this->ids(BundleOffersHelper::shownFor($offers, $cheapId, 1)));
        $this->assertSame([self::CHEAP], $this->ids(BundleOffersHelper::shownFor($offers, $dearId, 1)));
        $this->assertCount(1, $fetched);
        $this->assertNotContains(self::CHEAPEST, $fetched[0]);
    }

    /** Promo відкинув CHEAP: наступний getList читає лише заміну, не більше за показ. */
    public function testPromoDropoutFetchesReplacementsOnly(): void
    {
        $this->stored[BundleSettings::PREFIX . 'show_limit'] = '2';
        $real = ServiceLocator::getInstance()->getService(ProductsHelper::class);
        $fetched = [];
        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturnCallback(static function (...$args) use ($real, &$fetched) {
            $fetched[] = array_values($args[0]['id']);
            $list = $real->getList(...$args);
            if (isset($list[self::CHEAP])) {
                $list[self::CHEAP]->sviat_promo_price_display_applied = true;
            }

            return $list;
        });

        $offers = $this->helper($products)->forProduct($this->main())['offers'];

        $this->assertSame([self::PRICIER, self::UNLIMITED], $this->ids($offers));
        $this->assertSame([[self::CHEAP, self::PRICIER], [self::UNLIMITED, self::CHEAPEST]], $fetched);
    }

    /**
     * Показ по 1, Promo відкинув CHEAP: дорожчий варіант бере наступного за позицією (PRICIER), а не
     * UNLIMITED, якого вистачило б обом.
     */
    public function testPromoDropoutKeepsPositionOrderPerVariant(): void
    {
        [$main, $cheapId, $dearId] = $this->twoVariantMain(dearStock: 3);
        $this->stored[BundleSettings::PREFIX . 'show_limit'] = '1';
        $real = ServiceLocator::getInstance()->getService(ProductsHelper::class);
        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturnCallback(static function (...$args) use ($real) {
            $list = $real->getList(...$args);
            if (isset($list[self::CHEAP])) {
                $list[self::CHEAP]->sviat_promo_price_display_applied = true;
            }

            return $list;
        });

        $offers = $this->helper($products)->forProduct($main)['offers'];

        $this->assertSame([self::PRICIER, self::UNLIMITED], $this->ids($offers));
        $this->assertSame([self::UNLIMITED], $this->ids(BundleOffersHelper::shownFor($offers, $cheapId, 1)));
        $this->assertSame([self::PRICIER], $this->ids(BundleOffersHelper::shownFor($offers, $dearId, 1)));
    }

    /**
     * @param list<list<int>> $fetched id кожного виклику getList
     */
    private function recordingProducts(array &$fetched): ProductsHelper
    {
        $real = ServiceLocator::getInstance()->getService(ProductsHelper::class);
        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturnCallback(static function (...$args) use ($real, &$fetched) {
            $fetched[] = array_values($args[0]['id']);

            return $real->getList(...$args);
        });

        return $products;
    }

    /** Розпроданий дорожчий варіант купити не можна: він не розширює «лише дешевші». */
    public function testSoldOutMainVariantDoesNotWidenCheaperOnly(): void
    {
        [$main] = $this->twoVariantMain(dearStock: 0);

        $this->assertSame([self::UNLIMITED, self::CHEAPEST], $this->ids($this->helper()->forProduct($main)['offers']));
    }

    /** @return array{0: object, 1: int, 2: int} основний 300 (відкритий) і 1000, «лише дешевші», показ по 2 */
    private function twoVariantMain(int $dearStock): array
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';
        $this->stored[BundleSettings::PREFIX . 'show_limit'] = '2';
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 300 WHERE id = :id", ['id' => $this->mainVariantId]);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id) VALUES (:p, 'bundle-test-dear', 1000, :stock, 1, :currency)",
            ['p' => self::MAIN, 'stock' => $dearStock, 'currency' => $this->currencyId]
        );
        $dearId = (int) $this->pdo->lastInsertId();
        $default = (object) ['id' => $this->mainVariantId, 'price' => 300.0, 'stock' => 3];
        $main = (object) ['id' => self::MAIN, 'variant' => $default, 'variants' => [
            $this->mainVariantId => $default,
            $dearId => (object) ['id' => $dearId, 'price' => 1000.0, 'stock' => $dearStock],
        ]];

        return [$main, $this->mainVariantId, $dearId];
    }

    public function testCheaperOnlyIsDefault(): void
    {
        unset($this->stored[BundleSettings::PREFIX . 'cheaper_only']);

        $this->assertNotContains(self::PRICIER, $this->ids($this->helper()->forProduct($this->main())['offers']));
    }

    public function testLimit(): void
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';
        $this->stored[BundleSettings::PREFIX . 'show_limit'] = '2';

        $result = $this->helper()->forProduct($this->main());

        $this->assertSame([self::CHEAP, self::UNLIMITED], $this->ids($result['offers']));
    }

    public function testPricesAndTotals(): void
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';

        $result = $this->helper()->forProduct($this->main());

        [$cheap, $unlimited, $cheapest] = $result['offers'];
        $this->assertSame(10, $cheap->bundle_percent);
        $this->assertSame(342.0, $cheap->bundle_price);
        $this->assertSame(15, $unlimited->bundle_percent);
        $this->assertSame(170.0, $unlimited->bundle_price);
        $this->assertSame(0, $cheapest->bundle_percent, '0 % — порада без знижки');
        $this->assertSame(50.0, $cheapest->bundle_price);
    }

    /** Блок обіцяє сумісність лише коли кожна пропозиція з правила, що її перевіряє. */
    public function testOfferFromUniversalRuleIsMarked(): void
    {
        $universal = $this->storedRule(true);
        $compatible = $this->storedRule(false);
        $this->pdo->perform(
            "UPDATE {$this->prefix}sviat__bundle_candidates SET rule_id = :rule WHERE product_id = :p AND candidate_product_id = :c",
            ['rule' => $universal, 'p' => self::MAIN, 'c' => self::CHEAP]
        );
        $this->pdo->perform(
            "UPDATE {$this->prefix}sviat__bundle_candidates SET rule_id = :rule WHERE product_id = :p AND candidate_product_id = :c",
            ['rule' => $compatible, 'p' => self::MAIN, 'c' => self::PRICIER]
        );

        $universalById = [];
        foreach ($this->helper()->forProduct($this->main())['offers'] as $offer) {
            $universalById[(int) $offer->id] = $offer->bundle_universal;
        }

        $this->assertSame(
            [self::CHEAP => true, self::PRICIER => false, self::UNLIMITED => false, self::CHEAPEST => false],
            $universalById,
            'автопідбір (rule_id NULL) і звичайне правило перевіряють сумісність'
        );
    }

    private function storedRule(bool $universal): int
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__bundle_rules (name, main_category_ids, main_brand_ids, main_kind_value_ids, offer_kind_value_ids, percent, universal, enabled, position)
             VALUES ('bundle-test', '[]', '[]', '[]', '[]', 10, :universal, 1, 0)",
            ['universal' => (int) $universal]
        );

        return (int) $this->pdo->lastInsertId();
    }

    public function testPromoCandidateSkipped(): void
    {
        $real = ServiceLocator::getInstance()->getService(ProductsHelper::class);
        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturnCallback(static function (...$args) use ($real) {
            $list = $real->getList(...$args);
            $list[self::CHEAP]->sviat_promo_price_display_applied = true;
            $list[self::CHEAPEST]->sviat_promo_conditions = [(int) $list[self::CHEAPEST]->variant->id => (object) []];

            return $list;
        });

        $result = $this->helper($products)->forProduct($this->main());

        $this->assertSame([self::PRICIER, self::UNLIMITED], $this->ids($result['offers']));
    }

    public function testCandidateInNonPriceCampaignSkipped(): void
    {
        $this->campaign('quantity', self::CHEAP);
        $this->campaign('gift', self::UNLIMITED);

        $this->assertSame([self::PRICIER, self::CHEAPEST], $this->ids($this->helper()->forProduct($this->main())['offers']));
    }

    /** Контроль: прострочена акція товар з блоку не прибирає. */
    public function testExpiredCampaignKeepsCandidate(): void
    {
        $this->campaign('quantity', self::CHEAP, '2020-01-01 00:00:00');

        $this->assertContains(self::CHEAP, $this->ids($this->helper()->forProduct($this->main())['offers']));
    }

    public function testCampaignIgnoredWhenPromoDisabled(): void
    {
        $this->campaign('quantity', self::CHEAP);
        $this->promoActive = false;

        $this->assertSame(
            [self::CHEAP, self::PRICIER, self::UNLIMITED, self::CHEAPEST],
            $this->ids($this->helper()->forProduct($this->main())['offers'])
        );
    }

    public function testLimitAppliesAfterPromoFilter(): void
    {
        $this->campaign('quantity', self::CHEAP);
        $this->stored[BundleSettings::PREFIX . 'show_limit'] = '3';

        $this->assertSame([self::PRICIER, self::UNLIMITED, self::CHEAPEST], $this->ids($this->helper()->forProduct($this->main())['offers']));
    }

    public function testDisabledModuleReturnsNothing(): void
    {
        $this->stored[BundleSettings::PREFIX . 'enabled'] = '0';

        $this->assertSame(['offers' => []], $this->helper()->forProduct($this->main()));
    }

    public function testProductWithoutCandidatesReturnsNothing(): void
    {
        $product = (object) ['id' => self::CHEAP, 'variant' => (object) ['id' => 1, 'price' => 380.0]];

        $this->assertSame([], $this->helper()->forProduct($product)['offers']);
    }

    /**
     * Акція Promo почалася на кандидаті між двома показами без скидання кешу (область дії записано
     * повз сутність, як зв'язки товару з категоріями при імпорті): наступний показ його вже не
     * пропонує, бо кошик знижки набору поруч з акцією не дасть.
     */
    public function testCampaignStartedBetweenRendersHidesOfferAtOnce(): void
    {
        $helper = $this->helper();
        $this->assertContains(self::CHEAP, $this->ids($helper->forProduct($this->main())['offers']));

        $this->campaign('quantity', self::CHEAP);

        $this->assertNotContains(self::CHEAP, $this->ids($helper->forProduct($this->main())['offers']));
    }

    /** Змінили ціну кандидата чи відсоток пари — блок одразу з новими цифрами. */
    public function testCandidatePriceOrPercentChangeRefreshesBlock(): void
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';
        $helper = $this->helper();
        $helper->forProduct($this->main());

        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 300 WHERE product_id = :id", ['id' => self::CHEAP]);
        $repriced = $helper->forProduct($this->main());

        $this->assertSame(300.0, (float) $repriced['offers'][0]->variant->price);
        $this->assertSame(270.0, $repriced['offers'][0]->bundle_price);

        $this->pdo->perform(
            "UPDATE {$this->prefix}sviat__bundle_candidates SET percent = 20 WHERE product_id = :p AND candidate_product_id = :c",
            ['p' => self::MAIN, 'c' => self::CHEAP]
        );
        $this->assertSame(240.0, $helper->forProduct($this->main())['offers'][0]->bundle_price);

        $this->pdo->perform("UPDATE {$this->prefix}variants SET stock = 0 WHERE product_id = :id", ['id' => self::CHEAP]);
        $this->assertNotContains(self::CHEAP, $this->ids($helper->forProduct($this->main())['offers']), 'розпроданий зникає');
    }

    /**
     * Список товарів кешує Redis, і запис ціни повз Entity (SQL, імпорт) там не видно до кінця строку.
     * Ціна блоку — та, яку порахує кошик: з живого варіанта; змінився перший варіант — пропозицію не показуємо.
     */
    public function testBlockPriceComesFromLiveVariantNotFromCachedList(): void
    {
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';
        $real = ServiceLocator::getInstance()->getService(ProductsHelper::class);
        $products = $this->createStub(ProductsHelper::class);
        $products->method('getList')->willReturnCallback(static function (...$args) use ($real) {
            $list = $real->getList(...$args);
            $list[self::CHEAP]->variant->price = 999.0;
            if (isset($list[self::UNLIMITED])) {
                $list[self::UNLIMITED]->variant->id = 1;
            }

            return $list;
        });

        $offers = $this->helper($products)->forProduct($this->main())['offers'];

        $this->assertSame([self::CHEAP, self::CHEAPEST], $this->ids($offers));
        $this->assertSame(380.0, (float) $offers[0]->variant->price);
        $this->assertSame(342.0, $offers[0]->bundle_price);
    }

    private function helper(?ProductsHelper $products = null): BundleOffersHelper
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->stored[$name] ?? null);
        $locator = ServiceLocator::getInstance();

        $modules = $this->createStub(Modules::class);
        $modules->method('isActiveModule')->willReturnCallback(fn(): bool => $this->promoActive);

        return new BundleOffersHelper(
            new StoredCandidates($locator->getService(QueryFactory::class)),
            $products ?? $locator->getService(ProductsHelper::class),
            new BundleSettings($settings),
            // Свіжий сервіс Promo на кожен тест: спільний з контейнера пам'ятає акції товарів фікстури з попередніх тестів.
            new PromoCampaigns($modules, static fn(): CartRewards => new CartRewards(new PromotionEligibility($locator->getService(EntityFactory::class)))),
            new BundlePrice($locator->getService(EntityFactory::class)),
        );
    }

    private function campaign(string $type, int $productId, ?string $dateEnd = null): void
    {
        if (!class_exists(PromotionEligibility::class)) {
            $this->markTestSkipped('немає модуля Promo');
        }
        try {
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__promos LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає таблиць Promo: ' . $e->getMessage());
        }
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promos (name, url, annotation, description, promo_type, visible, has_date_range, date_end)
             VALUES ('bundle-test', :url, '', '', :type, 1, :ranged, :end)",
            ['url' => 'bundle-test-' . $type . '-' . $productId, 'type' => $type, 'ranged' => (int) ($dateEnd !== null), 'end' => $dateEnd]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promo_object (promo_id, object_id, type, exclude) VALUES (:promo, :product, 'product', 0)",
            ['promo' => (int) $this->pdo->lastInsertId(), 'product' => $productId]
        );
    }

    private function main(): object
    {
        return (object) ['id' => self::MAIN, 'variant' => (object) ['id' => $this->mainVariantId, 'price' => 500.0, 'stock' => 3]];
    }

    /**
     * @param object[] $offers
     * @return int[]
     */
    private function ids(array $offers): array
    {
        return array_map(static fn(object $offer): int => (int) $offer->id, $offers);
    }

    private function product(int $id, float $price, ?int $stock, bool $visible = true): int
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

        return (int) $this->pdo->lastInsertId();
    }
}

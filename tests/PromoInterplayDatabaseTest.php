<?php

namespace Modules\Sviat\BundleDeals;

require_once __DIR__ . '/Support/ModuleTestCase.php';

use Aura\Sql\ExtendedPdo;
use Okay\Core\Cart;
use Okay\Core\Classes\Discount;
use Okay\Core\Classes\Purchase;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\Discounts;
use Okay\Core\EntityFactory;
use Okay\Core\FrontTranslations;
use Okay\Core\Modules\Extender\ChainExtender;
use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Core\Modules\Modules;
use Okay\Core\Modules\ModulesEntitiesFilters;
use Okay\Core\QueryFactory;
use Okay\Core\Request;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Helpers\DiscountsHelper;
use Okay\Helpers\MainHelper;
use Okay\Helpers\MoneyHelper;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Extenders\CartExtender;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Plugins\BundleDealsBlockPlugin;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\CatalogSnapshot;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use Okay\Modules\Sviat\BundleDeals\Services\OrderLinesRecorder;
use Okay\Modules\Sviat\BundleDeals\Services\StoredCandidates;
use Okay\Modules\Sviat\Promo\Entities\PromoCampaignEntity;
use Okay\Modules\Sviat\Promo\Extenders\PromoCartHooks;
use Okay\Modules\Sviat\Promo\Extenders\PromoProductsExtender;
use Okay\Modules\Sviat\Promo\ExtendsEntities\ProductsPromoFilter;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use Okay\Modules\Sviat\Promo\Services\CartDiscountPipeline;
use Okay\Modules\Sviat\Promo\Services\PromoProductDisplayService;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Modules\Sviat\BundleDeals\Support\ModuleTestCase;

/**
 * Знижка набору разом зі справжнім модулем Promo: його розширення кошика (attachDiscounts,
 * applyPurchasesDiscounts, Cart::get, набори) і кампанії в базі. Кожен тип кампанії — на
 * кандидаті й на основному, за обох порядків наборів «Замовлення → Знижки»; матриця
 * (testModuleAndSetOrderNeverChangePrices) — ще й за обох порядків модулів.
 *
 * Перевіряються дані кошика (знаки знижок позицій, ціни, суми), не сторінка. Кожен «запит»
 * будує позиції із сесії заново й кличе Cart::get, як контролер. Фікстури й кампанії — у
 * транзакції, що відкочується; наявні кампанії стенда в ній приховані. Без бази чи таблиць
 * Promo й BundleDeals тест пропускається.
 */
class PromoInterplayDatabaseTest extends ModuleTestCase
{
    private const int MAIN = 990_000_401;
    private const int CANDIDATE = 990_000_402;
    private const int GIFT = 990_000_403;
    private const int BIG_MAIN = 990_000_404;
    private const int OTHER = 990_000_405;
    private const string COUPON = 'BUNDLE-PROMO-TEST';

    /** Точки розширення, які будує cart(). */
    public const array CART_TRIGGERS = [
        Cart::class . '::updateTotals',
        Cart::class . '::attachDiscounts',
        Cart::class . '::applyPurchasesDiscounts',
        Cart::class . '::get',
        DiscountsHelper::class . '::getPurchaseSets',
        ProductsHelper::class . '::getList',
    ];

    private const array PROMO_FIRST = [['set' => '$sviat_promo', 'partial' => false], ['set' => '$sviat_bundle', 'partial' => false]];
    private const array BUNDLE_FIRST = [['set' => '$sviat_bundle', 'partial' => false], ['set' => '$sviat_promo', 'partial' => false]];

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private int $currencyId;
    /** @var array<int, int> товар → варіант */
    private array $variants = [];
    /** @var array<string, mixed> */
    private array $stored = [];
    private ?array $savedTriggers = null;
    private ?array $savedSession = null;
    /** @var list<string> */
    private array $addedTranslations = [];
    private ?array $savedSigns = null;
    private ?array $savedFilters = null;
    private PromotionEligibility $eligibility;
    /** @var (\Closure(): int)|null годинник Promo; null — системний */
    private ?\Closure $clock = null;
    /** @var list<string> порядок модулів, як у ok_modules.position */
    private array $moduleOrder = ['Sviat/Promo', 'Sviat/BundleDeals'];

    protected function setUp(): void
    {
        if (!class_exists(PromoCartHooks::class)) {
            $this->markTestSkipped('модуля Promo немає');
        }
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->prefix = (string) ServiceLocator::getInstance()->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__bundle_candidates LIMIT 1");
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__promos LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць BundleDeals чи Promo: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);
        $ids = implode(',', [self::MAIN, self::CANDIDATE, self::GIFT, self::BIG_MAIN, self::OTHER]);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id IN ($ids)"
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        // Кампанії стенда в цій транзакції приховані: результат не залежить від того, що там зараз діє.
        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 0");

        $this->currencyId = (int) $this->pdo->fetchValue(
            "SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1"
        );
        $this->product(self::MAIN, 500, 5);
        $this->product(self::CANDIDATE, 380, 10);
        $this->product(self::GIFT, 100, 5);
        $this->candidate(self::MAIN, self::CANDIDATE, 10);

        $this->stored = [BundleSettings::PREFIX . 'enabled' => '1', BundleSettings::PREFIX . 'cheaper_only' => '1'];
        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];

        $locator = ServiceLocator::getInstance();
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
        $discounts = $locator->getService(Discounts::class);
        $this->savedSigns = new \ReflectionProperty(Discounts::class, 'signs')->getValue($discounts);
        // У повному прогоні перекладу знижки купона може не бути, і ядро передає null у strtr().
        foreach ($this->savedSigns['cart'] ?? [] as $sign) {
            foreach ([$sign->name, $sign->description] as $key) {
                if (is_string($key) && $key !== '' && !isset($translations->$key)) {
                    $translations->addTranslation($key, $key);
                    $this->addedTranslations[] = $key;
                }
            }
        }
        foreach ([CartBundleDiscounts::SIGN, 'sviat_promo'] as $sign) {
            if (!isset($this->savedSigns['purchase'][$sign])) {
                $discounts->registerPurchaseSign($sign, 'discount_' . $sign . '_name', 'discount_' . $sign . '_description');
            }
        }

        // Подарунок Promo рахує одиниці області дії через getList(['in_campaign' => …]).
        $filters = $locator->getService(ModulesEntitiesFilters::class);
        $this->savedFilters = new \ReflectionProperty(ModulesEntitiesFilters::class, 'modulesFilters')->getValue($filters);
        $filters->registerFilter(ProductsEntity::class, 'in_campaign', ProductsPromoFilter::class, 'forCampaignScope');

        $this->savedTriggers = \Closure::bind(static fn() => ChainExtender::$triggers, null, ChainExtender::class)();
        // cart() додає розширення до наявних; чужі, зареєстровані раніше, змінили б порядок модулів у тесті.
        \Closure::bind(static function (): void {
            foreach (PromoInterplayDatabaseTest::CART_TRIGGERS as $trigger) {
                unset(ChainExtender::$triggers[$trigger]);
            }
        }, null, ChainExtender::class)();
    }

    protected function tearDown(): void
    {
        if ($this->savedTriggers !== null) {
            $saved = $this->savedTriggers;
            \Closure::bind(static function () use ($saved): void {
                ChainExtender::$triggers = $saved;
            }, null, ChainExtender::class)();
        }
        $locator = ServiceLocator::getInstance();
        if ($this->savedFilters !== null) {
            new \ReflectionProperty(ModulesEntitiesFilters::class, 'modulesFilters')->setValue($locator->getService(ModulesEntitiesFilters::class), $this->savedFilters);
        }
        if ($this->savedSigns !== null) {
            new \ReflectionProperty(Discounts::class, 'signs')->setValue($locator->getService(Discounts::class), $this->savedSigns);
        }
        if ($this->savedSession !== null) {
            $_SESSION = $this->savedSession;
        }
        unset($_COOKIE['shopping_cart']);
        if ($this->addedTranslations !== []) {
            $translations = $locator->getService(FrontTranslations::class);
            foreach ($this->addedTranslations as $key) {
                unset($translations->$key);
            }
        }
        AdminSets::$sets = null;
        MidRecalculation::$action = null;
        InsideCartGet::reset();
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
        parent::tearDown();
    }

    /** @return array<string, array{list<array{set:string, partial:bool}>}> */
    public static function setOrders(): array
    {
        return [
            'набір Promo перший' => [self::PROMO_FIRST],
            'набір знижки набору перший' => [self::BUNDLE_FIRST],
        ];
    }

    #[DataProvider('setOrders')]
    public function testPercentOnCandidate(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertLine($cart, self::MAIN, [], 500.0);
        $this->assertCartSane($cart, 804.0);
        $this->assertBlockKeepsPromise($cart);
    }

    /**
     * Валюта з копійками: Promo і знижка набору округлюють до тих самих cents основної валюти. З cents = 0
     * обидві ціни були б цілими (39 і 70), тож тест відрізняє джерело точності.
     */
    public function testPromoAndBundleRoundToSameCurrencyPrecision(): void
    {
        $currencies = ServiceLocator::getInstance()->getService(EntityFactory::class)->get(CurrenciesEntity::class);
        $main = $currencies->getMainCurrency();
        $cents = $main->cents;
        $this->pdo->perform("UPDATE {$this->prefix}currencies SET cents = 2 WHERE id = :id", ['id' => (int) $main->id]);
        $main->cents = 2;
        try {
            $this->product(self::OTHER, 41.15, 5);
            $this->candidate(self::MAIN, self::OTHER, 5);
            $this->product(self::BIG_MAIN, 77.77, 5);
            $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::BIG_MAIN], ['discount_percent' => 10]);
            $cart = $this->cart(self::PROMO_FIRST);
            $this->buy($cart, [self::MAIN => 1, self::OTHER => 1, self::BIG_MAIN => 1]);

            $this->assertLine($cart, self::OTHER, [CartBundleDiscounts::SIGN], 39.09);
            $this->assertLine($cart, self::BIG_MAIN, ['sviat_promo'], 69.99);
            $this->assertCartSane($cart, 609.08);
        } finally {
            $main->cents = $cents;
        }
    }

    #[DataProvider('setOrders')]
    public function testPercentOnMain(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN], ['discount_percent' => 20]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::MAIN, ['sviat_promo'], 400.0);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 742.0);
        $this->assertBlockKeepsPromise($cart, expectOffer: true);

        // Кандидат між ціною акції (400) і базовою (500): кошик порівнює з базовою й знижку дає,
        // тож блок і вкладка «Перевірка» показують пропозицію з основним, як він відкрився.
        $this->product(self::OTHER, 450, 5);
        $this->candidate(self::MAIN, self::OTHER, 10);
        $this->buy($cart, [self::MAIN => 1, self::OTHER => 1]);
        $this->assertLine($cart, self::OTHER, [CartBundleDiscounts::SIGN], 405.0);

        $main = ServiceLocator::getInstance()->getService(ProductsHelper::class)->getList(['id' => [self::MAIN]])[self::MAIN];
        $offers = [];
        foreach ($this->offersHelper()->forProduct($main)['offers'] as $offer) {
            $offers[(int) $offer->id] = $offer;
        }
        $this->assertArrayHasKey(self::OTHER, $offers);
        $this->assertSame((string) $this->variants[self::MAIN], $offers[self::OTHER]->bundle_main_variant_ids, 'варіант основного, з яким кошик дасть ціну');
        $this->assertSame(405.0, $offers[self::OTHER]->bundle_price);

        $checked = $this->explainer()->explain(self::MAIN);
        $checkedIds = array_map(static fn(object $offer): int => (int) $offer->id, $checked['offers']);
        sort($checkedIds);
        $this->assertSame([self::CANDIDATE, self::OTHER], $checkedIds, 'перевірка показує те саме, що вітрина');
    }

    #[DataProvider('setOrders')]
    public function testFixedOnCandidate(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::CANDIDATE], ['discount_fixed' => 50]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 330.0);
        $this->assertCartSane($cart, 830.0);
        $this->assertBlockKeepsPromise($cart);
    }

    /** Фіксована знижка більша за ціну: Promo її не дає, лишається знижка набору, ціна не від'ємна. */
    #[DataProvider('setOrders')]
    public function testFixedAboveCandidatePrice(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::CANDIDATE], ['discount_fixed' => 400]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);
        $this->assertBlockKeepsPromise($cart);
    }

    #[DataProvider('setOrders')]
    public function testFixedOnMain(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::MAIN], ['discount_fixed' => 50]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::MAIN, ['sviat_promo'], 450.0);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 792.0);
        $this->assertBlockKeepsPromise($cart, expectOffer: true);
    }

    /** Нижче порогу кількості — знижка набору (частково покрита), з порогом — лише Promo. */
    #[DataProvider('setOrders')]
    public function testQuantityBelowAndAboveThreshold(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_QUANTITY, [self::CANDIDATE]);
        $this->tier($promoId, 3, 15);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 2]);

        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 361.0);
        $this->assertCartSane($cart, 1222.0);

        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 3]);
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 323.0);
        $this->assertCartSane($cart, 1469.0);
        $this->assertBlockKeepsPromise($cart);
    }

    #[DataProvider('setOrders')]
    public function testQuantityOnMain(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_QUANTITY, [self::MAIN]);
        $this->tier($promoId, 2, 10);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 2, self::CANDIDATE => 2]);

        $this->assertLine($cart, self::MAIN, ['sviat_promo'], 450.0);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 1584.0);
    }

    /**
     * 3=2 на кандидаті: безкоштовна одиниця — уже акція Promo на цьому товарі, тож знижки набору
     * на ньому немає. Поки безкоштовної одиниці немає (одна штука), діє знижка набору.
     */
    #[DataProvider('setOrders')]
    public function testThreeForTwoOnCandidate(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertSame([], $this->giftLines($cart), 'одна штука — безкоштовної ще немає');
        $this->assertCartSane($cart, 842.0);

        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 2]);
        $this->assertCount(1, $this->giftLines($cart), 'безкоштовна одиниця 3=2');
        $this->assertLine($cart, self::CANDIDATE, [], 380.0);
        $this->assertCartSane($cart, 1260.0);
        $this->assertBlockKeepsPromise($cart);
    }

    /**
     * 3=2 на кандидаті й іншому товарі: безкоштовною стає найдешевша одиниця за ціною без набору.
     * Знижка набору на кандидаті ще до появи безкоштовної позиції зробила б його найдешевшим.
     */
    #[DataProvider('setOrders')]
    public function testThreeForTwoPicksFreeUnitWithoutBundlePrice(array $sets): void
    {
        $this->product(self::OTHER, 360, 5);
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE, self::OTHER]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1, self::OTHER => 1]);

        $gifts = $this->giftLines($cart);
        $this->assertCount(1, $gifts);
        $this->assertSame(self::OTHER, (int) $gifts[0]->product_id, 'безкоштовна — найдешевша без набору');
        $this->assertLine($cart, self::CANDIDATE, [], 380.0);
        $this->assertLine($cart, self::OTHER, [], 360.0);
        $this->assertCartSane($cart, 1240.0);
    }

    /**
     * Кампанії 3=2 для кошика вибираємо, як Promo: з бази й campaignMatchesCart, без пошуку акцій
     * кожної позиції (promoIdsForProduct). Promo скидає свої кеші на кожному перерахунку, і той
     * пошук коштував ~2 мс на товар. Кампанія на товарі поза кошиком нічого не нагороджує.
     */
    public function testRewardLookupWithoutPerLineCampaignSearch(): void
    {
        $this->product(self::OTHER, 360, 5);
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::OTHER]);
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE]);
        $cart = $this->cart(self::PROMO_FIRST);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 2]);

        $counting = new class (ServiceLocator::getInstance()->getService(EntityFactory::class)) extends PromotionEligibility {
            public int $lookups = 0;

            public function promoIdsForProduct(object $product): array
            {
                $this->lookups++;

                return parent::promoIdsForProduct($product);
            }
        };
        $this->eligibility = $counting;

        $this->assertSame([self::CANDIDATE => true], $this->promoCampaigns()->productIdsRewardedInCart($cart));
        $this->assertSame(0, $counting->lookups);
    }

    /**
     * Область дії 3=2 змінилася без скидання кешу Redis (рядок скопу записано в обхід сутності,
     * як і зв'язки товару з категоріями чи значеннями властивостей): наступний перерахунок кошика
     * бачить її одразу, а не через строк кешу. Інакше Promo дав би безкоштовну одиницю, а набір —
     * свою знижку на той самий товар.
     */
    public function testScopeChangeWithoutCacheBumpIsSeenOnNextRecalculation(): void
    {
        $this->product(self::OTHER, 360, 5);
        $campaignId = $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::OTHER]);
        $cart = $this->cart(self::PROMO_FIRST);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 2]);
        $this->assertSame([], $this->promoCampaigns()->productIdsRewardedInCart($cart));

        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promo_object (promo_id, object_id, type, exclude) VALUES (:p, :o, 'product', 0)",
            ['p' => $campaignId, 'o' => self::CANDIDATE]
        );
        $this->eligibility->resetCache();

        $this->assertSame([self::CANDIDATE => true], $this->promoCampaigns()->productIdsRewardedInCart($cart));
    }

    /** 3=2, мінімальна сума якої не набрана, Promo не застосує: товар лишається з набором. */
    public function testThreeForTwoBelowMinOrderRewardsNothing(): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE], ['min_order_amount' => 100000]);
        $cart = $this->cart(self::PROMO_FIRST);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 2]);

        $this->assertSame([], $this->promoCampaigns()->productIdsRewardedInCart($cart));
        $this->assertSame([], $this->giftLines($cart), 'Promo теж безкоштовної не дав');
    }

    /**
     * Кошик перевищує поріг 3=2 менше, ніж на знижку набору: 1000 + 380 = 1380 ≥ 1360, до сплати
     * 1342. Promo рахує поріг без знижки набору, тож безкоштовну одиницю дає, а кандидат — набір.
     */
    #[DataProvider('setOrders')]
    public function testThreeForTwoNearMinOrderKeepsBoth(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::MAIN], ['min_order_amount' => 1360]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 2, self::CANDIDATE => 1]);

        $this->assertCount(1, $this->giftLines($cart));
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 1342.0);
    }

    #[DataProvider('setOrders')]
    public function testThreeForTwoOnMain(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::MAIN]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 2, self::CANDIDATE => 1]);

        $this->assertCount(1, $this->giftLines($cart));
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 1342.0);
        $this->assertBlockKeepsPromise($cart, expectOffer: true);
    }

    /** Подарунок за кандидат — акція Promo на ньому: знижки набору немає. */
    #[DataProvider('setOrders')]
    public function testGiftOnCandidate(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_GIFT, [self::CANDIDATE]);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promo_gift (promo_id, gift_id, position) VALUES (:p, :g, 0)",
            ['p' => $promoId, 'g' => self::GIFT]
        );
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $gifts = $this->giftLines($cart);
        $this->assertCount(1, $gifts);
        $this->assertSame(self::GIFT, (int) $gifts[0]->product_id);
        $this->assertLine($cart, self::CANDIDATE, [], 380.0);
        $this->assertCartSane($cart, 880.0);
        $this->assertBlockKeepsPromise($cart);
    }

    #[DataProvider('setOrders')]
    public function testGiftOnMain(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_GIFT, [self::MAIN]);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promo_gift (promo_id, gift_id, position) VALUES (:p, :g, 0)",
            ['p' => $promoId, 'g' => self::GIFT]
        );
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertCount(1, $this->giftLines($cart));
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);
        $this->assertBlockKeepsPromise($cart, expectOffer: true);
    }

    /**
     * Фіксована 400 з порогом 850 (вища за пріоритетом) на кандидата за 380 не діє, а від суми після
     * акції на основному (400 + 380 < 850) Promo її не бере й дає кандидату наступну, 20 %. Знижки
     * набору кандидат не отримує в жодному проході: інакше резервний крок Promo наклав би 20 % поверх
     * неї (274 замість 304).
     */
    #[DataProvider('setOrders')]
    public function testFixedAbovePriceNearMinOrderNeverStacks(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::CANDIDATE], ['discount_fixed' => 400, 'min_order_amount' => 850, 'position' => 0]);
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN, self::CANDIDATE], ['discount_percent' => 20, 'position' => 1]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        for ($pass = 0; $pass < 3; $pass++) {
            $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
            $this->assertLine($cart, self::MAIN, ['sviat_promo'], 400.0);
            $this->assertCartSane($cart, 704.0);
            $cart->updateTotals();
        }
    }

    /** Мінімальна сума ще не набрана — знижка набору; набрана — лише Promo. */
    #[DataProvider('setOrders')]
    public function testMinOrderPendingThenMet(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'min_order_amount' => 1000]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);

        $this->buy($cart, [self::MAIN => 2, self::CANDIDATE => 1]);
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertCartSane($cart, 1304.0);
        $this->assertBlockKeepsPromise($cart);
    }

    /**
     * Той самий кошик, перерахований у запиті тричі, біля порога акції: до сплати 954 < 980. Перший
     * прохід бачить суму без знижок, наступні — після знижки Promo, але без знижки набору
     * (954 + 150 ≥ 980). Позиція з акцією Promo не тримає знижки набору ні в якому проході.
     */
    #[DataProvider('setOrders')]
    public function testUnchangedCartRecalculatedNearMinOrderNeverStacks(array $sets): void
    {
        $this->product(self::OTHER, 300, 5);
        $this->candidate(self::MAIN, self::OTHER, 50);
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'min_order_amount' => 980]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1, self::OTHER => 1]);

        for ($pass = 0; $pass < 3; $pass++) {
            $cart->updateTotals();
            $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
            $this->assertLine($cart, self::OTHER, [CartBundleDiscounts::SIGN], 150.0);
            $this->assertCartSane($cart, 954.0);
        }
    }

    /**
     * Приклад зі спеки (узгоджено з власником): поріг знижкової акції Promo рахує від суми
     * без знижки набору, тож акція діє, хоча до сплати менше за поріг.
     */
    #[DataProvider('setOrders')]
    public function testMinOrderIgnoresBundleDiscount(array $sets): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 1800 WHERE id = :id", ['id' => $this->variants[self::MAIN]]);
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 400 WHERE id = :id", ['id' => $this->variants[self::CANDIDATE]]);
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN], ['discount_percent' => 10, 'min_order_amount' => 2000]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::MAIN, ['sviat_promo'], 1620.0);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 360.0);
        $this->assertCartSane($cart, 1980.0);
    }

    /** Поріг «ціна товару від»: кандидат дешевший за поріг — знижка набору, дорожчий — Promo. */
    #[DataProvider('setOrders')]
    public function testMinProductPrice(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'min_product_price' => 400]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);
        $this->assertBlockKeepsPromise($cart);

        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET min_product_price = 300 WHERE id = :id", ['id' => $promoId]);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertCartSane($cart, 804.0);
    }

    /** Безкоштовна доставка — не знижка позиції: знижка набору лишається. */
    #[DataProvider('setOrders')]
    public function testFreeShippingKeepsBundle(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_FREE_SHIPPING, [self::CANDIDATE]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        // Прапорець доставки Promo пише лише в активну сесію, якої в CLI немає; умова та сама.
        $campaign = ServiceLocator::getInstance()->getService(EntityFactory::class)->get(PromoCampaignEntity::class)->get($promoId);
        $this->assertTrue($this->eligibility->campaignMatchesCart($cart, $campaign), 'доставка безкоштовна');
        $this->assertCartSane($cart, 842.0);
    }

    /**
     * Мінімальну суму акції Promo рахує без знижки набору (рішення власника 05.12.2026): 500 + 380
     * проходять поріг 850, хоча до сплати 842.
     */
    #[DataProvider('setOrders')]
    public function testFreeShippingMinOrderIgnoresBundleDiscount(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_FREE_SHIPPING, [self::MAIN, self::CANDIDATE], ['min_order_amount' => 850]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);

        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);
        $campaign = ServiceLocator::getInstance()->getService(EntityFactory::class)->get(PromoCampaignEntity::class)->get($promoId);
        $this->assertTrue($this->eligibility->campaignMatchesCart($cart, $campaign), 'доставка безкоштовна');
    }

    /** Купон ядра — знижка кошика: діє поверх позицій, на кожній позиції однаково одна знижка. */
    #[DataProvider('setOrders')]
    public function testCouponWithPromoAndBundle(array $sets): void
    {
        $cartSets = ServiceLocator::getInstance()->getService(DiscountsHelper::class)->getCartSets();
        if (!is_array($cartSets) || !str_contains(serialize($cartSets), 'ok_coup')) {
            $this->markTestSkipped('купон ядра (ok_coup) не входить у набори знижок кошика стенда (Замовлення → Знижки): купону ні з чим поєднуватися');
        }
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN], ['discount_percent' => 20]);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}coupons (code, type, value, min_order_price, single, usages) VALUES (:code, 'percentage', 10, 0, 0, 0)",
            ['code' => self::COUPON]
        );
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        $cart->applyCoupon(self::COUPON);
        $this->request($cart);

        $this->assertLine($cart, self::MAIN, ['sviat_promo'], 400.0);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertSame(742.0, (float) $cart->undiscounted_total_price);
        $this->assertSame(['ok_coup'], array_map(static fn($d) => $d->sign, $cart->discounts));
        $this->assertEqualsWithDelta(667.8, (float) $cart->total_price, 0.01);
    }

    /** Акція почалась і закінчилась, поки товар у кошику: знижка переходить, але не сумується. */
    #[DataProvider('setOrders')]
    public function testCampaignStartsAndEndsWhileInCart(array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], [
            'discount_percent' => 20,
            'has_date_range' => 1,
            'date_start' => date('Y-m-d H:i:s', time() + 3600),
            'date_end' => date('Y-m-d H:i:s', time() + 7200),
        ]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);

        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET date_start = :s WHERE id = :id", ['s' => date('Y-m-d H:i:s', time() - 60), 'id' => $promoId]);
        $this->request($cart);
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertCartSane($cart, 804.0);

        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET date_end = :e WHERE id = :id", ['e' => date('Y-m-d H:i:s', time() - 30), 'id' => $promoId]);
        $this->request($cart);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);
    }

    /** @return array<string, array{bool, list<array{set:string, partial:bool}>}> */
    public static function moduleAndSetOrders(): array
    {
        $cells = [];
        foreach (['Promo вище' => false, 'набір вище' => true] as $modules => $bundleFirst) {
            foreach (['PROMO_FIRST' => self::PROMO_FIRST, 'BUNDLE_FIRST' => self::BUNDLE_FIRST] as $name => $sets) {
                $cells["$modules / $name"] = [$bundleFirst, $sets];
            }
        }

        return $cells;
    }

    /**
     * Акцію зберегли посеред перерахунку: після attach обох модулів, до резервного кроку Promo. Перерахунок
     * закінчується на кампаніях, з якими почався: кандидат зі знижкою набору, без акції поверх неї.
     * Наступний запит бачить акцію.
     */
    #[DataProvider('moduleAndSetOrders')]
    public function testCampaignSavedMidRecalculationNeverStacks(bool $bundleFirst, array $sets): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'visible' => 0]);
        $this->moduleOrder = $bundleFirst ? ['Sviat/BundleDeals', 'Sviat/Promo'] : ['Sviat/Promo', 'Sviat/BundleDeals'];
        $cart = $this->cart($sets, $bundleFirst);
        MidRecalculation::$action = fn() => $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 1 WHERE id = :id", ['id' => $promoId]);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        MidRecalculation::$action = null;
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);

        $this->request($cart);
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertCartSane($cart, 804.0);
    }

    /**
     * Годинник перейшов початок акції між attach і резервним кроком Promo. Дата в SQL і в PHP — один
     * момент перерахунку, тож акція почнеться з наступного запиту, а не посеред цього. Запас у добу
     * з обох боків — щоб різниця часових поясів бази й PHP не вплинула.
     */
    #[DataProvider('moduleAndSetOrders')]
    public function testClockMovingMidRecalculationNeverStacks(bool $bundleFirst, array $sets): void
    {
        $start = time() + 10 * 86400;
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], [
            'discount_percent' => 20,
            'has_date_range' => 1,
            'date_start' => date('Y-m-d H:i:s', $start),
            'date_end' => date('Y-m-d H:i:s', $start + 10 * 86400),
        ]);
        $now = $start - 86400;
        $this->clock = static function () use (&$now): int {
            return $now;
        };
        $this->moduleOrder = $bundleFirst ? ['Sviat/BundleDeals', 'Sviat/Promo'] : ['Sviat/Promo', 'Sviat/BundleDeals'];
        $cart = $this->cart($sets, $bundleFirst);
        MidRecalculation::$action = static function () use (&$now, $start): void {
            $now = $start + 86400;
        };
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        MidRecalculation::$action = null;
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 842.0);

        $this->request($cart);
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertCartSane($cart, 804.0);
    }

    /**
     * 3=2 сховали між рішенням Cart::get (безкоштовна одиниця — найдешевшому OTHER) і вкладеним
     * перерахунком. Перерахунок іде на кампаніях, з якими Cart::get вирішував, тож кандидат не отримує
     * знижки набору поруч із безкоштовним OTHER; наступний запит — лише знижка набору.
     */
    #[DataProvider('moduleAndSetOrders')]
    public function testThreeForTwoHiddenInsideCartGetNeverStacks(bool $bundleFirst, array $sets): void
    {
        $this->product(self::OTHER, 360, 5);
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE, self::OTHER]);
        $this->moduleOrder = $bundleFirst ? ['Sviat/BundleDeals', 'Sviat/Promo'] : ['Sviat/Promo', 'Sviat/BundleDeals'];
        $chain = new ChainExtender();
        $chain->newExtension(Cart::class, 'get', InsideCartGet::class, 'arm');
        $chain->newExtension(Cart::class, 'updateTotals', InsideCartGet::class, 'fire');
        $cart = $this->cart($sets, $bundleFirst);
        InsideCartGet::$action = fn() => $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 0 WHERE id = :id", ['id' => $promoId]);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1, self::OTHER => 1]);
        $this->assertTrue(InsideCartGet::$fired, 'кампанію сховано всередині Cart::get');
        $this->assertSame(
            ['lines' => ['M' => '1×500', 'C' => '1×380', 'O' => '1×360', 'gift:O' => '1×0'], 'total' => '1240', 'recorded' => []],
            $this->matrixSnapshot($cart)
        );

        $this->request($cart);
        $this->assertSame([], $this->giftLines($cart));
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);
        $this->assertCartSane($cart, 1202.0);
    }

    /**
     * Кожен перерахунок бере кампанії заново, і без Cart::get: довгий CLI-процес, що лише перераховує
     * кошик, бачить акцію, збережену після попереднього перерахунку.
     */
    public function testEveryRecalculationReadsCampaignsAgain(): void
    {
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'visible' => 0]);
        $cart = $this->cart(self::PROMO_FIRST);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);

        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 1 WHERE id = :id", ['id' => $promoId]);
        $cart->updateTotals();
        $this->assertLine($cart, self::CANDIDATE, ['sviat_promo'], 304.0);
        $this->assertCartSane($cart, 804.0);
    }

    /**
     * 3=2 вимкнули посеред першого перерахунку запиту. Cart::get бере кампанії заново й безкоштовної
     * одиниці не додає; кандидат цього запиту лишається без знижки набору, бо перерахунок почався ще
     * з 3=2. Наступний запит — знижка набору.
     */
    #[DataProvider('moduleAndSetOrders')]
    public function testThreeForTwoEndingWithinOneRequestNeverStacks(bool $bundleFirst, array $sets): void
    {
        $this->product(self::OTHER, 360, 5);
        $promoId = $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE, self::OTHER]);
        $this->moduleOrder = $bundleFirst ? ['Sviat/BundleDeals', 'Sviat/Promo'] : ['Sviat/Promo', 'Sviat/BundleDeals'];
        $cart = $this->cart($sets, $bundleFirst);
        MidRecalculation::$action = function () use ($promoId): void {
            $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 0 WHERE id = :id", ['id' => $promoId]);
            MidRecalculation::$action = null;
        };
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 2]);
        $this->assertSame(
            ['lines' => ['M' => '1×500', 'C' => '2×380'], 'total' => '1260', 'recorded' => []],
            $this->matrixSnapshot($cart)
        );

        $this->request($cart);
        $this->assertSame([], $this->giftLines($cart));
        $this->assertSame([CartBundleDiscounts::SIGN], self::signs($this->purchaseOf($cart, self::CANDIDATE)));
        $this->assertCartSane($cart, (float) $cart->total_price);
    }

    /**
     * 107.94 + 757.38 у float — 865.3199999999999, а після знижки набору 16 % (121.18), доданої назад, —
     * 865.3200000000002. Мінімальна сума 3=2 — 865.32: контракт і кошик мусять вирішити однаково, інакше
     * безкоштовна одиниця стоїть поруч зі знижкою набору.
     */
    #[DataProvider('setOrders')]
    public function testThreeForTwoMinOrderAtCentBoundary(array $sets): void
    {
        $currencies = ServiceLocator::getInstance()->getService(EntityFactory::class)->get(CurrenciesEntity::class);
        $main = $currencies->getMainCurrency();
        $cents = $main->cents;
        $this->pdo->perform("UPDATE {$this->prefix}currencies SET cents = 2 WHERE id = :id", ['id' => (int) $main->id]);
        $main->cents = 2;
        try {
            $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '0';
            $this->product(self::BIG_MAIN, 107.94, 5);
            $this->product(self::OTHER, 757.38, 5);
            $this->candidate(self::BIG_MAIN, self::OTHER, 16);
            $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::BIG_MAIN, self::OTHER], ['min_order_amount' => 865.32]);
            $cart = $this->cart($sets);
            $this->buy($cart, [self::BIG_MAIN => 1, self::OTHER => 1]);

            for ($pass = 0; $pass < 3; $pass++) {
                $this->assertLine($cart, self::OTHER, [], 757.38);
                $this->assertLine($cart, self::BIG_MAIN, [], 107.94);
                $this->assertCount(1, $this->giftLines($cart), 'безкоштовна одиниця 3=2');
                $this->assertCartSane($cart, 865.32);
                $cart->updateTotals();
            }
        } finally {
            $main->cents = $cents;
        }
    }

    /** Основний в акції прибрали: кандидат без знижки набору, і акції основного теж немає. */
    #[DataProvider('setOrders')]
    public function testMainRemovedWithPromoOnMain(array $sets): void
    {
        $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN], ['discount_percent' => 20]);
        $cart = $this->cart($sets);
        $this->buy($cart, [self::MAIN => 1, self::CANDIDATE => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 342.0);

        $cart->deleteItem($this->variants[self::MAIN]);
        $this->request($cart);
        $this->assertLine($cart, self::CANDIDATE, [], 380.0);
        $this->assertCartSane($cart, 380.0);
    }

    /**
     * «Лише дешевші»: дорожчий варіант кандидата, обраний у кошику, знижки набору не отримує —
     * блок показав би його ціну як дорожчу за основний. Вимкнене налаштування — отримує.
     */
    public function testCheaperOnlyChecksBoughtVariant(): void
    {
        $expensive = $this->variant(self::CANDIDATE, 900, 5);
        $cart = $this->cart(self::PROMO_FIRST);
        $this->buy($cart, [self::MAIN => 1], [$expensive => 1]);

        $this->assertLine($cart, self::CANDIDATE, [], 900.0);
        $this->assertCartSane($cart, 1400.0);

        // Основних вистачає на обидві одиниці кандидата, тож дорогий варіант відсікає лише ціна.
        $this->buy($cart, [self::MAIN => 2], [$expensive => 1, $this->variants[self::CANDIDATE] => 1]);
        $cheap = $this->purchaseOfVariant($cart, $this->variants[self::CANDIDATE]);
        $this->assertSame([CartBundleDiscounts::SIGN], self::signs($cheap), 'дешевий варіант — зі знижкою');
        $this->assertSame(342.0, (float) $cheap->price);
        $this->assertSame([], self::signs($this->purchaseOfVariant($cart, $expensive)), 'дорогий — без');
        $this->assertCartSane($cart, 2242.0);

        // Дорожчий основний з меншим відсотком дозволяє дорогий варіант: знижка від нього, а не жодної.
        $this->product(self::BIG_MAIN, 1000, 5);
        $this->candidate(self::BIG_MAIN, self::CANDIDATE, 5);
        $this->buy($cart, [self::MAIN => 1, self::BIG_MAIN => 1], [$expensive => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 855.0);

        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '0';
        $this->buy($cart, [self::MAIN => 1], [$expensive => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], 810.0);
    }

    /**
     * «Лише дешевші» з кількома варіантами основного: блок позначає, з якими варіантами діє ціна
     * набору (JS ховає пропозицію за іншого), і для кожного варіанта кошик дає саме те, що показано.
     */
    public function testBlockMarksMainVariantsThatKeepBundlePrice(): void
    {
        $cheapMain = $this->variant(self::MAIN, 300, 5);
        $cart = $this->cart(self::PROMO_FIRST);
        $main = ServiceLocator::getInstance()->getService(ProductsHelper::class)->getList(['id' => [self::MAIN]])[self::MAIN];
        $this->assertCount(2, $main->variants);
        $this->assertSame($this->variants[self::MAIN], (int) $main->variant->id, 'сторінка відкривається з дорожчим варіантом');

        $offers = $this->offersHelper()->forProduct($main)['offers'];
        $this->assertCount(1, $offers);
        $offer = $offers[0];
        $this->assertSame((string) $this->variants[self::MAIN], $offer->bundle_main_variant_ids);

        foreach (array_keys($main->variants) as $mainVariantId) {
            $this->buy($cart, [self::CANDIDATE => 1], [$mainVariantId => 1]);
            $shown = in_array((string) $mainVariantId, explode(',', $offer->bundle_main_variant_ids), true);
            $candidate = $this->purchaseOf($cart, self::CANDIDATE);
            $this->assertSame($shown ? [CartBundleDiscounts::SIGN] : [], self::signs($candidate), "варіант основного $mainVariantId");
            $this->assertSame($shown ? $offer->bundle_price : 380.0, round((float) $candidate->price, 2), "варіант основного $mainVariantId");
        }
        $this->assertSame([], self::signs($this->purchaseOf($cart, self::CANDIDATE)), 'останнім куплено дешевий варіант ' . $cheapMain);

        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '0';
        $this->assertNull($this->offersHelper()->forProduct($main)['offers'][0]->bundle_main_variant_ids, 'без «лише дешевших» — з будь-яким варіантом');
    }

    /**
     * Основний уже в кошику дешевшим варіантом, сторінка — з дорожчим. Кошик рахує межу від
     * найдорожчого варіанта основного в ньому, тож дешевий варіант ціни набору не тримає: блок
     * додає обраний варіант, і кошик дає показану ціну. Кілька варіантів основного — межа від дорожчого.
     */
    public function testMainInCartAsCheaperVariantGetsSelectedVariantAdded(): void
    {
        $cheapMain = $this->variant(self::MAIN, 300, 5);
        $cart = $this->cart(self::PROMO_FIRST);
        $main = ServiceLocator::getInstance()->getService(ProductsHelper::class)->getList(['id' => [self::MAIN]])[self::MAIN];
        $selected = (int) $main->variant->id;
        $offer = $this->offersHelper()->forProduct($main)['offers'][0];
        $allowed = array_map(intval(...), explode(',', (string) $offer->bundle_main_variant_ids));

        $this->buy($cart, [], [$cheapMain => 1]);
        $inCart = BundleDealsBlockPlugin::mainVariantsInCart($main, $cart);
        $this->assertSame([$cheapMain], $inCart);
        $this->assertSame([], array_values(array_intersect($inCart, $allowed)), 'дешевий варіант у кошику ціни набору не дає — блок додасть обраний');

        // Контроль: без обраного варіанта кошик ціни набору не дає.
        $this->buy($cart, [self::CANDIDATE => 1], [$cheapMain => 1]);
        $this->assertLine($cart, self::CANDIDATE, [], 380.0);

        $this->buy($cart, [self::CANDIDATE => 1], [$cheapMain => 1, $selected => 1]);
        $this->assertLine($cart, self::CANDIDATE, [CartBundleDiscounts::SIGN], $offer->bundle_price);
        $inCart = BundleDealsBlockPlugin::mainVariantsInCart($main, $cart);
        sort($inCart);
        $expected = [$selected, $cheapMain];
        sort($expected);
        $this->assertSame($expected, $inCart);
        $this->assertNotSame([], array_intersect($inCart, $allowed), 'дорожчий варіант уже є — блок основний удруге не додає');

        $this->assertSame([], BundleDealsBlockPlugin::mainVariantsInCart($main, null));
    }

    /**
     * Очікувані позиції кошика для кожного сценарію матриці й кроку: позиція → «кількість×ціна знаки»
     * (p — sviat_promo, b — sviat_bundle), підсумок, рядки звіту (товар@відсоток). Однакові за будь-якого
     * порядку модулів і наборів і в кожному з трьох проходів.
     */
    private const array MATRIX = [
        'percent_candidate' => [
            'buy' => [['M' => '1×500', 'C' => '1×304 p'], 804, []],
        ],
        'percent_main' => [
            'buy' => [['M' => '1×400 p', 'C' => '1×342 b'], 742, ['C@10']],
        ],
        'fixed_candidate' => [
            'buy' => [['M' => '1×500', 'C' => '1×330 p'], 830, []],
        ],
        'fixed_above_price' => [
            'buy' => [['M' => '1×500', 'C' => '1×342 b'], 842, ['C@10']],
        ],
        'quantity_threshold' => [
            'below' => [['M' => '1×500', 'C' => '2×361 b'], 1222, ['C@10']],
            'at' => [['M' => '1×500', 'C' => '3×323 p'], 1469, []],
        ],
        'gift_candidate' => [
            'buy' => [['M' => '1×500', 'C' => '1×380', 'gift:G' => '1×0'], 880, []],
        ],
        'gift_main' => [
            'buy' => [['M' => '1×500', 'C' => '1×342 b', 'gift:G' => '1×0'], 842, ['C@10']],
        ],
        'three_two_candidate' => [
            'below' => [['M' => '1×500', 'C' => '1×342 b'], 842, ['C@10']],
            'at' => [['M' => '1×500', 'C' => '2×380', 'gift:C' => '1×0'], 1260, []],
            'above' => [['M' => '1×500', 'C' => '2×380', 'O' => '1×360', 'gift:O' => '1×0'], 1620, []],
        ],
        'three_two_near_min' => [
            'buy' => [['M' => '2×500', 'C' => '1×342 b', 'gift:M' => '1×0'], 1342, ['C@10']],
        ],
        'min_order_pending_met' => [
            'pending' => [['M' => '1×500', 'C' => '1×342 b'], 842, ['C@10']],
            'met' => [['M' => '2×500', 'C' => '1×304 p'], 1304, []],
        ],
        'min_order_980' => [
            'buy' => [['M' => '1×500', 'C' => '1×304 p', 'O' => '1×150 b'], 954, ['O@50']],
        ],
        'add_remove' => [
            'two' => [['M' => '1×500', 'C' => '1×342 b'], 842, ['C@10']],
            'add_other' => [['M' => '1×500', 'C' => '1×342 b', 'O' => '1×240 p'], 1082, ['C@10']],
            'more_main' => [['M' => '2×500', 'C' => '1×342 b', 'O' => '1×240 p'], 1582, ['C@10']],
            'remove_main' => [['C' => '1×380', 'O' => '1×300'], 680, []],
        ],
        'mutual_pair_promo_cheaper' => [
            'buy' => [['M' => '1×425 b', 'C' => '1×304 p'], 729, ['M@15']],
        ],
        'gap_fixed_above_min_order' => [
            'buy' => [['M' => '1×400 p', 'C' => '1×304 p'], 704, []],
        ],
        'gap_fixed_above_min_order_mutual' => [
            'buy' => [['M' => '1×400 p', 'C' => '1×304 p'], 704, []],
        ],
    ];

    /** @return array<string, array{string, bool, string}> */
    public static function matrixCells(): array
    {
        $cells = [];
        foreach (array_keys(self::MATRIX) as $scenario) {
            foreach (['Promo вище' => false, 'набір вище' => true] as $modules => $bundleFirst) {
                foreach (['PROMO_FIRST', 'BUNDLE_FIRST'] as $sets) {
                    $cells["$scenario / $modules / $sets"] = [$scenario, $bundleFirst, $sets];
                }
            }
        }

        return $cells;
    }

    /**
     * Порядок модулів (ok_modules.position, отже й розширень кошика) і порядок наборів позиції не
     * змінюють жодної ціни, і жодна позиція не тримає двох знижок — у кожному з трьох перерахунків
     * запиту. Від подвійної знижки береже лише контракт Promo, без стану позицій.
     */
    #[DataProvider('matrixCells')]
    public function testModuleAndSetOrderNeverChangePrices(string $scenario, bool $bundleFirst, string $sets): void
    {
        $this->moduleOrder = $bundleFirst ? ['Sviat/BundleDeals', 'Sviat/Promo'] : ['Sviat/Promo', 'Sviat/BundleDeals'];
        $steps = $this->matrixScenario($scenario);
        $cart = $this->cart($sets === 'PROMO_FIRST' ? self::PROMO_FIRST : self::BUNDLE_FIRST, $bundleFirst);
        foreach ($steps as $step => $run) {
            $run($cart);
            [$lines, $total, $recorded] = self::MATRIX[$scenario][$step];
            for ($pass = 1; $pass <= 3; $pass++) {
                if ($pass > 1) {
                    $cart->updateTotals();
                }
                $this->assertSame(
                    ['lines' => $lines, 'total' => (string) $total, 'recorded' => $recorded],
                    $this->matrixSnapshot($cart),
                    "$step, перерахунок $pass"
                );
            }
        }
    }

    /** @return array{lines: array<string, string>, total: string, recorded: list<string>} */
    private function matrixSnapshot(Cart $cart): array
    {
        $labels = [self::MAIN => 'M', self::CANDIDATE => 'C', self::GIFT => 'G', self::OTHER => 'O'];
        $short = [CartBundleDiscounts::SIGN => 'b', 'sviat_promo' => 'p'];
        $lines = [];
        $bundled = [];
        foreach ($cart->purchases as $key => $purchase) {
            $signs = array_map(static fn(string $sign): string => $short[$sign] ?? $sign, self::signs($purchase));
            $label = (empty($purchase->variant->gift_product_id) ? '' : 'gift:') . $labels[(int) $purchase->product_id];
            $lines[$label] = $purchase->amount . '×' . round((float) $purchase->price, 2) . ($signs !== [] ? ' ' . implode('+', $signs) : '');
            if (in_array('b', $signs, true)) {
                $bundled[$key] = true;
            }
        }
        $order = array_flip(['M', 'C', 'O', 'gift:G', 'gift:M', 'gift:C', 'gift:O']);
        uksort($lines, static fn(string $a, string $b): int => $order[$a] <=> $order[$b]);

        // Те саме, що OrderLinesRecorder пише у звіт: знижка набору, яку позиція справді отримала.
        $recorded = [];
        foreach (array_intersect_key($this->cartExtenderDiscounts()->perPurchase($cart), $bundled) as $key => $line) {
            $recorded[] = $labels[(int) $cart->purchases[$key]->product_id] . '@' . $line['percent'];
        }

        return ['lines' => $lines, 'total' => (string) round((float) $cart->total_price, 2), 'recorded' => $recorded];
    }

    /** @return array<string, \Closure(Cart): void> крок → дія покупця */
    private function matrixScenario(string $scenario): array
    {
        $buy = fn(array $amounts): \Closure => fn(Cart $cart) => $this->buy($cart, $amounts);
        $pair = [self::MAIN => 1, self::CANDIDATE => 1];
        switch ($scenario) {
            case 'percent_candidate':
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20]);
                return ['buy' => $buy($pair)];
            case 'percent_main':
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN], ['discount_percent' => 20]);
                return ['buy' => $buy($pair)];
            case 'fixed_candidate':
                $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::CANDIDATE], ['discount_fixed' => 50]);
                return ['buy' => $buy($pair)];
            case 'fixed_above_price':
                $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::CANDIDATE], ['discount_fixed' => 400]);
                return ['buy' => $buy($pair)];
            case 'quantity_threshold':
                $this->tier($this->campaign(PromoCampaignEntity::TYPE_QUANTITY, [self::CANDIDATE]), 3, 15);
                return ['below' => $buy([self::MAIN => 1, self::CANDIDATE => 2]), 'at' => $buy([self::MAIN => 1, self::CANDIDATE => 3])];
            case 'gift_candidate':
            case 'gift_main':
                $promoId = $this->campaign(PromoCampaignEntity::TYPE_GIFT, [$scenario === 'gift_main' ? self::MAIN : self::CANDIDATE]);
                $this->pdo->perform("INSERT INTO {$this->prefix}sviat__promo_gift (promo_id, gift_id, position) VALUES (:p, :g, 0)", ['p' => $promoId, 'g' => self::GIFT]);
                return ['buy' => $buy($pair)];
            case 'three_two_candidate':
                $this->product(self::OTHER, 360, 5);
                $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::CANDIDATE, self::OTHER]);
                return [
                    'below' => $buy($pair),
                    'at' => $buy([self::MAIN => 1, self::CANDIDATE => 2]),
                    'above' => $buy([self::MAIN => 1, self::CANDIDATE => 2, self::OTHER => 1]),
                ];
            case 'three_two_near_min':
                $this->campaign(PromoCampaignEntity::TYPE_BUNDLE_3X2, [self::MAIN], ['min_order_amount' => 1360]);
                return ['buy' => $buy([self::MAIN => 2, self::CANDIDATE => 1])];
            case 'min_order_pending_met':
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'min_order_amount' => 1000]);
                return ['pending' => $buy($pair), 'met' => $buy([self::MAIN => 2, self::CANDIDATE => 1])];
            case 'min_order_980':
                $this->product(self::OTHER, 300, 5);
                $this->candidate(self::MAIN, self::OTHER, 50);
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20, 'min_order_amount' => 980]);
                return ['buy' => $buy([self::MAIN => 1, self::CANDIDATE => 1, self::OTHER => 1])];
            case 'add_remove':
                $this->product(self::OTHER, 300, 5);
                $this->candidate(self::MAIN, self::OTHER, 50);
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::OTHER], ['discount_percent' => 20, 'min_order_amount' => 1100]);
                return [
                    'two' => $buy($pair),
                    'add_other' => function (Cart $cart): void {
                        $cart->addItem($this->variants[self::OTHER], 1);
                        $cart->get();
                    },
                    'more_main' => function (Cart $cart): void {
                        $cart->updateItem($this->variants[self::MAIN], 2);
                        $cart->get();
                    },
                    'remove_main' => function (Cart $cart): void {
                        $cart->deleteItem($this->variants[self::MAIN]);
                        $cart->get();
                    },
                ];
            case 'mutual_pair_promo_cheaper':
                $this->candidate(self::CANDIDATE, self::MAIN, 15);
                $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '0';
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::CANDIDATE], ['discount_percent' => 20]);
                return ['buy' => $buy($pair)];
            case 'gap_fixed_above_min_order_mutual':
                $this->candidate(self::CANDIDATE, self::MAIN, 15);
                $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '0';
                // no break: далі ті самі кампанії
            case 'gap_fixed_above_min_order':
                $this->campaign(PromoCampaignEntity::TYPE_FIXED, [self::CANDIDATE], ['discount_fixed' => 400, 'min_order_amount' => 850, 'position' => 0]);
                $this->campaign(PromoCampaignEntity::TYPE_PERCENT, [self::MAIN, self::CANDIDATE], ['discount_percent' => 20, 'position' => 1]);
                return ['buy' => $buy($pair)];
        }
        $this->fail("невідомий сценарій $scenario");
    }

    private function cartExtenderDiscounts(): CartBundleDiscounts
    {
        $entities = ServiceLocator::getInstance()->getService(EntityFactory::class);

        return new CartBundleDiscounts($this->settings(), $entities, new BundlePrice($entities), $this->promoCampaigns(), new NullLogger());
    }

    /**
     * @param array<int, int> $amounts товар → кількість (перший варіант)
     * @param array<int, int> $variantAmounts варіант → кількість
     */
    private function buy(Cart $cart, array $amounts, array $variantAmounts = []): void
    {
        $_SESSION['shopping_cart'] = [];
        foreach ($amounts as $productId => $amount) {
            $_SESSION['shopping_cart'][$this->variants[$productId]] = $amount;
        }
        foreach ($variantAmounts as $variantId => $amount) {
            $_SESSION['shopping_cart'][$variantId] = $amount;
        }
        $this->request($cart);
    }

    /** Новий запит: позиції із сесії й Cart::get, як у контролері. */
    private function request(Cart $cart): void
    {
        $cart->getPurchases($_SESSION['shopping_cart'] ?? []);
        $cart->get();
    }

    /** @param list<array{set:string, partial:bool}> $sets */
    private function cart(array $sets, bool $bundleFirst = false): Cart
    {
        AdminSets::$sets = array_map(static fn(array $set): \stdClass => (object) $set, $sets);
        $locator = ServiceLocator::getInstance();
        $entityFactory = $locator->getService(EntityFactory::class);
        $discountsHelper = $locator->getService(DiscountsHelper::class);

        $cart = new Cart(
            $entityFactory,
            $locator->getService(Settings::class),
            $locator->getService(ProductsHelper::class),
            $locator->getService(MoneyHelper::class),
            $locator->getService(MainHelper::class),
            $locator->getService(Discounts::class),
            $discountsHelper,
        );

        $this->eligibility = new PromotionEligibility($entityFactory, $this->clock);
        $pipeline = new CartDiscountPipeline($entityFactory, $this->eligibility, $discountsHelper);
        $this->replaceServiceInContainer(PromotionEligibility::class, $this->eligibility);
        $this->replaceServiceInContainer(PromoCartHooks::class, new PromoCartHooks(
            $entityFactory,
            $locator->getService(ProductsHelper::class),
            $cart,
            $pipeline,
            $this->eligibility,
            $locator->getService(FrontTranslations::class),
        ));
        $this->replaceServiceInContainer(PromoProductsExtender::class, new PromoProductsExtender(
            new PromoProductDisplayService($this->eligibility, new NullLogger(), $entityFactory),
            $this->eligibility,
        ));
        $this->replaceServiceInContainer(CartExtender::class, $this->cartExtender());

        $chain = new ChainExtender();
        $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', AdminSets::class, 'sets');
        $bundle = static function () use ($chain): void {
            $chain->newExtension(Cart::class, 'attachDiscounts', CartExtender::class, 'attachBundleDiscounts');
            $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', CartExtender::class, 'appendBundleSet');
        };
        if ($bundleFirst) {
            $bundle();
        }
        $chain->newExtension(Cart::class, 'updateTotals', PromoCartHooks::class, 'beginCartRecalculation');
        $chain->newExtension(Cart::class, 'attachDiscounts', PromoCartHooks::class, 'attachSviatPromoPurchaseDiscounts');
        $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', PromoCartHooks::class, 'prependSviatPromoPurchaseSet');
        $chain->newExtension(Cart::class, 'applyPurchasesDiscounts', PromoCartHooks::class, 'applySviatPromosToPurchases');
        $chain->newExtension(Cart::class, 'get', PromoCartHooks::class, 'addPromoGiftPurchases');
        $chain->newExtension(ProductsHelper::class, 'getList', PromoProductsExtender::class, 'decorateListProducts');
        if (!$bundleFirst) {
            $bundle();
        }
        $chain->newExtension(Cart::class, 'attachDiscounts', MidRecalculation::class, 'run');

        return $cart;
    }

    private function cartExtender(): CartExtender
    {
        $locator = ServiceLocator::getInstance();

        $entities = $locator->getService(EntityFactory::class);
        $discounts = new CartBundleDiscounts($this->settings(), $entities, new BundlePrice($entities), $this->promoCampaigns(), new NullLogger());
        $origins = new BundleOrigins(new Request());

        return new CartExtender($discounts, new OrderLinesRecorder($this->settings(), $entities, $discounts, $origins), $origins, new NullLogger());
    }

    private function promoCampaigns(): PromoCampaigns
    {
        $running = [];
        foreach ($this->moduleOrder as $module) {
            [$vendor, $name] = explode('/', $module);
            $running[$module] = ['vendor' => $vendor, 'module_name' => $name, 'is_active' => 1];
        }
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturnCallback(static fn(): array => $running);

        return new PromoCampaigns($modules, fn(): CartRewards => new CartRewards($this->eligibility));
    }

    private function settings(): BundleSettings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->stored[$name] ?? null);

        return new BundleSettings($settings);
    }

    /**
     * Блок на сторінці основного не обіцяє ціни, якої не дасть кошик: кандидат в акції Promo
     * в блок не потрапляє, а показаний коштує в блоці стільки ж, скільки в кошику поруч з основним.
     */
    private function assertBlockKeepsPromise(Cart $cart, bool $expectOffer = false): void
    {
        $main = ServiceLocator::getInstance()->getService(ProductsHelper::class)->getList(['id' => [self::MAIN]])[self::MAIN] ?? null;
        $this->assertNotNull($main);
        $block = $this->offersHelper()->forProduct($main);

        if (!$expectOffer) {
            $this->assertSame([], $block['offers'], 'кандидат в акції Promo — не в блоці');

            return;
        }
        $this->assertCount(1, $block['offers']);
        $candidate = $this->purchaseOf($cart, self::CANDIDATE);
        $this->assertSame($block['offers'][0]->bundle_price, round((float) $candidate->price, 2), 'ціна блоку = ціна кошика');
        $this->assertSame(round((float) $this->purchaseOf($cart, self::MAIN)->price, 2), round((float) $main->variant->price, 2), 'ціна основного в блоці = в кошику');
    }

    private function explainer(): OfferExplainer
    {
        $locator = ServiceLocator::getInstance();

        return new OfferExplainer(
            $locator->getService(QueryFactory::class),
            $locator->getService(EntityFactory::class),
            $locator->getService(ProductsHelper::class),
            $this->offersHelper(),
            $this->settings(),
            new CandidateMatcher(),
            $this->promoCampaigns(),
            new StoredCandidates($locator->getService(QueryFactory::class)),
            new CatalogSnapshot($locator->getService(QueryFactory::class), $locator->getService(Database::class)),
            new BundleRules($locator->getService(EntityFactory::class)),
        );
    }

    private function offersHelper(): BundleOffersHelper
    {
        return new BundleOffersHelper(
            new StoredCandidates(ServiceLocator::getInstance()->getService(QueryFactory::class)),
            ServiceLocator::getInstance()->getService(ProductsHelper::class),
            $this->settings(),
            $this->promoCampaigns(),
            new BundlePrice(ServiceLocator::getInstance()->getService(EntityFactory::class)),
        );
    }

    /** @param list<string> $signs */
    private function assertLine(Cart $cart, int $productId, array $signs, float $price): void
    {
        $purchase = $this->purchaseOf($cart, $productId);
        $this->assertSame($signs, self::signs($purchase), "знижки позиції $productId");
        $this->assertSame($price, round((float) $purchase->price, 2), "ціна позиції $productId");
    }

    /**
     * Інваріанти кошика: на позиції не більше однієї знижки (Promo чи набору), ціни не від'ємні,
     * подарунки безкоштовні, підсумок — сума рядків.
     */
    private function assertCartSane(Cart $cart, float $total): void
    {
        $sum = 0.0;
        foreach ($cart->purchases as $purchase) {
            $this->assertLessThanOrEqual(1, count($purchase->discounts), 'знижки сумуються: ' . implode(',', self::signs($purchase)));
            $this->assertGreaterThanOrEqual(0.0, (float) $purchase->price);
            $this->assertGreaterThanOrEqual(0.0, (float) $purchase->meta->total_price);
            if (!empty($purchase->variant->gift_product_id)) {
                $this->assertSame(0.0, (float) $purchase->meta->total_price, 'подарунок безкоштовний');
            }
            $sum += (float) $purchase->meta->total_price;
        }
        $this->assertEqualsWithDelta($total, $sum, 0.001, 'сума рядків');
        $this->assertEqualsWithDelta($total, (float) $cart->total_price, 0.001, 'підсумок кошика');
    }

    /** @return list<Purchase> */
    private function giftLines(Cart $cart): array
    {
        return array_values(array_filter($cart->purchases, static fn(Purchase $p): bool => !empty($p->variant->gift_product_id)));
    }

    /** @return list<string> */
    private static function signs(Purchase $purchase): array
    {
        return array_map(static fn(Discount $d): string => (string) $d->sign, array_values((array) $purchase->discounts));
    }

    private function purchaseOf(Cart $cart, int $productId): Purchase
    {
        foreach ($cart->purchases as $purchase) {
            if ((int) $purchase->product_id === $productId && empty($purchase->variant->gift_product_id)) {
                return $purchase;
            }
        }
        $this->fail("у кошику немає товару $productId");
    }

    private function purchaseOfVariant(Cart $cart, int $variantId): Purchase
    {
        foreach ($cart->purchases as $purchase) {
            if ((int) $purchase->variant->id === $variantId && empty($purchase->variant->gift_product_id)) {
                return $purchase;
            }
        }
        $this->fail("у кошику немає варіанта $variantId");
    }

    /**
     * @param list<int> $productIds область дії — товари
     * @param array<string, int|float|string> $fields
     */
    private function campaign(string $type, array $productIds, array $fields = []): int
    {
        $row = $fields + [
            'promo_type' => $type,
            'visible' => 1,
            'position' => 0,
            'has_date_range' => 0,
        ];
        $columns = array_keys($row);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promos (name, annotation, description, " . implode(', ', $columns) . ")
             VALUES ('bundle-promo-test', '', '', :" . implode(', :', $columns) . ')',
            $row
        );
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}lang_sviat__promos (lang_id, sviat_promos_id, name, annotation, description)
             SELECT id, :id, 'bundle-promo-test', '', '' FROM {$this->prefix}languages",
            ['id' => $id]
        );
        foreach ($productIds as $productId) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}sviat__promo_object (promo_id, object_id, type, exclude) VALUES (:p, :o, 'product', 0)",
                ['p' => $id, 'o' => $productId]
            );
        }

        return $id;
    }

    private function tier(int $promoId, int $minQuantity, float $percent): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promo_quantity_tiers (promo_id, min_quantity, percent) VALUES (:p, :q, :pct)",
            ['p' => $promoId, 'q' => $minQuantity, 'pct' => $percent]
        );
    }

    private function candidate(int $main, int $candidate, int $percent): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__bundle_candidates (product_id, candidate_product_id, rule_id, percent, position)
             VALUES (:p, :c, NULL, :percent, 0)",
            ['p' => $main, 'c' => $candidate, 'percent' => $percent]
        );
    }

    private function product(int $id, float $price, int $stock): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products (id, url, brand_id, name, visible, meta_title, meta_keywords, meta_description, external_id, main_category_id)
             VALUES (:id, :url, 0, :name, 1, '', '', '', '', 0)",
            ['id' => $id, 'url' => 'bundle-promo-test-' . $id, 'name' => 'bundle-promo-test-' . $id]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}lang_products (lang_id, product_id, name)
             SELECT id, :id, :name FROM {$this->prefix}languages",
            ['id' => $id, 'name' => 'bundle-promo-test-' . $id]
        );
        $this->variants[$id] = $this->variant($id, $price, $stock, 0);
    }

    private function variant(int $productId, float $price, int $stock, int $position = 1): int
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id)
             VALUES (:p, :sku, :price, :stock, :position, :currency)",
            ['p' => $productId, 'sku' => 'bundle-promo-test-' . $productId . '-' . $position, 'price' => $price, 'stock' => $stock, 'position' => $position, 'currency' => $this->currencyId]
        );

        return (int) $this->pdo->lastInsertId();
    }
}

/** Набори позиції, як їх уписав адміністратор у «Замовлення → Знижки». */
class AdminSets implements ExtensionInterface
{
    /** @var list<object>|null */
    public static ?array $sets = null;

    public function sets($sets): ?array
    {
        return self::$sets;
    }
}

/** Дія посеред перерахунку кошика: після attachDiscounts обох модулів, до резервного кроку Promo. */
class MidRecalculation implements ExtensionInterface
{
    /** @var (\Closure(): void)|null */
    public static ?\Closure $action = null;

    public function run($cart)
    {
        if (self::$action !== null) {
            (self::$action)();
        }

        return $cart;
    }
}

/** Дія всередині Cart::get: перед вкладеним Cart::updateTotals, після рішень Promo про подарунки. */
class InsideCartGet implements ExtensionInterface
{
    /** @var (\Closure(): void)|null */
    public static ?\Closure $action = null;
    public static bool $armed = false;
    public static bool $fired = false;

    public static function reset(): void
    {
        self::$action = null;
        self::$armed = false;
        self::$fired = false;
    }

    public function arm($cart)
    {
        self::$armed = !self::$fired;

        return $cart;
    }

    public function fire($cart)
    {
        if (self::$armed && self::$action !== null) {
            (self::$action)();
            self::$armed = false;
            self::$fired = true;
        }

        return $cart;
    }
}

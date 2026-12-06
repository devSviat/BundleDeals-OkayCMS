<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\Cart;
use Okay\Core\Classes\Discount;
use Okay\Core\Classes\Purchase;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Core\Request;
use Okay\Core\Settings;
use Okay\Entities\CurrenciesEntity;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Extenders\CartExtender;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundlePrice;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\OrderLinesRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;

class CartExtenderTest extends TestCase
{
    public function testLinesGroupVariantsOfOneProduct(): void
    {
        $lines = $this->discounts()->lines([
            $this->purchase(1, 500.0, 1),
            $this->purchase(2, 380.0, 2),
            $this->purchase(2, 350.0, 1),
        ]);

        $this->assertSame([
            1 => ['amount' => 1, 'unitPrice' => 500.0, 'eligible' => true],
            2 => ['amount' => 3, 'unitPrice' => 350.0, 'eligible' => true],
        ], $lines);
    }

    public function testDeadLinesAreDropped(): void
    {
        $hidden = $this->purchase(1, 100.0, 1);
        $hidden->product->visible = 0;
        $soldOut = $this->purchase(2, 100.0, 1, stock: 0);
        $gift = $this->purchase(3, 100.0, 1);
        $gift->variant->gift_product_id = 9;
        $free = $this->purchase(4, 0.0, 1);

        $this->assertSame([], $this->discounts()->lines([$hidden, $soldOut, $gift, $free]));
    }

    public function testUnlimitedStockIsLive(): void
    {
        $purchase = $this->purchase(1, 100.0, 1, stock: 0);
        $purchase->variant->infinity = 1;

        $this->assertArrayHasKey(1, $this->discounts()->lines([$purchase]));
    }

    /** Позначка акції в позиції залежить від порядку розширень, тож лінії її не читають: акції — з контракту Promo. */
    public function testLinesIgnorePromoMarkOnPurchase(): void
    {
        $promo = $this->purchase(2, 380.0, 1);
        $promo->availableDiscounts['sviat_promo'] = new Discount();

        $this->assertTrue($this->discounts()->lines([$this->purchase(1, 500.0, 1), $promo])[2]['eligible']);
    }

    public function testDisabledModuleMakesNoQueryAndClearsOldDiscount(): void
    {
        $candidate = $this->purchase(2, 380.0, 1);
        $candidate->availableDiscounts[CartBundleDiscounts::SIGN] = new Discount();

        $this->extender(enabled: false, entities: $this->noEntities())->attachBundleDiscounts($this->cart([$this->purchase(1, 500.0, 1), $candidate]));

        $this->assertArrayNotHasKey(CartBundleDiscounts::SIGN, $candidate->availableDiscounts);
    }

    public function testSingleProductMakesNoQuery(): void
    {
        $this->extender(entities: $this->noEntities())->attachBundleDiscounts($this->cart([$this->purchase(1, 500.0, 3)]));
    }

    /**
     * Акції Promo в кошику — до двох запитів кампаній на кожен перерахунок. Кошик без жодної пари з
     * таблиці кандидатів знижки набору не дасть, тож Promo в ньому не питаємо.
     */
    public function testCartWithoutPairsDoesNotAskPromo(): void
    {
        $resolved = 0;
        $promo = new PromoCampaigns($this->promoRunning(), static function () use (&$resolved): null {
            $resolved++;

            return null;
        });

        $this->extender(entities: $this->candidates([]), promo: $promo)
            ->attachBundleDiscounts($this->cart([$this->purchase(1, 500.0, 1), $this->purchase(2, 380.0, 1)]));
        $this->assertSame(0, $resolved);

        $this->extender(entities: $this->candidates([(object) ['product_id' => 1, 'candidate_product_id' => 2, 'percent' => 5, 'rule_id' => null]]), promo: $promo)
            ->attachBundleDiscounts($this->cart([$this->purchase(1, 500.0, 1), $this->purchase(2, 380.0, 1)]));
        $this->assertSame(1, $resolved, 'з парою акції Promo перевіряються');
    }

    /**
     * Пара є, але кандидата забрав Promo (акція позиції чи подарунок за нього): знижки набору на ньому
     * немає. Promo тепер питають після запиту пар, тож це має триматися й без бази.
     */
    #[DataProvider('promoTakesCandidate')]
    public function testPairWithCandidateTakenByPromoGivesNoDiscount(bool $discounted, bool $gift): void
    {
        $eligibility = new class ($discounted ? [2 => true] : []) extends PromotionEligibility {
            /** @param array<int, true> $discounted */
            public function __construct(private readonly array $discounted)
            {
            }

            public function productIdsWithLineDiscount(Cart $cart): array
            {
                return $this->discounted;
            }

            public function bundleCampaignsForCart(Cart $cart): array
            {
                return [];
            }

            public function lineIsBonusGift(Purchase $purchase): bool
            {
                return !empty($purchase->variant->gift_product_id);
            }
        };
        $rewards = new CartRewards($eligibility);
        $promo = new PromoCampaigns($this->promoRunning(), static fn(): CartRewards => $rewards);
        $purchases = [$this->purchase(1, 500.0, 1), $this->purchase(2, 380.0, 1)];
        if ($gift) {
            $giftLine = $this->purchase(3, 0.0, 1);
            $giftLine->variant->gift_product_id = 2;
            $purchases[] = $giftLine;
        }
        $entities = $this->candidates([(object) ['product_id' => 1, 'candidate_product_id' => 2, 'percent' => 5, 'rule_id' => null]]);
        $settings = new BundleSettings($this->settings(true));
        $discounts = new CartBundleDiscounts($settings, $entities, new BundlePrice($entities), $promo, new NullLogger());

        $this->assertSame([], $discounts->perPurchase($this->cart($purchases)));
    }

    /** @return array<string, array{bool, bool}> */
    public static function promoTakesCandidate(): array
    {
        return ['акція позиції' => [true, false], 'подарунок за кандидата' => [false, true]];
    }

    public function testPairWithoutPromoGivesDiscount(): void
    {
        $entities = $this->candidates([(object) ['product_id' => 1, 'candidate_product_id' => 2, 'percent' => 5, 'rule_id' => null]]);
        $discounts = new CartBundleDiscounts(new BundleSettings($this->settings(true)), $entities, new BundlePrice($entities), $this->noPromo(), new NullLogger());

        $this->assertSame([1 => ['value' => 19.0, 'mainId' => 1, 'percent' => 5, 'ruleId' => null]], $discounts->perPurchase($this->cart([$this->purchase(1, 500.0, 1), $this->purchase(2, 380.0, 1)])));
    }

    /**
     * Два варіанти кандидата й два основні з різними стелями «лише дешевші»: сума знижки не
     * залежить від порядку позицій у кошику. Дорожчий варіант (600) може взяти лише основний
     * за 1000 (30 %), дешевший (400) — будь-який: 600 × 30 % + 400 × 10 % = 220.
     */
    public function testCheaperOnlySplitDoesNotDependOnCartOrder(): void
    {
        $entities = $this->candidates([
            (object) ['product_id' => 1, 'candidate_product_id' => 3, 'percent' => 30, 'rule_id' => null],
            (object) ['product_id' => 2, 'candidate_product_id' => 3, 'percent' => 10, 'rule_id' => null],
        ]);
        $discounts = new CartBundleDiscounts(new BundleSettings($this->settings(true)), $entities, new BundlePrice($entities), $this->noPromo(), new NullLogger());
        $cheap = $this->purchase(3, 400.0, 1);
        $dear = $this->purchase(3, 600.0, 1);
        $dear->variant->id = 31;
        $mains = [$this->purchase(1, 1000.0, 1), $this->purchase(2, 500.0, 1)];

        foreach ([[$cheap, $dear], [$dear, $cheap]] as $candidates) {
            $cart = $this->cart([...$mains, ...$candidates]);
            $total = 0.0;
            foreach ($discounts->perPurchase($cart) as $key => $discount) {
                $total += $discount['value'] * $cart->purchases[$key]->amount;
            }
            $this->assertSame(220.0, $total);
        }
    }

    public function testAppendBundleSetOnceAtTheEnd(): void
    {
        $extender = $this->extender();
        $promo = (object) ['set' => '$sviat_promo', 'partial' => false];

        $sets = $extender->appendBundleSet([$promo]);
        $this->assertEquals([$promo, (object) ['set' => '$sviat_bundle', 'partial' => false]], $sets);
        $this->assertSame($sets, $extender->appendBundleSet($sets));
        $this->assertEquals([(object) ['set' => '$sviat_bundle', 'partial' => false]], $extender->appendBundleSet(null));
    }

    /** Замовлення вже створене: збій запису позначки логується, а оформлення йде далі. */
    public function testOrderLinesFailureIsLoggedNotThrown(): void
    {
        $entities = $this->createStub(EntityFactory::class);
        $entities->method('get')->willThrowException(new \PDOException('table is gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $candidate = $this->purchase(2, 380.0, 1);
        $candidate->discounts = [$this->bundleDiscount()];
        $cart = $this->cart([$this->purchase(1, 500.0, 1), $candidate]);
        $cart->purchasesToDB = [(object) ['id' => 11], (object) ['id' => 12]];
        $_SESSION[BundleOrigins::SESSION_KEY] = [2 => 1, 3 => 1];

        try {
            $this->assertSame($cart, $this->extender(logger: $logger, entities: $entities)->recordOrderLines($cart, $cart, 5));
            $this->assertSame([3 => 1], $_SESSION[BundleOrigins::SESSION_KEY], 'позначки оформлених товарів знято й після збою');
        } finally {
            unset($_SESSION[BundleOrigins::SESSION_KEY]);
        }
    }

    public function testOrderLinesSkipNonCartOrMissingOrder(): void
    {
        $extender = $this->extender(entities: $this->noEntities());

        $this->assertNull($extender->recordOrderLines(null, null, 5));
        $cart = $this->cart([$this->purchase(1, 500.0, 1)]);
        $this->assertSame($cart, $extender->recordOrderLines($cart, $cart, 0));
    }

    private function bundleDiscount(): Discount
    {
        $discount = new Discount();
        $discount->sign = CartBundleDiscounts::SIGN;

        return $discount;
    }

    private function extender(bool $enabled = true, ?LoggerInterface $logger = null, ?EntityFactory $entities = null, ?PromoCampaigns $promo = null): CartExtender
    {
        $settings = new BundleSettings($this->settings($enabled));
        $entities ??= $this->createStub(EntityFactory::class);
        $logger ??= new NullLogger();
        $discounts = new CartBundleDiscounts($settings, $entities, new BundlePrice($entities), $promo ?? $this->noPromo(), $logger);
        $origins = new BundleOrigins(new Request());

        return new CartExtender($discounts, new OrderLinesRecorder($settings, $entities, $discounts, $origins), $origins, $logger);
    }

    private function discounts(): CartBundleDiscounts
    {
        return new CartBundleDiscounts(new BundleSettings($this->settings(true)), $this->createStub(EntityFactory::class), new BundlePrice($this->createStub(EntityFactory::class)), $this->noPromo(), new NullLogger());
    }

    private function settings(bool $enabled): Settings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static fn($name): ?int => $name === 'sviat_bundle_enabled' ? (int) $enabled : null);

        return $settings;
    }

    /** Таблицю кандидатів не читають. */
    private function noEntities(): EntityFactory
    {
        $entities = $this->createMock(EntityFactory::class);
        $entities->expects($this->never())->method('get');

        return $entities;
    }

    /** @param object[] $rows рядки таблиці кандидатів */
    private function candidates(array $rows): EntityFactory
    {
        $entity = $this->createStub(BundleCandidatesEntity::class);
        $entity->method('cols')->willReturnSelf();
        $entity->method('find')->willReturn($rows);
        $currencies = $this->createStub(CurrenciesEntity::class);
        $currencies->method('getMainCurrency')->willReturn((object) ['cents' => 2]);
        $entities = $this->createStub(EntityFactory::class);
        $entities->method('get')->willReturnCallback(static fn(string $class): object => $class === CurrenciesEntity::class ? $currencies : $entity);

        return $entities;
    }

    /** Promo запущено й стоїть вище за модуль. */
    private function promoRunning(): Modules
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([
            'Sviat/Promo' => ['is_active' => 1],
            'Sviat/BundleDeals' => ['is_active' => 1],
        ]);

        return $modules;
    }

    /** Promo не запущено: порядок модулів не заважає, подарунків Promo немає. */
    private function noPromo(): PromoCampaigns
    {
        $modules = $this->createStub(Modules::class);
        $modules->method('getRunningModules')->willReturn([]);
        $modules->method('isActiveModule')->willReturn(false);

        return new PromoCampaigns($modules);
    }

    /** @param Purchase[] $purchases */
    private function cart(array $purchases): Cart
    {
        $cart = new ReflectionClass(Cart::class)->newInstanceWithoutConstructor();
        $cart->purchases = $purchases;
        $cart->isEmpty = $purchases === [];

        return $cart;
    }

    private function purchase(int $productId, float $price, int $amount, int $stock = 5): Purchase
    {
        $purchase = new ReflectionClass(Purchase::class)->newInstanceWithoutConstructor();
        $purchase->product = (object) ['id' => $productId, 'visible' => 1, 'name' => 'product ' . $productId];
        $purchase->product_id = $productId;
        $purchase->product_name = 'product ' . $productId;
        $purchase->variant = (object) ['id' => $productId * 10, 'product_id' => $productId, 'stock' => $stock, 'price' => $price];
        $purchase->undiscounted_price = $price;
        $purchase->amount = $amount;

        return $purchase;
    }
}

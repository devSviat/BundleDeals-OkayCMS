<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\Request;
use Okay\Core\Settings;
use Okay\Modules\Sviat\BundleDeals\Extenders\FrontExtender;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class FrontExtenderTest extends TestCase
{
    private array $post = [];
    private ?array $session = null;

    protected function setUp(): void
    {
        $this->post = $_POST;
        $this->session = $_SESSION ?? null;
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_POST = $this->post;
        if ($this->session === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->session;
        }
    }

    public function testRemembersMainForAddedCandidate(): void
    {
        $_POST['sviat_bundle_main'] = '7';

        $this->extender()->acceptBundleAdd($this->cart([3 => 30]), 30, 1);

        $this->assertSame([3 => 7], $_SESSION['sviat_bundle_origin']);
    }

    public function testIgnoresInvalidMainId(): void
    {
        foreach (['', '0', '-7', '7.0', '1e1', ' 7', 'abc', '12345678901', ['7']] as $raw) {
            $_POST['sviat_bundle_main'] = $raw;
            $this->extender()->acceptBundleAdd($this->cart([3 => 30]), 30, 1);
        }
        unset($_POST['sviat_bundle_main']);
        $this->extender()->acceptBundleAdd($this->cart([3 => 30]), 30, 1);

        $this->assertArrayNotHasKey('sviat_bundle_origin', $_SESSION);
    }

    public function testIgnoresMainItselfVariantNotInCartAndDisabledModule(): void
    {
        $_POST['sviat_bundle_main'] = '3';
        $this->extender()->acceptBundleAdd($this->cart([3 => 30]), 30, 1);

        $_POST['sviat_bundle_main'] = '7';
        $this->extender()->acceptBundleAdd($this->cart([3 => 30]), 99, 1);
        $this->extender(enabled: false)->acceptBundleAdd($this->cart([3 => 30]), 30, 1);

        $this->assertArrayNotHasKey('sviat_bundle_origin', $_SESSION);
    }

    public function testKeepsAtMostFiftyNewestEntries(): void
    {
        $_POST['sviat_bundle_main'] = '7';
        for ($productId = 1; $productId <= 60; $productId++) {
            $this->extender()->acceptBundleAdd($this->cart([$productId => $productId * 10]), $productId * 10, 1);
        }

        $this->assertCount(BundleOrigins::MAX_ORIGINS, $_SESSION['sviat_bundle_origin']);
        $this->assertArrayNotHasKey(10, $_SESSION['sviat_bundle_origin']);
        $this->assertSame(7, $_SESSION['sviat_bundle_origin'][60]);
    }

    public function testCorruptedSessionValueIsReplaced(): void
    {
        $_SESSION['sviat_bundle_origin'] = 'garbage';
        $_POST['sviat_bundle_main'] = '7';

        $this->extender()->acceptBundleAdd($this->cart([3 => 30]), 30, 1);

        $this->assertSame([3 => 7], $_SESSION['sviat_bundle_origin']);
    }

    public function testAjaxResultReportsWhetherBundleVariantIsInCart(): void
    {
        $_POST['sviat_bundle_main'] = '7';
        $extender = $this->extender();
        $cart = $this->cart([3 => 30]);

        $this->assertTrue($extender->reportBundleAdd(['result' => 1], $cart, null, [], [], 'add_citem', 30)['sviat_bundle_in_cart']);
        $this->assertFalse($extender->reportBundleAdd(['result' => 1], $cart, null, [], [], 'add_citem', 40)['sviat_bundle_in_cart']);
        $this->assertArrayNotHasKey('sviat_bundle_in_cart', $extender->reportBundleAdd(['result' => 1], $cart, null, [], [], 'update_citem', 30));

        unset($_POST['sviat_bundle_main']);
        $this->assertArrayNotHasKey('sviat_bundle_in_cart', $extender->reportBundleAdd(['result' => 1], $cart, null, [], [], 'add_citem', 30));
    }

    /**
     * Магазин із передзамовленням: ядро кладе в кошик і розпроданий варіант. «Купити разом» обіцяє
     * ціну набору, якої такий товар не дасть, тож щойно доданий розпроданий варіант виймаємо назад.
     */
    public function testSoldOutBundleAddIsTakenBackOut(): void
    {
        $_POST['sviat_bundle_main'] = '7';

        $this->addedBy([], [3 => 30], [30 => ['stock' => 0]], deletes: 30);
        $this->assertArrayNotHasKey('sviat_bundle_origin', $_SESSION, 'вийнятий товар не позначаємо');
    }

    /** Магазин без передзамовлення: ядро не додає й не збільшує розпродану позицію, що вже була в кошику. */
    public function testSoldOutLineFromBeforeStaysWhenCoreDidNotGrowIt(): void
    {
        $_POST['sviat_bundle_main'] = '7';

        $this->addedBy([30 => 1], [3 => 30], [30 => ['stock' => 0, 'amount' => 1]], deletes: null);
    }

    /** max_order_amount = 1: наявна позиція впирається в ліміт і після додавання лишається з 1 штукою. */
    public function testSoldOutLineFromBeforeStaysAtOrderLimitOfOne(): void
    {
        $_POST['sviat_bundle_main'] = '7';

        $this->addedBy([30 => 1], [3 => 30], [30 => ['stock' => 0, 'amount' => 1]], deletes: null, amount: 1);
    }

    /** Підроблена кількість, рівна ліміту: кількість після додавання дорівнює запитаній, але позиція була. */
    public function testSoldOutLineFromBeforeStaysWithCraftedAmountAtLimit(): void
    {
        $_POST['sviat_bundle_main'] = '7';

        $this->addedBy([30 => 5], [3 => 30], [30 => ['stock' => 0, 'amount' => 5]], deletes: null, amount: 5);
    }

    public function testSoldOutVariantStaysWhenUnlimitedOrNotBundle(): void
    {
        $_POST['sviat_bundle_main'] = '7';
        $this->addedBy([], [3 => 30], [30 => ['stock' => 0, 'infinity' => 1]], deletes: null);

        unset($_POST['sviat_bundle_main']);
        $this->addedBy([], [3 => 30], [30 => ['stock' => 0]], deletes: null);
    }

    /** Без знімка кошика до додавання не знаємо, чия позиція: нічого не виймаємо. */
    public function testWithoutSnapshotNothingIsTakenOut(): void
    {
        $_POST['sviat_bundle_main'] = '7';

        $this->extender()->acceptBundleAdd($this->cart([3 => 30], [30 => ['stock' => 0]], $this->cartExpectingDelete(null)), 30, 1);
    }

    /** Розпродана позиція, що вже була в кошику, лишилась і отримала штуку передзамовлення: так і кажемо. */
    public function testAjaxResultReportsSoldOutLineThatStayed(): void
    {
        $_POST['sviat_bundle_main'] = '7';
        $cart = $this->cart([3 => 30], [30 => ['stock' => 0, 'amount' => 2]]);
        $cart->purchases[0]->price = 379.0;

        $result = $this->extender()->reportBundleAdd(['result' => 1], $cart, null, [], [], 'add_citem', 30);
        $this->assertTrue($result['sviat_bundle_in_cart']);
        $this->assertSame(379.0, $result['sviat_bundle_price']);
    }

    /**
     * Скільки штук справді додано: аналітика шле add_to_cart лише на приріст, блок попереджає про
     * розпродану позицію, що лишилась у кошику без ціни набору.
     */
    public function testAjaxResultReportsAddedUnitsAndSoldOutLine(): void
    {
        $_POST['sviat_bundle_main'] = '7';
        $_SESSION['shopping_cart'] = [30 => 1, 40 => 2];
        $origins = new BundleOrigins(new Request());
        $origins->snapshotCart();
        $extender = $this->extender(origins: $origins);

        $soldStayed = $extender->reportBundleAdd(['result' => 1], $this->cart([3 => 30], [30 => ['stock' => 0, 'amount' => 1]]), null, [], [], 'add_citem', 30);
        $this->assertSame(0, $soldStayed['sviat_bundle_added'], 'магазин без передзамовлення: ядро кількість не змінило');
        $this->assertTrue($soldStayed['sviat_bundle_sold_out']);

        $preorderGrew = $extender->reportBundleAdd(['result' => 1], $this->cart([3 => 30], [30 => ['stock' => 0, 'amount' => 2]]), null, [], [], 'add_citem', 30);
        $this->assertSame(1, $preorderGrew['sviat_bundle_added']);
        $this->assertTrue($preorderGrew['sviat_bundle_sold_out']);

        $live = $extender->reportBundleAdd(['result' => 1], $this->cart([4 => 40], [40 => ['amount' => 3]]), null, [], [], 'add_citem', 40);
        $this->assertSame(1, $live['sviat_bundle_added']);
        $this->assertFalse($live['sviat_bundle_sold_out']);

        $fresh = $extender->reportBundleAdd(['result' => 1], $this->cart([5 => 50], [50 => ['amount' => 1]]), null, [], [], 'add_citem', 50);
        $this->assertSame(1, $fresh['sviat_bundle_added']);

        $absent = $extender->reportBundleAdd(['result' => 1], $this->cart([5 => 50]), null, [], [], 'add_citem', 60);
        $this->assertSame(0, $absent['sviat_bundle_added']);
        $this->assertFalse($absent['sviat_bundle_sold_out']);
    }

    /** Аналітика бере ціну «Купити разом» з кошика, а не рахує її сама. */
    public function testAjaxResultReportsPriceTheCartGave(): void
    {
        $_POST['sviat_bundle_main'] = '7';
        $cart = $this->cart([3 => 30]);
        $cart->purchases[0]->price = 89.996;

        $this->assertSame(90.0, $this->extender()->reportBundleAdd(['result' => 1], $cart, null, [], [], 'add_citem', 30)['sviat_bundle_price']);
        $this->assertArrayNotHasKey('sviat_bundle_price', $this->extender()->reportBundleAdd(['result' => 1], $cart, null, [], [], 'add_citem', 40));
    }

    /**
     * JS бере стан «що вже в кошику» з відповіді сервера на будь-який запит кошика. Видалення
     * одного варіанта основного не означає, що основного в кошику немає.
     */
    public function testAjaxResultListsProductsInCartForEveryAction(): void
    {
        $extender = $this->extender();
        $afterRemove = $this->cart([3 => 31, 5 => 50]);

        foreach (['remove_citem', 'update_citem', 'add_citem', 'sviat_bundle_state', null] as $action) {
            $result = $extender->reportBundleAdd(['result' => 1], $afterRemove, null, [], [], $action, 30);
            $this->assertSame([3, 5], $result['sviat_bundle_cart_products'], (string) $action);
            $this->assertSame([31, 50], $result['sviat_bundle_cart_variants'], (string) $action);
        }

        $empty = $extender->reportBundleAdd(['result' => 0], $this->cart([]), null, [], [], 'remove_citem', 30);
        $this->assertSame([], $empty['sviat_bundle_cart_products']);
        $this->assertSame([], $empty['sviat_bundle_cart_variants']);

        $this->assertArrayNotHasKey(
            'sviat_bundle_cart_products',
            $this->extender(enabled: false)->reportBundleAdd(['result' => 1], $afterRemove, null, [], [], 'remove_citem', 30)
        );
    }

    /** Блок рахує «у кошику» за тим самим правилом, що й кошик: передзамовлення й подарунок не тримають ціни набору. */
    public function testAjaxResultListsOnlyLinesThatHoldTheBundlePrice(): void
    {
        $cart = $this->cart([3 => 31, 5 => 50, 6 => 60], [31 => ['stock' => 0], 60 => ['gift_product_id' => 9]]);

        $result = $this->extender()->reportBundleAdd(['result' => 1], $cart, null, [], [], 'update_citem', 30);
        $this->assertSame([5], $result['sviat_bundle_cart_products']);
        $this->assertSame([50], $result['sviat_bundle_cart_variants']);
    }

    private function cartExpectingDelete(?int $variantId): Cart
    {
        $cart = $this->getMockBuilder(Cart::class)->disableOriginalConstructor()->onlyMethods(['deleteItem'])->getMock();
        if ($variantId === null) {
            $cart->expects($this->never())->method('deleteItem');
        } else {
            $cart->expects($this->once())->method('deleteItem')->with($variantId);
        }

        return $cart;
    }

    /**
     * @param array<int, int> $sessionBefore variant id => кількість у сесійному кошику до додавання
     * @param array<int, int> $variants
     * @param array<int, array{stock?: int, infinity?: int, amount?: int}> $state
     */
    private function addedBy(array $sessionBefore, array $variants, array $state, ?int $deletes, int $amount = 1): void
    {
        $_SESSION['shopping_cart'] = $sessionBefore;
        $origins = new BundleOrigins(new Request());
        $origins->snapshotCart();
        $variantId = (int) array_values($variants)[0];

        $this->extender(origins: $origins)->acceptBundleAdd($this->cart($variants, $state, $this->cartExpectingDelete($deletes)), $variantId, $amount);
    }

    private function extender(bool $enabled = true, ?BundleOrigins $origins = null): FrontExtender
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static fn($name): ?int => $name === 'sviat_bundle_enabled' ? (int) $enabled : null);

        return new FrontExtender(new BundleSettings($settings), $origins ?? new BundleOrigins(new Request()));
    }

    /**
     * @param array<int, int> $variants product id => variant id
     * @param array<int, array{stock?: int, infinity?: int, amount?: int, gift_product_id?: int}> $state variant id => поля
     */
    private function cart(array $variants, array $state = [], ?Cart $cart = null): Cart
    {
        $cart ??= new ReflectionClass(Cart::class)->newInstanceWithoutConstructor();
        $cart->purchases = [];
        foreach ($variants as $productId => $variantId) {
            $purchase = new ReflectionClass(Purchase::class)->newInstanceWithoutConstructor();
            $purchase->product = (object) ['id' => $productId, 'visible' => 1];
            $purchase->product_id = $productId;
            $purchase->variant_id = $variantId;
            $purchase->amount = $state[$variantId]['amount'] ?? 1;
            $purchase->undiscounted_price = 100.0;
            $purchase->variant = (object) [
                'stock' => $state[$variantId]['stock'] ?? 5,
                'infinity' => $state[$variantId]['infinity'] ?? 0,
                'gift_product_id' => $state[$variantId]['gift_product_id'] ?? null,
            ];
            $cart->purchases[] = $purchase;
        }
        $cart->isEmpty = $variants === [];

        return $cart;
    }
}

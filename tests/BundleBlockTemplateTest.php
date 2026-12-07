<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\Classes\Purchase;
use Okay\Core\Design;
use Okay\Core\Money;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Plugins\BundleDealsBlockPlugin;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class BundleBlockTemplateTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/design/html/bundle_deals_block.tpl';

    public function testNamesAreEscaped(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('{$product->name}', $template);
        $this->assertSame(1, preg_match_all('/\{\$[^}]*->name\|escape\}/', '{$product->name|escape}'), 'контроль регулярного виразу');

        preg_match_all('/\{\$[^}]*->name\b[^}]*\}/', $template, $names);
        $this->assertNotEmpty($names[0]);
        foreach ($names[0] as $print) {
            $this->assertStringContainsString('|escape', $print, $print);
        }
    }

    /**
     * Вітрина без autoescape: кожен вивід змінної або екранований, або число/ціна/адреса,
     * яку будує ядро. Нове поле без |escape тест помітить.
     */
    public function testEveryPrintIsEscapedOrSafe(): void
    {
        preg_match_all('/\{\$[^}]+\}/', $this->template(), $prints);

        $unsafe = array_filter(
            $prints[0],
            static fn(string $print): bool => !preg_match('/\|(escape|convert|resize)\b/', $print)
                && !preg_match('/->id\}$|@iteration\}$/', $print)
        );

        $this->assertSame([], array_values($unsafe));
    }

    public function testPluginWithoutOffersReturnsEmptyString(): void
    {
        $plugin = $this->plugin(['offers' => []]);

        $this->assertSame('', $plugin->run(['product' => $this->product(stock: 5)]));
    }

    public function testPluginSkipsProductWithoutVariantOrStock(): void
    {
        $plugin = $this->plugin(null);

        $this->assertSame('', $plugin->run([]));
        $this->assertSame('', $plugin->run(['product' => (object) ['id' => 1]]));
        $this->assertSame('', $plugin->run(['product' => $this->product(stock: 0)]));
    }

    /** Артикул часто головне, за чим шукають товар: окремий рядок, щоб обрізана назва його не ховала. */
    public function testPartNumberHasOwnLine(): void
    {
        $template = $this->template();

        $this->assertSame(2, substr_count($template, 'class="sviat_bundle__sku"'));
        $this->assertStringContainsString('{$lang->product_sku|escape}', $template);
        $this->assertStringContainsString('{$offer->variant->sku|escape}', $template);
    }

    /** У колонці купівлі блок із чотирма товарами робив її на ~600 px вищою за фото. */
    public function testBlockIsOwnSectionBeforeProductTabs(): void
    {
        $module = json_decode((string) file_get_contents(dirname(self::TEMPLATE, 3) . '/Init/module.json'), true, flags: JSON_THROW_ON_ERROR);
        $change = $module['modifications']['front'][0]['changes'][0];

        $this->assertSame('product.tpl', $module['modifications']['front'][0]['file']);
        $this->assertSame('fn_products_tab', $change['find']);
        $this->assertSame('{bundle_deals_block product=$product}', $change['appendBefore']);
        $this->assertArrayNotHasKey('closestFind', $change);
        $this->assertStringStartsWith('<div class="block sviat_bundle_section">', ltrim(preg_replace('/^\{\*.*?\*\}/s', '', $this->template())));
        $this->assertStringNotContainsString('details_boxed__item', $this->template());
    }

    /** Економія в гривнях замість відсотка: «−10 %» від 33 ₴ виглядає більшим, ніж є. */
    public function testSavingInMoneyInsteadOfPercent(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('bundle_percent|escape}&nbsp;%', $template);
        $this->assertStringContainsString('fn_sviat_bundle_saving', $template);
        $this->assertStringContainsString('{$lang->sviat_bundle__saving|escape}', $template);
    }

    /** Економію рахує ShownPrice від уже округлених сум, а не |convert від сирої різниці. */
    public function testSavingIsDifferenceOfShownTotals(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('$sviat_bundle_total)|convert', $template);
        $this->assertStringContainsString('{$sviat_bundle_saving|escape}', $template);

        $admin = (string) file_get_contents(__DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/Backend/design/html/bundle_deals.tpl');
        $this->assertStringNotContainsString('$offer->bundle_price)|convert', $admin);
        $this->assertStringContainsString('{$offer->saving_shown|escape}', $admin);
    }

    /** Сира різниця є, а показані ціни однакові: ні «Економія 0 ₴», ні закресленої ціни, рівної новій. */
    public function testZeroShownSavingIsHidden(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('{if $sviat_bundle_total >= $sviat_bundle_total_before} hidden-xs-up{/if}', $template);
        $this->assertSame(2, substr_count($template, '{if !$sviat_bundle_show_saving} hidden-xs-up{/if}'));
        $this->assertStringNotContainsString('{if $offer->bundle_price < $offer->variant->price}', $template);
        $this->assertStringContainsString('{if $offer->bundle_saving_shown}', $template);

        $admin = (string) file_get_contents(__DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/Backend/design/html/bundle_deals.tpl');
        $this->assertStringContainsString('{if $offer->saving_shown !== null}', $admin, 'перевірка в адмінці: «—» замість «−0 ₴»');
    }

    /** Товар, уже доданий у кошик, відмічений одразу, і сума на сторінці збігається з тим, що буде в кошику. */
    public function testInitialSelectionIsFirstOfferPlusOffersAlreadyInCart(): void
    {
        $offer = static fn(int $id, float $price, float $bundlePrice): \stdClass => (object) [
            'id' => $id,
            'variant' => (object) ['id' => $id * 10, 'price' => $price],
            'bundle_price' => $bundlePrice,
            'bundle_main_variant_ids' => null,
        ];
        $offers = [$offer(2, 100.0, 90.0), $offer(3, 50.0, 45.0), $offer(4, 30.0, 27.0)];

        $selection = BundleDealsBlockPlugin::initialSelection($this->product(stock: 5), $offers, [4 => true], 3);

        $this->assertSame([2 => true, 4 => true], $selection['checked']);
        $this->assertSame(617.0, $selection['total']);
        $this->assertSame(630.0, $selection['before']);

        $none = BundleDealsBlockPlugin::initialSelection($this->product(stock: 5), $offers, [], 3);
        $this->assertSame([2 => true], $none['checked']);
        $this->assertSame(590.0, $none['total']);
    }

    /**
     * «Лише дешевші» з кількома варіантами основного: відмічена й показана без JS лише пропозиція, яку
     * тримає відкритий варіант (10), і не більше ліміту показу. Інакше сума на сторінці була б зі
     * знижкою, якої кошик із цим варіантом не дасть.
     */
    public function testInitialSelectionOnlyFromOffersTheOpenedVariantHolds(): void
    {
        $offer = static fn(int $id, ?string $variants): \stdClass => (object) [
            'id' => $id,
            'variant' => (object) ['id' => $id * 10, 'price' => 100.0],
            'bundle_price' => 90.0,
            'bundle_main_variant_ids' => $variants,
        ];
        $offers = [$offer(2, '99'), $offer(3, '10,99'), $offer(4, '10'), $offer(5, '10')];

        $selection = BundleDealsBlockPlugin::initialSelection($this->product(stock: 5), $offers, [2 => true, 5 => true], 2);

        $this->assertSame([3 => true], $selection['checked']);
        $this->assertSame([3 => true, 4 => true], $selection['shown']);
        $this->assertSame(590.0, $selection['total']);
    }

    /**
     * «У кошику» — лише позиції, що тримають ціну набору, як їх рахує кошик: розпроданий варіант
     * передзамовлення, подарунок і безкоштовна одиниця 3=2 основний не покривають. Інакше блок пише
     * «У кошику», не додає основний, а кошик знижки не дає.
     */
    public function testOnlyLiveLinesCountAsInCart(): void
    {
        $line = static function (int $productId, int $variantId, int $stock, ?int $giftFor = null): Purchase {
            $purchase = new ReflectionClass(Purchase::class)->newInstanceWithoutConstructor();
            $purchase->product = (object) ['id' => $productId, 'visible' => 1];
            $purchase->product_id = $productId;
            $purchase->variant_id = $variantId;
            $purchase->variant = (object) ['id' => $variantId, 'stock' => $stock, 'infinity' => 0, 'gift_product_id' => $giftFor];
            $purchase->undiscounted_price = 100.0;
            $purchase->amount = 1;

            return $purchase;
        };
        $preorderMain = $line(1, 12, 0);
        $giftOffer = $line(2, 20, 5, giftFor: 7);
        $liveOffer = $line(3, 30, 5);
        $cart = (object) ['purchases' => [$preorderMain, $giftOffer, $liveOffer]];

        $this->assertSame([3 => true], BundleDealsBlockPlugin::cartProductIds($cart));
        $this->assertSame([], BundleDealsBlockPlugin::mainVariantsInCart($this->product(stock: 5), $cart));

        $cart->purchases[] = $line(1, 10, 5);
        $this->assertSame([10], BundleDealsBlockPlugin::mainVariantsInCart($this->product(stock: 5), $cart));
    }

    private function template(): string
    {
        $this->assertFileExists(self::TEMPLATE);

        return (string) file_get_contents(self::TEMPLATE);
    }

    private function product(int $stock): object
    {
        $variant = (object) ['id' => 10, 'product_id' => 1, 'price' => 500.0, 'stock' => $stock];

        return (object) ['id' => 1, 'name' => 'main', 'variant' => $variant, 'variants' => [10 => $variant]];
    }

    /** @param ?array{offers: object[]} $result null — хелпер не має викликатися */
    private function plugin(?array $result): BundleDealsBlockPlugin
    {
        $helper = new class ($this, $result) extends BundleOffersHelper {
            public function __construct(private readonly TestCase $test, private readonly ?array $result)
            {
            }

            public function forProduct(object $product, bool $ignoreDisabled = false): array
            {
                if ($this->result === null) {
                    $this->test::fail('forProduct не мав викликатися');
                }

                return $this->result;
            }
        };

        $design = new ReflectionClass(Design::class)->newInstanceWithoutConstructor();

        $shownPrice = new ShownPrice(new ReflectionClass(Money::class)->newInstanceWithoutConstructor());

        return new BundleDealsBlockPlugin($design, $helper, $shownPrice);
    }
}

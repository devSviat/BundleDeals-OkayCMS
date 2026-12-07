<?php

namespace Okay\Modules\Sviat\BundleDeals\Plugins;

use Okay\Core\Classes\Purchase;
use Okay\Core\Design;
use Okay\Core\SmartyPlugins\Func;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;

/**
 * {bundle_deals_block product=$product} — блок «Разом дешевше» на сторінці товару.
 * Без пропозицій або коли основного товару немає в наявності повертає порожній рядок.
 */
class BundleDealsBlockPlugin extends Func
{
    protected $tag = 'bundle_deals_block';

    public function __construct(
        private readonly Design $design,
        private readonly BundleOffersHelper $offersHelper,
        private readonly ShownPrice $shownPrice,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @param object|null $smarty Smarty\Template; тип не вказуємо — див. docs/smarty-plugins.md
     */
    public function run($params, $smarty = null): string
    {
        $product = $params['product'] ?? null;
        // Пропозиції пораховані від $product->variant, а це перший варіант у наявності:
        // якщо він розпроданий, розпродані всі, і пари не буде.
        if (!is_object($product) || empty($product->id) || empty($product->variant->id) || (int) ($product->variant->stock ?? 0) < 1) {
            return '';
        }

        $bundle = $this->offersHelper->forProduct($product);
        if ($bundle['offers'] === []) {
            return '';
        }

        $cart = $this->design->getVar('cart');
        $cartIds = self::cartProductIds($cart);
        $showLimit = $this->offersHelper->showLimit();
        $selection = self::initialSelection($product, $bundle['offers'], $cartIds, $showLimit);
        $hasDiscount = false;
        $compatibleOnly = true;
        foreach ($bundle['offers'] as $offer) {
            $compatibleOnly = $compatibleOnly && empty($offer->bundle_universal);
            $offer->bundle_off = !isset($selection['shown'][(int) $offer->id]);
            $hasDiscount = $hasDiscount || (float) $offer->bundle_price < (float) $offer->variant->price;
            $offer->bundle_saving_shown = $this->shownPrice->differs((float) $offer->variant->price, (float) $offer->bundle_price);
        }

        return $this->fetch([
            'sviat_bundle_product' => $product,
            'sviat_bundle_offers' => $bundle['offers'],
            'sviat_bundle_has_discount' => $hasDiscount,
            'sviat_bundle_compatible_only' => $compatibleOnly,
            'sviat_bundle_checked' => $selection['checked'],
            'sviat_bundle_total' => $selection['total'],
            'sviat_bundle_total_before' => $selection['before'],
            'sviat_bundle_saving' => $this->shownPrice->difference($selection['before'], $selection['total']),
            'sviat_bundle_show_saving' => $this->shownPrice->differs($selection['before'], $selection['total']),
            'sviat_bundle_cart_ids' => $cartIds,
            'sviat_bundle_cart_main_variants' => implode(',', self::mainVariantsInCart($product, $cart)),
            'sviat_bundle_main_variants' => self::mainVariantsJson($product),
            'sviat_bundle_show_limit' => $showLimit,
        ]);
    }

    /**
     * Показані на старті пропозиції — ті, що блок показує з відкритим варіантом основного
     * (BundleOffersHelper::shownFor), — і відмічені з них: перша й ті, що вже в кошику. Без JS
     * покупець бачить ту саму суму, яку JS порахує з галочок.
     *
     * @param object[] $offers
     * @param array<int, true> $cartProductIds
     * @return array{checked: array<int, true>, shown: array<int, true>, total: float, before: float}
     */
    public static function initialSelection(object $product, array $offers, array $cartProductIds, int $showLimit): array
    {
        $offers = BundleOffersHelper::shownFor($offers, (int) $product->variant->id, $showLimit);
        $checked = $shown = [];
        $total = $before = (float) $product->variant->price;
        foreach ($offers as $index => $offer) {
            $shown[(int) $offer->id] = true;
            if ($index !== array_key_first($offers) && !isset($cartProductIds[(int) $offer->id])) {
                continue;
            }
            $checked[(int) $offer->id] = true;
            $total += (float) $offer->bundle_price;
            $before += (float) $offer->variant->price;
        }

        return ['checked' => $checked, 'shown' => $shown, 'total' => $total, 'before' => $before];
    }

    /** @param array<string, mixed> $vars */
    private function fetch(array $vars): string
    {
        $previous = [];
        foreach ($vars as $name => $value) {
            $previous[$name] = $this->design->getVar($name);
            $this->design->assign($name, $value);
        }

        try {
            return $this->design->fetch('bundle_deals_block.tpl');
        } finally {
            foreach ($previous as $name => $value) {
                $this->design->assign($name, $value);
            }
        }
    }

    /**
     * Товари в кошику сторінки, який MainHelper поклав у шаблон. HTML сторінки товару не кешується,
     * тож стан свіжий на момент показу; далі його оновлює JS з відповідей кошика. Лише позиції, що
     * тримають ціну набору ({@see CartBundleDiscounts::isLive}): розпроданий варіант передзамовлення
     * чи подарунок Promo пари не дають, і блок має додати свій варіант.
     *
     * @return array<int, true>
     */
    public static function cartProductIds(?object $cart): array
    {
        $ids = [];
        foreach (self::liveLines($cart) as $purchase) {
            $ids[(int) $purchase->product_id] = true;
        }

        return $ids;
    }

    /**
     * Живі варіанти основного в кошику. «Лише дешевші» кошик міряє найдорожчим із них, тож JS додає
     * обраний варіант, коли жоден із цих не тримає ціни набору (data-main-variants пропозиції).
     *
     * @return int[]
     */
    public static function mainVariantsInCart(object $product, ?object $cart): array
    {
        $ids = [];
        foreach (self::liveLines($cart) as $purchase) {
            if ((int) $purchase->product_id === (int) $product->id) {
                $ids[(int) $purchase->variant_id] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return list<Purchase> */
    private static function liveLines(?object $cart): array
    {
        return array_values(array_filter(
            (array) ($cart->purchases ?? []),
            static fn($purchase): bool => $purchase instanceof Purchase && CartBundleDiscounts::isLive($purchase)
        ));
    }

    /**
     * Варіанти основного для JS: ціна в основній валюті й наявність. Ціни в опціях
     * select теми вже відформатовані, рахувати з них суму не можна.
     */
    private static function mainVariantsJson(object $product): string
    {
        $variants = [];
        foreach ((array) ($product->variants ?? [$product->variant]) as $variant) {
            $variants[(int) $variant->id] = [
                'price' => (float) $variant->price,
                'inStock' => (int) ($variant->stock ?? 0) > 0,
            ];
        }

        return (string) json_encode($variants, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
    }
}

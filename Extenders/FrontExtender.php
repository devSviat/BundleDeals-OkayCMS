<?php

namespace Okay\Modules\Sviat\BundleDeals\Extenders;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;

/**
 * Позначки кнопки «Купити разом» у звичайному кошиковому запиті ядра. Знижки вони не дають:
 * знижку рахує CartBundleDiscounts лише з вмісту кошика й таблиці кандидатів.
 */
class FrontExtender implements ExtensionInterface
{
    /** Поле відповіді кошика з ціною «Купити разом»; analytics.js читає те саме ім'я. */
    public const string PRICE_KEY = 'sviat_bundle_price';

    public function __construct(
        private readonly BundleSettings $settings,
        private readonly BundleOrigins $origins,
    ) {
    }

    /**
     * Queue на Cart::addItem для «Купити разом». Розпроданий варіант, який ядро щойно поклало як
     * передзамовлення, виймає назад: ціни набору він не дасть, а покупець передзамовлення не просив.
     * Інакше запам'ятовує, з блоку якого основного товару додано позицію, щоб позначити її в
     * замовленні. Дані з браузера, тому лише для звіту, не для грошей.
     */
    public function acceptBundleAdd($cart, $variantId, $amount = 1): void
    {
        $mainId = $this->origins->postedMainId();
        if ($mainId === null || !$cart instanceof Cart || !$this->settings->enabled()) {
            return;
        }

        $purchase = self::purchaseOfVariant($cart, (int) $variantId);
        if ($purchase === null) {
            return;
        }
        if (!CartBundleDiscounts::inStock($purchase)) {
            // Позицію, що була в кошику до кліку, не чіпаємо: її клав сам покупець.
            if ($this->origins->lineCreatedNow((int) $variantId)) {
                $cart->deleteItem((int) $variantId);
            }
            return;
        }
        if ((int) $purchase->product_id !== $mainId) {
            $this->origins->remember((int) $purchase->product_id, $mainId);
        }
    }

    /**
     * Chain на CartHelper::getAjaxCartResult. sviat_bundle_in_cart — для «Купити разом»: чи є варіант
     * у кошику після дії. false — розпроданий: ядро не додало його або acceptBundleAdd вийняв.
     * sviat_bundle_added — на скільки штук кількість справді зросла (ядро може не змінити наявну
     * позицію); sviat_bundle_sold_out — позиція в кошику, але розпродана, тож ціни набору не дасть.
     * sviat_bundle_price — ціна доданої позиції після знижок, яку справді дав кошик, у середньому на
     * одиницю: коли знижка набору покриває лише частину штук, це не ціна набору. Кошик міг знижки й
     * не дати (акція Promo, основний прибрано). Її бере аналітика.
     * sviat_bundle_cart_products і sviat_bundle_cart_variants — товари й варіанти кошика після
     * будь-якої дії, лише позиції, що тримають ціну набору ({@see CartBundleDiscounts::isLive}): блок
     * показує «у кошику» й не додає основний удруге, коли в кошику вже є такий варіант. Рахувати це в браузері з variant_id запиту не можна: видалення одного
     * варіанта основного лишає в кошику інший.
     *
     * @param mixed $result масив відповіді ядра; інше розширення в ланцюжку могло його замінити
     * @return mixed
     */
    public function reportBundleAdd($result, $cart = null, $currency = null, $paymentMethods = null, $deliveries = null, $action = null, $variantId = null)
    {
        if (!is_array($result) || !$cart instanceof Cart || !$this->settings->enabled()) {
            return $result;
        }

        if ($action === 'add_citem' && $this->origins->postedMainId() !== null) {
            $purchase = self::purchaseOfVariant($cart, (int) $variantId);
            $result['sviat_bundle_in_cart'] = $purchase !== null;
            $result['sviat_bundle_sold_out'] = $purchase !== null && !CartBundleDiscounts::inStock($purchase);
            $before = $this->origins->amountBefore((int) $variantId);
            if ($before !== null) {
                $result['sviat_bundle_added'] = max(0, ($purchase !== null ? (int) $purchase->amount : 0) - $before);
            }
            if ($purchase !== null) {
                $result[self::PRICE_KEY] = round((float) $purchase->price, 2);
            }
        }
        $result['sviat_bundle_cart_products'] = self::cartIds($cart, 'product_id');
        $result['sviat_bundle_cart_variants'] = self::cartIds($cart, 'variant_id');

        return $result;
    }

    /** @return int[] */
    private static function cartIds(Cart $cart, string $field): array
    {
        $ids = [];
        foreach ((array) $cart->purchases as $purchase) {
            if (CartBundleDiscounts::isLive($purchase)) {
                $ids[(int) $purchase->$field] = true;
            }
        }

        return array_keys($ids);
    }

    private static function purchaseOfVariant(Cart $cart, int $variantId): ?Purchase
    {
        foreach ((array) $cart->purchases as $purchase) {
            if ((int) $purchase->variant_id === $variantId) {
                return $purchase;
            }
        }

        return null;
    }
}

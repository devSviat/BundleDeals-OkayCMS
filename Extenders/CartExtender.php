<?php

namespace Okay\Modules\Sviat\BundleDeals\Extenders;

use Okay\Core\Cart;
use Okay\Core\Classes\Discount;
use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use Okay\Modules\Sviat\BundleDeals\Services\CartBundleDiscounts;
use Okay\Modules\Sviat\BundleDeals\Services\OrderLinesRecorder;
use Psr\Log\LoggerInterface;

class CartExtender implements ExtensionInterface
{
    public function __construct(
        private readonly CartBundleDiscounts $bundleDiscounts,
        private readonly OrderLinesRecorder $orderLines,
        private readonly BundleOrigins $origins,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Chain на Cart::attachDiscounts: кладе знижку набору в availableDiscounts позицій-кандидатів.
     * Товари з акцією Promo знімає контракт CartRewards (CartBundleDiscounts::forCart), тож порядок
     * розширень Promo і модуля неважливий.
     */
    public function attachBundleDiscounts(Cart $cart): Cart
    {
        // Кошик перераховується на тих самих Purchase: знижку, дану минулого разу, треба зняти,
        // інакше вона пережила б видалення основного товару.
        foreach ($cart->purchases as $purchase) {
            unset($purchase->availableDiscounts[CartBundleDiscounts::SIGN]);
        }

        $discounts = $this->bundleDiscounts->perPurchase($cart);
        if ($discounts === []) {
            return $cart;
        }

        $mainNames = [];
        foreach ($cart->purchases as $purchase) {
            $mainNames[(int) $purchase->product_id] ??= (string) $purchase->product_name;
        }

        foreach ($discounts as $key => $bundle) {
            $discount = new Discount();
            $discount->sign = CartBundleDiscounts::SIGN;
            $discount->type = 'absolute';
            $discount->value = $bundle['value'];
            // Кошик, замовлення й листи (і клієнту, і адміну) друкують назву знижки без |escape,
            // сторінки адмінки — з ним: прибираємо дужки розмітки, а не кодуємо, щоб не екранувати двічі.
            $discount->langParts['main'] = str_replace(['<', '>'], '', $mainNames[$bundle['mainId']] ?? '');
            $cart->purchases[$key]->availableDiscounts[CartBundleDiscounts::SIGN] = $discount;
        }

        return $cart;
    }

    /**
     * Chain на CartHelper::cartToOrder: позначає для звіту позиції зі знижкою набору й додані
     * кнопкою блоку. Збій запису лише логується: замовлення вже створене, оформлення не зриваємо.
     *
     * @param mixed $cart кошик, який повернув cartToOrder
     * @param mixed $sourceCart кошик, переданий у cartToOrder
     * @param mixed $orderId
     * @return mixed
     */
    public function recordOrderLines($cart, $sourceCart = null, $orderId = null)
    {
        if (!$cart instanceof Cart || (int) $orderId <= 0) {
            return $cart;
        }

        try {
            $this->orderLines->record($cart, (int) $orderId);
        } catch (\Throwable $e) {
            $this->logger->error('Sviat/BundleDeals: order lines not recorded', [
                'order_id' => (int) $orderId,
                'exception' => $e::class . ': ' . $e->getMessage(),
            ]);
        }

        $this->origins->forget($cart->purchases);

        return $cart;
    }

    /**
     * Chain на DiscountsHelper::getPurchaseSets: набір «лише знижка набору» в кінець, після
     * набору Promo, якщо адміністратор не вписав знак сам.
     *
     * @param mixed $sets
     * @return array<int, object>|mixed
     */
    public function appendBundleSet($sets)
    {
        if (!is_array($sets)) {
            $sets = [];
        }
        foreach ($sets as $row) {
            if (is_object($row) && isset($row->set) && str_contains((string) $row->set, '$' . CartBundleDiscounts::SIGN)) {
                return $sets;
            }
        }

        $sets[] = (object) ['set' => '$' . CartBundleDiscounts::SIGN, 'partial' => false];

        return $sets;
    }
}

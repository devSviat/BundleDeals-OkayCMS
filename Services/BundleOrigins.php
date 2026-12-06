<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\EntityFactory;
use Okay\Core\Request;
use Okay\Entities\UserCartItemsEntity;

/**
 * Позначки кнопки «Купити разом»: з блоку якого основного товару додано позицію. Їх пише браузер,
 * тож вони йдуть лише у звіт і лише після підтвердження таблицею кандидатів, а не в гроші.
 */
final class BundleOrigins
{
    public const string SESSION_KEY = 'sviat_bundle_origin';
    public const string POST_KEY = 'sviat_bundle_main';
    public const int MAX_ORIGINS = 50;

    /** @var array<int, int>|null варіант => кількість у кошику до дії ядра; null — знімка не було */
    private ?array $cartBefore = null;

    public function __construct(
        private readonly Request $request,
        private readonly ?EntityFactory $entityFactory = null,
    ) {
    }

    /**
     * Запам'ятовує кошик до того, як ядро виконає дію: лише за станом після додавання не відрізнити
     * позицію, яку створив цей запит, від тієї, що вже була. Викликається на старті модулів, а ядро
     * зливає кошик пізніше: гостю додає куку (Cart::init), покупцю з кабінетом бере лише
     * user_cart_items (UserHelper::mergeCart(true) скидає сесію). Тому тут той самий стан, без зміни сесії.
     */
    public function snapshotCart(): void
    {
        if ($this->postedMainId() === null) {
            return;
        }
        $cart = Cart::sanitizeItems(is_array($_SESSION['shopping_cart'] ?? null) ? $_SESSION['shopping_cart'] : []);

        if (empty($_SESSION['user_id'])) {
            $cookie = is_string($_COOKIE['shopping_cart'] ?? null) ? json_decode($_COOKIE['shopping_cart'], true) : null;
            foreach (Cart::sanitizeItems(is_array($cookie) ? $cookie : []) as $variantId => $amount) {
                $cart[$variantId] = max($amount, $cart[$variantId] ?? 0);
            }
        } elseif ($this->entityFactory !== null) {
            $cart = [];
            $items = $this->entityFactory->get(UserCartItemsEntity::class)->find(['user_id' => (int) $_SESSION['user_id']]);
            foreach ((array) $items as $item) {
                $cart[(int) $item->variant_id] = (int) $item->amount;
            }
        }

        $this->cartBefore = $cart;
    }

    /** Позицію варіанта створив цей запит: до нього в кошику її не було. Без знімка — false. */
    public function lineCreatedNow(int $variantId): bool
    {
        return $this->cartBefore !== null && !isset($this->cartBefore[$variantId]);
    }

    /** Кількість варіанта в кошику до дії; null — знімка не було. */
    public function amountBefore(int $variantId): ?int
    {
        return $this->cartBefore === null ? null : ($this->cartBefore[$variantId] ?? 0);
    }

    /** id основного товару з запиту кошика, надісланого кнопкою «Купити разом». */
    public function postedMainId(): ?int
    {
        $raw = $this->request->post(self::POST_KEY);
        if (!is_string($raw) || strlen($raw) > 10 || !ctype_digit($raw) || (int) $raw <= 0) {
            return null;
        }

        return (int) $raw;
    }

    public function remember(int $productId, int $mainId): void
    {
        $origins = is_array($_SESSION[self::SESSION_KEY] ?? null) ? $_SESSION[self::SESSION_KEY] : [];
        // Сесія не має рости без меж від підроблених запитів: лишаємо найновіші.
        unset($origins[$productId]);
        $origins[$productId] = $mainId;
        $_SESSION[self::SESSION_KEY] = array_slice($origins, -self::MAX_ORIGINS, null, true);
    }

    /**
     * Позначки, у яких і товар, і його основний є серед $purchases. Пару ще треба звірити з
     * таблицею кандидатів.
     *
     * @param Purchase[] $purchases
     * @return array<int, int> товар → основний
     */
    public function claimed(array $purchases): array
    {
        $origins = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($origins) || $origins === []) {
            return [];
        }

        $inOrder = [];
        foreach ($purchases as $purchase) {
            $inOrder[(int) $purchase->product_id] = true;
        }

        $claimed = [];
        foreach ($origins as $productId => $mainId) {
            $productId = (int) $productId;
            $mainId = is_int($mainId) || is_string($mainId) ? (int) $mainId : 0;
            if ($productId !== $mainId && isset($inOrder[$productId], $inOrder[$mainId])) {
                $claimed[$productId] = $mainId;
            }
        }

        return $claimed;
    }

    /**
     * Лише товари цього замовлення: «Купити в один клік» оформлює один товар, а позначки решти
     * кошика мають дожити до його оформлення.
     *
     * @param Purchase[] $purchases
     */
    public function forget(array $purchases): void
    {
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            return;
        }
        foreach ($purchases as $purchase) {
            unset($_SESSION[self::SESSION_KEY][(int) $purchase->product_id]);
        }
        if ($_SESSION[self::SESSION_KEY] === []) {
            unset($_SESSION[self::SESSION_KEY]);
        }
    }
}

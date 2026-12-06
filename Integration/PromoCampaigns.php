<?php

namespace Okay\Modules\Sviat\BundleDeals\Integration;

use Closure;
use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\Modules\Modules;
use Okay\Core\ServiceLocator;
use Okay\Modules\Sviat\Promo\Init\Init as PromoInit;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;

/**
 * Усе, що BundleDeals знає про модуль Sviat/Promo: його розширення кошика, знак знижки, поля
 * подарунка й ціни, які він додає до товарів. Акції визначає сам Promo через контракт
 * {@see CartRewards}. Без Promo, коли він вимкнений чи прибраний з диска, жоден товар не вважається
 * акційним; Promo без контракту (до 2.3.0) вимикає знижки набору цілком.
 */
final class PromoCampaigns
{
    /** Найстарша ревізія CartRewards, з якою знижка набору не лягає під акцію Promo. */
    private const int CONTRACT_REVISION = 2;
    private const string MODULE = 'Sviat/Promo';

    /** @var Closure(): ?CartRewards */
    private readonly Closure $rewards;

    private ?bool $available = null;

    private ?bool $running = null;

    /** @param ?Closure(): ?CartRewards $rewards контракт Promo; null — сервісів Promo в контейнері немає */
    public function __construct(
        private readonly Modules $modules,
        ?Closure $rewards = null,
    ) {
        $this->rewards = $rewards ?? static function (): ?CartRewards {
            $locator = ServiceLocator::getInstance();

            return $locator->hasService(CartRewards::class) ? $locator->getService(CartRewards::class) : null;
        };
    }

    /**
     * Чи може кошик дати знижку набору поруч із Promo: Promo не запущено або він має повний контракт
     * CartRewards (2.3.0+), без якого набір не знає, де акція. Порядок модулів неважливий: акції
     * визначає контракт, а не позначки, які Promo ставить у позиції. Одне правило і для кошика, і для
     * блоку на вітрині: блок не обіцяє ціни, якої не дасть кошик.
     */
    public function promoHasCartContract(): bool
    {
        return !$this->isPromoRunning() || self::contractComplete(CartRewards::class);
    }

    /**
     * Контракт не старший за {@see CONTRACT_REVISION}. Наявних методів замало: проміжні збірки Promo
     * мали CartRewards без productIdsDiscounted або з ним, але зі старими правилами, за яких знижка
     * набору могла лягти під акцію.
     */
    public static function contractComplete(string $rewardsClass): bool
    {
        $revision = $rewardsClass . '::REVISION';

        return class_exists($rewardsClass) && defined($revision) && constant($revision) >= self::CONTRACT_REVISION;
    }

    /**
     * Товари кошика, за які Promo дає подарунок чи безкоштовну одиницю 3=2: знижка набору на них не
     * діє. Вирішує Promo ({@see CartRewards::productIdsRewarded}) з бази, на кожному перерахунку.
     * Області дії не кешуємо між запитами: зв'язки товару з категоріями й значеннями властивостей
     * пишуться й без скидання кешу, і застарілий кеш дав би обидві знижки разом. Promo без
     * цього контракту (до 2.3.0) — знижки набору немає на жодному товарі кошика.
     *
     * @return array<int, true>
     */
    public function productIdsRewardedInCart(Cart $cart): array
    {
        if (!self::contractComplete(CartRewards::class) && $this->isPromoRunning()) {
            $all = [];
            foreach ($cart->purchases as $purchase) {
                $all[(int) $purchase->product_id] = true;
            }

            return $all;
        }
        if (!$this->available()) {
            $rewarded = [];
            foreach ($cart->purchases as $purchase) {
                if (self::isGiftLine($purchase)) {
                    $rewarded[(int) $purchase->variant->gift_product_id] = true;
                }
            }

            return $rewarded;
        }

        return $this->rewards()->productIdsRewarded($cart);
    }

    /**
     * Товари кошика з відсотковою, фіксованою чи кількісною акцією Promo на позиції в будь-якому
     * проході кошика ({@see CartRewards::productIdsDiscounted}). Знижка набору на них не діє: інакше
     * резервний крок Promo наклав би акцію поверх неї. Це єдиний захист, тож він не залежить ні від
     * порядку модулів, ні від порядку наборів. Promo не запущено — таких товарів немає.
     *
     * @return array<int, true>
     */
    public function productIdsDiscountedInCart(Cart $cart): array
    {
        return $this->available() ? $this->rewards()->productIdsDiscounted($cart) : [];
    }

    /**
     * Товари з ProductsHelper::getList, на які діє акція Promo: ціна вже знижена або акція спрацює
     * в кошику. Набір і Promo не сумуються, тож такий товар пропозицією не показуємо.
     *
     * @param array<int, object> $products id → товар
     * @return array<int, true>
     */
    public function inPromo(array $products): array
    {
        $inPromo = [];
        $rest = [];
        foreach ($products as $id => $product) {
            if (!empty($product->variant) && self::inPricePromo($product)) {
                $inPromo[(int) $id] = true;
            } else {
                $rest[$id] = $product;
            }
        }

        return $inPromo + $this->productIdsInCampaigns($rest);
    }

    /**
     * Товари, на які діє хоч одна активна акція будь-якого типу: кількісна, подарунок чи 3=2
     * теж змінюють ціну в кошику, а не лише відсоткова чи фіксована.
     *
     * @param object[] $products товари з ProductsHelper::getList
     * @return array<int, true> id товарів в акції
     */
    public function productIdsInCampaigns(array $products): array
    {
        if ($products === [] || !$this->available()) {
            return [];
        }

        return $this->rewards()->productIdsInCampaigns($products);
    }

    /** Позиція-подарунок Promo: не покупка, а нагорода за інший товар. */
    public static function isGiftLine(Purchase $purchase): bool
    {
        return !empty($purchase->variant->gift_product_id);
    }

    /** Ціна варіанта до акції Promo: getList Promo уже знизив price, а кошик рахує набір від ціни до акцій. */
    public function basePrice(object $variant): float
    {
        return (float) ($variant->sviat_promo_base_price ?? $variant->price);
    }

    /**
     * Дешевий перший прохід без запитів: позначки, які Promo (PromoProductDisplayService::decorateProduct)
     * уже поставив у getList, — ціну знижено акцією або знижку дасть мінімальна сума замовлення.
     * Без Promo полів немає.
     */
    private static function inPricePromo(object $product): bool
    {
        return isset($product->sviat_promo_price_display_applied)
            || isset($product->sviat_promo_conditions[(int) $product->variant->id]);
    }

    /** Викликати лише після available(): тоді контракт є. */
    private function rewards(): CartRewards
    {
        $rewards = ($this->rewards)();
        if ($rewards === null) {
            throw new \LogicException('Sviat/Promo CartRewards is not registered');
        }

        return $rewards;
    }

    /**
     * Вимкнений модуль не реєструє сервісів, а прибраний з диска не має й класу. У CLI, де модулі
     * не стартували, Promo в базі може бути ввімкнений, а сервісу в контейнері ще немає.
     */
    private function available(): bool
    {
        return $this->available ??= self::contractComplete(CartRewards::class)
            && $this->isPromoActive()
            && ($this->rewards)() !== null;
    }

    /** Promo ввімкнений і його файли на диску: тоді його розширення кошика працюють. */
    private function isPromoRunning(): bool
    {
        return $this->running ??= class_exists(PromoInit::class) && $this->isPromoActive();
    }

    /**
     * Стан із запущених на старті запиту модулів, без запиту до бази. Модуля, якого в цьому
     * стані немає (CLI), питаємо в базі.
     */
    private function isPromoActive(): bool
    {
        $running = $this->modules->getRunningModules();
        if (is_array($running) && isset($running[self::MODULE])) {
            return (int) $running[self::MODULE]['is_active'] === 1;
        }

        return (bool) $this->modules->isActiveModule('Sviat', 'Promo');
    }
}

<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\Select;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\MainProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;

/**
 * Видимі товари каталогу в пам'яті на час одного перерахунку: бренд, категорії з предками,
 * тип, значення сумісності, продажі за 90 днів, плюс індекси, щоб не перебирати весь каталог для кожного товару.
 */
final class CatalogSnapshot
{
    private const int SALES_DAYS = 90;
    // Рядки порції живуть об'єктами stdClass: 250 товарів × десятки значень сумісності тримають пік пам'яті низьким.
    private const int CHUNK = 250;

    /** @var array<int, int> */
    private array $brands = [];
    /** @var array<int, int[]> */
    private array $categories = [];
    /** @var array<int, int> */
    private array $kinds = [];
    /**
     * Списки id упаковані в рядки pack('N*'): пар «товар — значення сумісності» бувають сотні тисяч;
     * масивами це сотні МБ при memory_limit CLI 256M.
     *
     * @var array<int, string> productId → значення сумісності
     */
    private array $models = [];
    /** @var array<int, int> */
    private array $sales = [];
    /** @var array<int, array{min: float, max: float}> */
    private array $prices = [];
    /** @var array<int, string> valueId → productIds, упаковано як $models */
    private array $byModel = [];
    /** @var array<int, array<int, array<int, true>>> kind → brand → productId */
    private array $byKindBrand = [];
    /** @var array<int, array<int, array<int, true>>> kind → category (з предками) → productId */
    private array $byKindCategory = [];

    public function __construct(private readonly QueryFactory $queryFactory, private readonly Database $database)
    {
    }

    public function load(int $modelFeatureId, ?int $kindFeatureId): void
    {
        $this->brands = $this->categories = $this->kinds = $this->models = $this->sales = $this->prices = [];
        $this->byModel = $this->byKindBrand = $this->byKindCategory = [];

        foreach ($this->rows($this->queryFactory->newSelect()
            ->cols(['id', 'brand_id'])
            ->from('__products')
            ->where('visible = 1')
            ->orderBy(['id'])) as $row) {
            $this->brands[(int) $row->id] = (int) $row->brand_id;
        }

        $this->loadCategories();
        $this->loadFeatures($modelFeatureId, $kindFeatureId);
        $this->loadSales();
        foreach ($this->priceRows(null) as $row) {
            if (isset($this->brands[(int) $row->product_id])) {
                $this->prices[(int) $row->product_id] = ['min' => (float) $row->min_price, 'max' => (float) $row->max_price];
            }
        }

        foreach ($this->kinds as $productId => $kind) {
            $this->byKindBrand[$kind][$this->brands[$productId]][$productId] = true;
            foreach ($this->categories[$productId] ?? [] as $categoryId) {
                $this->byKindCategory[$kind][$categoryId][$productId] = true;
            }
        }
    }

    /** @return int[] */
    public function productIds(): array
    {
        return array_keys($this->brands);
    }

    public function main(int $productId): ?MainProduct
    {
        if (!isset($this->brands[$productId])) {
            return null;
        }

        return new MainProduct(
            $productId,
            $this->brands[$productId],
            $this->categories[$productId] ?? [],
            $this->kinds[$productId] ?? null,
            self::unpackIds($this->models[$productId] ?? ''),
        );
    }

    /**
     * Найменша й найбільша ціна варіантів товару в основній валюті до акцій, як їх порівнює
     * «лише дешевші». null — у товару немає варіанта з ціною.
     *
     * @return ?array{min: float, max: float}
     */
    public function priceRange(int $productId): ?array
    {
        return $this->prices[$productId] ?? null;
    }

    /**
     * priceRange() для будь-яких товарів, зокрема прихованих, без завантаження каталогу.
     *
     * @param int[] $productIds
     * @return array<int, array{min: float, max: float}>
     */
    public function priceRangesFor(array $productIds): array
    {
        $ranges = [];
        foreach ($productIds === [] ? [] : $this->priceRows($productIds) as $row) {
            $ranges[(int) $row->product_id] = ['min' => (float) $row->min_price, 'max' => (float) $row->max_price];
        }

        return $ranges;
    }

    /**
     * Звужений пул для CandidateMatcher. Звичайні правила й автопідбір беруть лише кандидатів з усіма
     * значеннями сумісності основного, тож досить перетину груп значень, а не їх об'єднання;
     * універсальні правила додають товари вказаних типів того самого бренду чи категорії правила.
     *
     * @param Rule[] $rules
     * @return CandidateProduct[]
     */
    public function poolFor(int $productId, array $rules = []): array
    {
        if (!isset($this->brands[$productId])) {
            return [];
        }

        $ids = $this->sharingAllModels($productId, self::unpackIds($this->models[$productId] ?? ''));

        foreach ($rules as $rule) {
            if (!$rule->universal) {
                continue;
            }
            foreach ($rule->offerKindValueIds as $kind) {
                $ids += $this->byKindBrand[$kind][$this->brands[$productId]] ?? [];
                if ($rule->universalCategoryId !== null) {
                    $ids += $this->byKindCategory[$kind][$rule->universalCategoryId] ?? [];
                }
            }
        }
        unset($ids[$productId]);

        $pool = [];
        foreach (array_keys($ids) as $id) {
            $pool[] = new CandidateProduct(
                $id,
                $this->brands[$id],
                $this->categories[$id] ?? [],
                $this->kinds[$id] ?? null,
                self::unpackIds($this->models[$id] ?? ''),
                $this->sales[$id] ?? 0,
            );
        }

        return $pool;
    }

    /**
     * Бренд, категорії з предками, тип і значення сумісності кількох товарів, зокрема прихованих, — за тими
     * самими правилами, що й load(), але без завантаження каталогу. Стану знімка не змінює.
     *
     * @param int[] $productIds
     * @return array<int, MainProduct> лише товари, що існують
     */
    public function factsFor(array $productIds, ?int $modelFeatureId, ?int $kindFeatureId): array
    {
        if ($productIds === []) {
            return [];
        }
        $brands = [];
        foreach ($this->rows($this->queryFactory->newSelect()
            ->cols(['id', 'brand_id'])
            ->from('__products')
            ->where('id IN (:ids)')
            ->bindValue('ids', $productIds)) as $row) {
            $brands[(int) $row->id] = (int) $row->brand_id;
        }
        if ($brands === []) {
            return [];
        }

        $parents = $this->categoryParents();
        $categories = [];
        foreach ($this->rows($this->queryFactory->newSelect()
            ->cols(['product_id', 'category_id'])
            ->from('__products_categories')
            ->where('product_id IN (:ids)')
            ->bindValue('ids', array_keys($brands))) as $row) {
            $productId = (int) $row->product_id;
            $categories[$productId] = array_values(array_unique([
                ...($categories[$productId] ?? []),
                ...self::withAncestors((int) $row->category_id, $parents),
            ]));
        }

        $models = $kinds = [];
        $features = array_values(array_filter([$modelFeatureId, $kindFeatureId]));
        if ($features !== []) {
            foreach ($this->featureRows(array_keys($brands), $features) as $row) {
                $productId = (int) $row->product_id;
                $valueId = (int) $row->value_id;
                if ((int) $row->feature_id === $modelFeatureId) {
                    $models[$productId][$valueId] = $valueId;
                } else {
                    $kinds[$productId] = self::kind($kinds[$productId] ?? null, $valueId);
                }
            }
        }

        $facts = [];
        foreach ($brands as $id => $brandId) {
            $modelIds = array_values($models[$id] ?? []);
            sort($modelIds);
            $facts[$id] = new MainProduct($id, $brandId, $categories[$id] ?? [], $kinds[$id] ?? null, $modelIds);
        }

        return $facts;
    }

    /**
     * Товари з усіма значеннями $models, крім самого $productId. Групи йдуть від найменшої, і
     * розпаковуються лише доти, доки в перетині лишається ще хтось: сам товар є в кожній своїй
     * групі, тож без нього перетин порожніє рано, а найбільші групи так і не розпаковуються.
     *
     * @param int[] $models
     * @return array<int, true>
     */
    private function sharingAllModels(int $productId, array $models): array
    {
        $sizes = [];
        foreach ($models as $model) {
            $sizes[$model] = strlen($this->byModel[$model] ?? '');
        }
        asort($sizes);

        $ids = null;
        foreach (array_keys($sizes) as $model) {
            $group = self::unpackIds($this->byModel[$model] ?? '');
            $ids = $ids === null ? array_fill_keys($group, true) : array_intersect_key($ids, array_flip($group));
            unset($ids[$productId]);
            if ($ids === []) {
                break;
            }
        }

        return $ids ?? [];
    }

    private function loadCategories(): void
    {
        $parents = $this->categoryParents();

        /** @var array<int, int[]> $lineage */
        $lineage = [];
        foreach ($this->rows($this->queryFactory->newSelect()
            ->cols(['pc.product_id', 'pc.category_id'])
            ->from('__products_categories AS pc')
            ->join('INNER', '__products AS p', 'p.id = pc.product_id AND p.visible = 1')) as $row) {
            $categoryId = (int) $row->category_id;
            $lineage[$categoryId] ??= self::withAncestors($categoryId, $parents);
            $productId = (int) $row->product_id;
            $this->categories[$productId] = array_values(array_unique([
                ...($this->categories[$productId] ?? []),
                ...$lineage[$categoryId],
            ]));
        }
    }

    /** @return array<int, int> категорія → батьківська */
    private function categoryParents(): array
    {
        $parents = [];
        foreach ($this->rows($this->queryFactory->newSelect()->cols(['id', 'parent_id'])->from('__categories')) as $row) {
            $parents[(int) $row->id] = (int) $row->parent_id;
        }

        return $parents;
    }

    /**
     * @param array<int, int> $parents
     * @return int[]
     */
    private static function withAncestors(int $categoryId, array $parents): array
    {
        $chain = [];
        // Захист від циклу в parent_id: зіпсоване дерево не повинно зависнути перерахунок.
        while ($categoryId > 0 && !isset($chain[$categoryId])) {
            $chain[$categoryId] = $categoryId;
            $categoryId = $parents[$categoryId] ?? 0;
        }

        return array_values($chain);
    }

    private function loadFeatures(int $modelFeatureId, ?int $kindFeatureId): void
    {
        $features = $kindFeatureId === null ? [$modelFeatureId] : [$modelFeatureId, $kindFeatureId];

        // Порціями: у товару бувають десятки значень сумісності, разом сотні тисяч рядків.
        foreach (array_chunk($this->productIds(), self::CHUNK) as $chunk) {
            $rows = $this->featureRows($chunk, $features);

            $models = [];
            foreach ($rows as $row) {
                $productId = (int) $row->product_id;
                $valueId = (int) $row->value_id;
                if ((int) $row->feature_id === $modelFeatureId) {
                    $models[$productId][$valueId] = $valueId;
                    $this->byModel[$valueId] = ($this->byModel[$valueId] ?? '') . pack('N', $productId);
                } else {
                    $this->kinds[$productId] = self::kind($this->kinds[$productId] ?? null, $valueId);
                }
            }
            // Усі рядки товару — в одній порції, тож його список значень сумісності вже повний.
            foreach ($models as $productId => $values) {
                sort($values);
                $this->models[$productId] = pack('N*', ...$values);
            }
        }
    }

    /**
     * @param int[] $productIds
     * @param int[] $features
     * @return object[] {product_id, value_id, feature_id}
     */
    private function featureRows(array $productIds, array $features): array
    {
        return $this->rows($this->queryFactory->newSelect()
            ->cols(['pfv.product_id', 'pfv.value_id', 'fv.feature_id'])
            ->from('__products_features_values AS pfv')
            ->join('INNER', '__features_values AS fv', 'fv.id = pfv.value_id')
            ->where('fv.feature_id IN (:features)')
            ->where('pfv.product_id IN (:ids)')
            ->bindValue('features', $features)
            ->bindValue('ids', $productIds));
    }

    /** Кілька значень типу в товарі — найменший id, щоб результат не залежав від порядку рядків. */
    private static function kind(?int $current, int $valueId): int
    {
        return $current === null ? $valueId : min($current, $valueId);
    }

    /** @return int[] */
    private static function unpackIds(string $packed): array
    {
        return $packed === '' ? [] : array_values(unpack('N*', $packed));
    }

    /**
     * @param ?int[] $productIds null — усі товари
     * @return object[] {product_id, min_price, max_price}
     */
    private function priceRows(?array $productIds): array
    {
        $price = sprintf(StoredCandidates::MAIN_CURRENCY_PRICE, 'v', 'c');
        $select = $this->queryFactory->newSelect()
            ->cols(['v.product_id', "MIN($price) AS min_price", "MAX($price) AS max_price"])
            ->from('__variants AS v')
            ->join('LEFT', '__currencies AS c', 'c.id = v.currency_id')
            ->where('v.price > 0')
            ->groupBy(['v.product_id']);
        if ($productIds !== null) {
            $select->where('v.product_id IN (:ids)')->bindValue('ids', $productIds);
        }

        return $this->rows($select);
    }

    private function loadSales(): void
    {
        $since = new \DateTimeImmutable('-' . self::SALES_DAYS . ' days')->format('Y-m-d H:i:s');

        foreach ($this->rows($this->queryFactory->newSelect()
            ->cols(['pu.product_id', 'SUM(pu.amount) AS sold'])
            ->from('__purchases AS pu')
            ->join('INNER', '__orders AS o', 'o.id = pu.order_id AND o.closed = 1')
            ->where('o.date >= :since')
            ->where('pu.product_id > 0')
            ->groupBy(['pu.product_id'])
            ->bindValue('since', $since)) as $row) {
            $productId = (int) $row->product_id;
            if (isset($this->brands[$productId])) {
                $this->sales[$productId] = (int) $row->sold;
            }
        }
    }

    /**
     * Database ковтає помилку SQL і віддає порожній результат. Знімок, прочитаний як «каталог
     * порожній», стер би всі пропозиції, тож тут помилка зупиняє перерахунок до будь-якого запису.
     *
     * @return object[]
     */
    private function rows(Select $select): array
    {
        if ($this->database->query($select) === false) {
            throw new \RuntimeException('BundleDeals: catalog read for rebuild failed, see Okay/log/app-*.log');
        }

        return (array) $this->database->results();
    }
}

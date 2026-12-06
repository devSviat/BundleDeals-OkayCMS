<?php

namespace Okay\Modules\Sviat\BundleDeals\Backend;

use Okay\Core\EntityFactory;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;

/**
 * Списки вибору сторінки модуля: властивості, типи (значення властивості типу товару), категорії деревом,
 * бренди. Ними ж перевіряються id, що прийшли з форм.
 */
final class AdminOptions
{
    // Списки важкі (тисячі типів і брендів), тож кожна вкладка й дія вантажить лише свої.
    private const array BY_TAB = [
        'settings' => ['features', 'kinds', 'categories', 'brands'],
        'rules' => ['kinds', 'categories', 'brands'],
        'check' => [],
    ];
    private const array BY_ACTION = [
        'save_settings' => ['features', 'kinds', 'categories', 'brands'],
        'save_rule' => ['kinds', 'categories', 'brands'],
    ];
    // Більше кількох тисяч значень типу в одному списку вибору вже не знайти очима.
    private const int KIND_VALUES_LIMIT = 3000;

    public function __construct(
        private readonly EntityFactory $entityFactory,
        private readonly BundleSettings $settings,
    ) {
    }

    /**
     * Які списки потрібні вкладці та дії форми.
     *
     * @return list<string>
     */
    public static function partsFor(string $tab, ?string $action): array
    {
        return array_values(array_unique([...self::BY_TAB[$tab] ?? [], ...self::BY_ACTION[$action ?? ''] ?? []]));
    }

    /**
     * Не запитані в $parts лишаються порожніми.
     *
     * @param list<string> $parts
     * @return array{features: array<int, string>, kinds: array<int, string>, categories: array<int, object>, category_names: array<int, string>, brands: array<int, string>}
     */
    public function load(array $parts): array
    {
        $parts = array_flip($parts);
        $features = [];
        if (isset($parts['features'])) {
            // Без стелі: за цим списком перевіряється збережена властивість, і та, що не ввійшла б, скинулася б на «не вибрано».
            foreach ($this->entityFactory->get(FeaturesEntity::class)->find() as $feature) {
                $features[(int) $feature->id] = (string) $feature->name;
            }
        }

        $kinds = [];
        $kindFeatureId = $this->settings->kindFeatureId();
        if ($kindFeatureId !== null && isset($parts['kinds'])) {
            foreach ($this->entityFactory->get(FeaturesValuesEntity::class)->find([
                'feature_id' => $kindFeatureId,
                'limit' => self::KIND_VALUES_LIMIT,
            ]) as $value) {
                $kinds[(int) $value->id] = (string) $value->value;
            }
            asort($kinds, SORT_NATURAL | SORT_FLAG_CASE);
        }

        $categoryNames = [];
        $categories = [];
        if (isset($parts['categories'])) {
            $flatten = static function (array $categories, int $level) use (&$flatten, &$categoryNames): array {
                $flat = [];
                foreach ($categories as $category) {
                    $categoryNames[(int) $category->id] = (string) $category->name;
                    $flat[] = (object) ['id' => (int) $category->id, 'name' => (string) $category->name, 'level' => $level];
                    $flat = [...$flat, ...$flatten((array) ($category->subcategories ?? []), $level + 1)];
                }

                return $flat;
            };
            $categories = $flatten((array) $this->entityFactory->get(CategoriesEntity::class)->getCategoriesTree(), 0);
        }

        $brands = [];
        if (isset($parts['brands'])) {
            foreach ($this->entityFactory->get(BrandsEntity::class)->find(['limit' => 10000]) as $brand) {
                $brands[(int) $brand->id] = (string) $brand->name;
            }
            asort($brands, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return [
            'features' => $features,
            'kinds' => $kinds,
            'categories' => $categories,
            'category_names' => $categoryNames,
            'brands' => $brands,
        ];
    }

    /**
     * Значення властивості типу товару з правил, що не ввійшли в список вибору (обрізаний KIND_VALUES_LIMIT):
     * без них живі типи виглядали б зниклими.
     *
     * @param Rule[] $rules
     * @param array<int, string> $loaded
     * @return array<int, string>
     */
    public function kindsBeyond(array $rules, array $loaded): array
    {
        $missing = [];
        foreach ($rules as $rule) {
            foreach ([...$rule->mainKindValueIds, ...$rule->offerKindValueIds] as $id) {
                if (!isset($loaded[$id])) {
                    $missing[$id] = $id;
                }
            }
        }
        $kindFeatureId = $this->settings->kindFeatureId();
        if ($kindFeatureId === null || $missing === []) {
            return [];
        }

        $found = [];
        foreach ($this->entityFactory->get(FeaturesValuesEntity::class)->find([
            'id' => array_values($missing),
            'feature_id' => $kindFeatureId,
            'limit' => count($missing),
        ]) as $value) {
            $found[(int) $value->id] = (string) $value->value;
        }

        return $found;
    }

    /** Назва значення типу поточної властивості типу товару; null — властивість не задана чи значення іншої. */
    public function kindName(?int $valueId): ?string
    {
        $kindFeatureId = $this->settings->kindFeatureId();
        if ($valueId === null || $kindFeatureId === null) {
            return null;
        }
        $kind = $this->entityFactory->get(FeaturesValuesEntity::class)->findOne(['id' => $valueId, 'feature_id' => $kindFeatureId]);

        return $kind ? (string) $kind->value : null;
    }
}

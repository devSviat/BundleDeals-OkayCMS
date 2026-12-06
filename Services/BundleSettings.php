<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\AutoConfig;

final class BundleSettings
{
    public const string PREFIX = 'sviat_bundle_';

    public const int MAX_PERCENT = 50;
    public const int MIN_SHOW_LIMIT = 1;
    public const int MAX_SHOW_LIMIT = 6;
    private const int DEFAULT_SHOW_LIMIT = 3;

    private const array ID_LISTS = [
        'main_category_ids',
        'main_brand_ids',
        'main_kind_value_ids',
        'offer_kind_value_ids',
        'auto_exclude_kind_value_ids',
        'auto_exclude_category_ids',
        'auto_exclude_brand_ids',
    ];

    private const array FLAGS = ['enabled', 'auto_enabled', 'cheaper_only'];
    private const array FEATURES = ['model_feature_id', 'kind_feature_id'];
    private const array SETTINGS_LISTS = [
        'auto_exclude_kind_value_ids',
        'auto_exclude_category_ids',
        'auto_exclude_brand_ids',
    ];

    /** @var array<int, true>|null id збережених властивостей, що є в каталозі */
    private ?array $existingFeatures = null;

    /** @param ?EntityFactory $entityFactory без нього існування властивостей не перевіряється (тести) */
    public function __construct(
        private readonly Settings $settings,
        private readonly ?EntityFactory $entityFactory = null,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) (int) $this->settings->get(self::PREFIX . 'enabled');
    }

    /** Властивість, яку видалили з каталогу, — null, як і не вибрана. */
    public function modelFeatureId(): ?int
    {
        return $this->existingFeature('model_feature_id');
    }

    public function kindFeatureId(): ?int
    {
        return $this->existingFeature('kind_feature_id');
    }

    /**
     * Вибрані властивості, яких уже немає в каталозі.
     *
     * @return list<'model_feature_id'|'kind_feature_id'>
     */
    public function deletedFeatures(): array
    {
        return array_values(array_filter(
            self::FEATURES,
            fn(string $name): bool => $this->positiveInt($this->settings->get(self::PREFIX . $name)) !== null && $this->existingFeature($name) === null
        ));
    }

    private function existingFeature(string $name): ?int
    {
        $id = $this->positiveInt($this->settings->get(self::PREFIX . $name));
        if ($id === null || $this->entityFactory === null) {
            return $id;
        }
        if ($this->existingFeatures === null) {
            $stored = array_filter(array_map(fn(string $feature): ?int => $this->positiveInt($this->settings->get(self::PREFIX . $feature)), self::FEATURES));
            $this->existingFeatures = [];
            foreach ((array) $this->entityFactory->get(FeaturesEntity::class)->find(['id' => array_values($stored), 'limit' => count(self::FEATURES)]) as $feature) {
                $this->existingFeatures[(int) $feature->id] = true;
            }
        }

        return isset($this->existingFeatures[$id]) ? $id : null;
    }

    /** Без властивості типу товару автопідбір вимкнений, хоч би що було збережено: див. settingsConflict(). */
    public function autoEnabled(): bool
    {
        return (bool) (int) $this->settings->get(self::PREFIX . 'auto_enabled') && $this->kindFeatureId() !== null;
    }

    public function autoPercent(): int
    {
        return max(0, min(self::MAX_PERCENT, (int) $this->settings->get(self::PREFIX . 'auto_percent')));
    }

    /** @return int[] */
    public function autoExcludeKindValueIds(): array
    {
        return $this->idList('auto_exclude_kind_value_ids');
    }

    /** @return int[] */
    public function autoExcludeCategoryIds(): array
    {
        return $this->idList('auto_exclude_category_ids');
    }

    /** @return int[] */
    public function autoExcludeBrandIds(): array
    {
        return $this->idList('auto_exclude_brand_ids');
    }

    public function autoConfig(): AutoConfig
    {
        return new AutoConfig(
            $this->autoEnabled(),
            $this->autoPercent(),
            $this->autoExcludeKindValueIds(),
            $this->autoExcludeCategoryIds(),
            $this->autoExcludeBrandIds(),
        );
    }

    public function cheaperOnly(): bool
    {
        $stored = $this->settings->get(self::PREFIX . 'cheaper_only');

        return $stored === null || $stored === '' ? true : (bool) (int) $stored;
    }

    public function showLimit(): int
    {
        $stored = (int) $this->settings->get(self::PREFIX . 'show_limit');

        return $stored >= self::MIN_SHOW_LIMIT && $stored <= self::MAX_SHOW_LIMIT ? $stored : self::DEFAULT_SHOW_LIMIT;
    }

    /** @return array{at:string,products:int,candidates:int,seconds:float}|null */
    public function lastRebuild(): ?array
    {
        $stored = $this->settings->get(self::PREFIX . 'last_rebuild');

        return is_array($stored) && isset($stored['at'], $stored['products'], $stored['candidates'], $stored['seconds'])
            ? [
                'at' => (string) $stored['at'],
                'products' => (int) $stored['products'],
                'candidates' => (int) $stored['candidates'],
                'seconds' => (float) $stored['seconds'],
            ]
            : null;
    }

    /** @param array{at:string,products:int,candidates:int,seconds:float} $rebuild */
    public function setLastRebuild(array $rebuild): void
    {
        $this->settings->set(self::PREFIX . 'last_rebuild', $rebuild);
    }

    /**
     * Просить фонову задачу перерахувати всі товари в найближчий запуск: зміна правил
     * чи налаштувань зачіпає весь каталог, а рахувати його в запиті адмінки задовго.
     */
    public function markFullRebuildPending(): void
    {
        $this->settings->set(self::PREFIX . 'full_rebuild_pending', 1);
    }

    public function fullRebuildPending(): bool
    {
        return (bool) (int) $this->settings->get(self::PREFIX . 'full_rebuild_pending');
    }

    public function clearFullRebuildPending(): void
    {
        $this->settings->set(self::PREFIX . 'full_rebuild_pending', 0);
    }

    /**
     * Зберігає значення з settingsFromPost() і просить перерахувати весь каталог, якщо змінилося те,
     * з чого він рахує. Увімкнення модуля й кількість у блоці показ читає наживо.
     *
     * @param array<string, int|int[]> $values
     */
    public function save(array $values): void
    {
        $before = $this->candidateInputs();
        $known = array_flip([...self::FLAGS, ...self::FEATURES, ...self::SETTINGS_LISTS, 'auto_percent', 'show_limit']);
        foreach (array_intersect_key($values, $known) as $name => $value) {
            $this->settings->set(self::PREFIX . $name, $value);
        }
        $this->existingFeatures = null;
        if ($this->candidateInputs() !== $before) {
            $this->markFullRebuildPending();
        }
    }

    /**
     * Збережені налаштування, з яких рахує перерахунок кандидатів. Властивості — як записано, без
     * перевірки існування: її результат від форми не залежить.
     *
     * @return array<string, mixed>
     */
    private function candidateInputs(): array
    {
        $inputs = ['auto_enabled' => (bool) (int) $this->settings->get(self::PREFIX . 'auto_enabled'), 'auto_percent' => $this->autoPercent(), 'cheaper_only' => $this->cheaperOnly()];
        foreach (self::FEATURES as $feature) {
            $inputs[$feature] = $this->positiveInt($this->settings->get(self::PREFIX . $feature));
        }
        foreach (self::SETTINGS_LISTS as $list) {
            $inputs[$list] = $this->idList($list);
            sort($inputs[$list]);
        }

        return $inputs;
    }

    /**
     * Повний набір значень форми налаштувань. Прапорці без галочки браузер не шле — це 0.
     * Існування властивостей і id у списках перевіряє контролер: тут лише типи й межі.
     *
     * @param array<string, mixed> $post
     * @return array<string, int|int[]>|null null — відсоток чи кількість поза межами
     */
    public static function settingsFromPost(array $post): ?array
    {
        $clean = self::fromForm([
            'auto_percent' => $post['auto_percent'] ?? null,
            'show_limit' => $post['show_limit'] ?? null,
        ] + array_intersect_key($post, array_flip(self::SETTINGS_LISTS)) + array_fill_keys(self::SETTINGS_LISTS, []));
        if ($clean === null) {
            return null;
        }

        foreach (self::FLAGS as $flag) {
            $clean[$flag] = empty($post[$flag]) ? 0 : 1;
        }
        foreach (self::FEATURES as $feature) {
            $raw = $post[$feature] ?? null;
            $clean[$feature] = (is_string($raw) || is_int($raw)) && preg_match('/^\d{1,9}$/', (string) $raw) ? (int) $raw : 0;
        }

        return $clean;
    }

    /**
     * Чому значення settingsFromPost() (з уже перевіреними властивостями) не можна зберегти разом;
     * null — можна. Код — ключ повідомлення про помилку.
     *
     * @param array<string, int|int[]> $values
     */
    public static function settingsConflict(array $values): ?string
    {
        $model = $values['model_feature_id'] ?? 0;
        $kind = $values['kind_feature_id'] ?? 0;

        return match (true) {
            $model !== 0 && $model === $kind => 'settings_same_feature',
            // Без типу автопідбір не відсікає товарів того самого типу: два чохли в одному наборі.
            !empty($values['auto_enabled']) && $kind === 0 => 'settings_auto_needs_kind',
            default => null,
        };
    }

    /**
     * Перевіряє лише ті ключі, що прийшли у формі: форма правила й форма налаштувань
     * мають різні набори полів. Повертає null, якщо будь-яке значення поза межами.
     *
     * @param array<string, mixed> $post
     * @return array<string, int|int[]>|null
     */
    public static function fromForm(array $post): ?array
    {
        $result = [];

        foreach (['percent', 'auto_percent'] as $field) {
            if (!array_key_exists($field, $post)) {
                continue;
            }
            $value = self::strictInt($post[$field], 0, self::MAX_PERCENT);
            if ($value === null) {
                return null;
            }
            $result[$field] = $value;
        }

        if (array_key_exists('show_limit', $post)) {
            $value = self::strictInt($post['show_limit'], self::MIN_SHOW_LIMIT, self::MAX_SHOW_LIMIT);
            if ($value === null) {
                return null;
            }
            $result['show_limit'] = $value;
        }

        foreach (self::ID_LISTS as $field) {
            if (array_key_exists($field, $post)) {
                $result[$field] = self::cleanIds($post[$field]);
            }
        }

        return $result;
    }

    /**
     * Лише десяткові цифри: is_numeric() пропустив би «1e1» і «2.5», а (int) — «abc» як 0.
     */
    private static function strictInt(mixed $raw, int $min, int $max): ?int
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $raw = (string) $raw;
        if (!preg_match('/^\d{1,3}$/', $raw)) {
            return null;
        }
        $value = (int) $raw;

        return $value >= $min && $value <= $max ? $value : null;
    }

    /** @return int[] */
    private static function cleanIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $item) {
            if ((is_string($item) || is_int($item)) && preg_match('/^\d{1,9}$/', (string) $item) && (int) $item > 0) {
                $ids[(int) $item] = (int) $item;
            }
        }

        return array_values($ids);
    }

    /** @return int[] */
    private function idList(string $name): array
    {
        return self::cleanIds($this->settings->get(self::PREFIX . $name));
    }

    private function positiveInt(mixed $value): ?int
    {
        $int = (int) $value;

        return $int > 0 ? $int : null;
    }
}

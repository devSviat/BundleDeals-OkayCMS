<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BundleSettingsTest extends TestCase
{
    private function settings(array $stored = []): BundleSettings
    {
        $stub = $this->createStub(Settings::class);
        $stub->method('get')->willReturnCallback(fn($name) => $stored[$name] ?? null);

        return new BundleSettings($stub);
    }

    private static function form(array $overrides = []): array
    {
        return $overrides + ['percent' => '10', 'auto_percent' => '5', 'show_limit' => '3'];
    }

    /**
     * Властивість, яку видалили з каталогу, — не налаштована: інакше видалена сумісність ховала б майже
     * всі пропозиції, а видалений тип пропускав би пари одного типу через автопідбір.
     */
    public function testDeletedFeatureIsNotConfigured(): void
    {
        $stub = $this->createStub(Settings::class);
        $stored = [
            BundleSettings::PREFIX . 'model_feature_id' => '4',
            BundleSettings::PREFIX . 'kind_feature_id' => '5',
            BundleSettings::PREFIX . 'auto_enabled' => '1',
        ];
        $stub->method('get')->willReturnCallback(fn($name) => $stored[$name] ?? null);
        $features = $this->createStub(FeaturesEntity::class);
        $existing = [4];
        $features->method('find')->willReturnCallback(static function (array $filter) use (&$existing): array {
            return array_map(static fn(int $id): object => (object) ['id' => $id], array_values(array_intersect($existing, (array) $filter['id'])));
        });
        $entities = $this->createStub(EntityFactory::class);
        $entities->method('get')->willReturn($features);

        $settings = new BundleSettings($stub, $entities);
        $this->assertSame(4, $settings->modelFeatureId());
        $this->assertNull($settings->kindFeatureId());
        $this->assertFalse($settings->autoEnabled());
        $this->assertSame(['kind_feature_id'], $settings->deletedFeatures());

        $existing = [4, 5];
        $this->assertSame(5, new BundleSettings($stub, $entities)->kindFeatureId(), 'контроль: властивість є');
    }

    public function testDefaults(): void
    {
        $settings = $this->settings();

        $this->assertFalse($settings->enabled());
        $this->assertNull($settings->modelFeatureId());
        $this->assertNull($settings->kindFeatureId());
        $this->assertFalse($settings->autoEnabled());
        $this->assertSame(0, $settings->autoPercent());
        $this->assertSame([], $settings->autoExcludeKindValueIds());
        $this->assertSame([], $settings->autoExcludeCategoryIds());
        $this->assertSame([], $settings->autoExcludeBrandIds());
        $this->assertTrue($settings->cheaperOnly());
        $this->assertSame(3, $settings->showLimit());
        $this->assertNull($settings->lastRebuild());
    }

    public function testStoredValuesAreRead(): void
    {
        $settings = $this->settings([
            'sviat_bundle_enabled' => 1,
            'sviat_bundle_model_feature_id' => '7',
            'sviat_bundle_auto_percent' => '8',
            'sviat_bundle_cheaper_only' => 0,
            'sviat_bundle_show_limit' => '5',
            'sviat_bundle_auto_exclude_category_ids' => [4, '6'],
        ]);

        $this->assertTrue($settings->enabled());
        $this->assertSame(7, $settings->modelFeatureId());
        $this->assertSame(8, $settings->autoPercent());
        $this->assertFalse($settings->cheaperOnly());
        $this->assertSame(5, $settings->showLimit());
        $this->assertSame([4, 6], $settings->autoExcludeCategoryIds());
    }

    public function testLastRebuildRoundTrip(): void
    {
        $store = [];
        $stub = $this->createStub(Settings::class);
        $stub->method('get')->willReturnCallback(function ($name) use (&$store): mixed {
            return $store[$name] ?? null;
        });
        $stub->method('set')->willReturnCallback(function ($name, $value) use (&$store): void {
            $store[$name] = $value;
        });
        $settings = new BundleSettings($stub);

        $rebuild = ['at' => '2026-12-05 10:00:00', 'products' => 12, 'candidates' => 40, 'seconds' => 1.5];
        $settings->setLastRebuild($rebuild);

        $this->assertSame($rebuild, $settings->lastRebuild());
    }

    public function testFullRebuildPendingFlag(): void
    {
        $store = [];
        $stub = $this->createStub(Settings::class);
        $stub->method('get')->willReturnCallback(function ($name) use (&$store): mixed {
            return $store[$name] ?? null;
        });
        $stub->method('set')->willReturnCallback(function ($name, $value) use (&$store): void {
            $store[$name] = $value;
        });
        $settings = new BundleSettings($stub);

        $this->assertFalse($settings->fullRebuildPending());
        $settings->markFullRebuildPending();
        $this->assertTrue($settings->fullRebuildPending());
        $this->assertSame(1, $store[BundleSettings::PREFIX . 'full_rebuild_pending']);
        $settings->clearFullRebuildPending();
        $this->assertFalse($settings->fullRebuildPending());
    }

    #[DataProvider('percents')]
    public function testFromFormClampsAndRejects(string $field, string $raw, ?int $expected): void
    {
        $result = BundleSettings::fromForm(self::form([$field => $raw]));

        $this->assertSame($expected, $result === null ? null : $result[$field]);
    }

    public static function percents(): iterable
    {
        foreach (['percent', 'auto_percent'] as $field) {
            yield "$field 10" => [$field, '10', 10];
            yield "$field 0" => [$field, '0', 0];
            yield "$field 50" => [$field, '50', 50];
            yield "$field 51" => [$field, '51', null];
            yield "$field -1" => [$field, '-1', null];
            yield "$field 1e1" => [$field, '1e1', null];
            yield "$field abc" => [$field, 'abc', null];
            yield "$field empty" => [$field, '', null];
        }
        foreach (['0' => null, '1' => 1, '6' => 6, '7' => null, 'x' => null, '2.5' => null] as $raw => $expected) {
            yield "show_limit $raw" => ['show_limit', (string) $raw, $expected];
        }
    }

    public function testFromFormCleansIdLists(): void
    {
        $result = BundleSettings::fromForm(self::form([
            'main_category_ids' => ['', '3', '5', 'x', '0', '-2', '3'],
            'auto_exclude_brand_ids' => 'not-an-array',
        ]));

        $this->assertSame([3, 5], $result['main_category_ids']);
        $this->assertSame([], $result['auto_exclude_brand_ids']);
    }

    public function testSettingsFromPostFullSet(): void
    {
        $values = BundleSettings::settingsFromPost([
            'enabled' => '1',
            'model_feature_id' => '4',
            'kind_feature_id' => 'x',
            'auto_percent' => '5',
            'show_limit' => '3',
            'auto_exclude_brand_ids' => ['', '9'],
            'lang_id' => '2',
            'full_rebuild_pending' => '0',
        ]);

        $this->assertSame([
            'auto_percent' => 5,
            'show_limit' => 3,
            'auto_exclude_kind_value_ids' => [],
            'auto_exclude_category_ids' => [],
            'auto_exclude_brand_ids' => [9],
            'enabled' => 1,
            'auto_enabled' => 0,
            'cheaper_only' => 0,
            'model_feature_id' => 4,
            'kind_feature_id' => 0,
        ], $values, 'чужі ключі форми не потрапляють у налаштування');
    }

    public function testSettingsFromPostRejectsBadNumbers(): void
    {
        $this->assertNull(BundleSettings::settingsFromPost(['auto_percent' => '51', 'show_limit' => '3']));
        $this->assertNull(BundleSettings::settingsFromPost(['auto_percent' => '5', 'show_limit' => '9']));
        $this->assertNull(BundleSettings::settingsFromPost([]));
    }

    /**
     * Без властивості типу товару автопідбір не відрізнив би товари одного типу (два чохли в
     * наборі), тож увімкнути його без неї не можна. Одна властивість на обидві ролі — теж ні.
     */
    public function testSettingsConflicts(): void
    {
        $values = ['auto_enabled' => 1, 'model_feature_id' => 4, 'kind_feature_id' => 5];

        $this->assertNull(BundleSettings::settingsConflict($values));
        $this->assertSame('settings_auto_needs_kind', BundleSettings::settingsConflict(['kind_feature_id' => 0] + $values));
        $this->assertNull(BundleSettings::settingsConflict(['auto_enabled' => 0, 'kind_feature_id' => 0] + $values));
        $this->assertSame('settings_same_feature', BundleSettings::settingsConflict(['kind_feature_id' => 4] + $values));
        $this->assertNull(BundleSettings::settingsConflict(['auto_enabled' => 0, 'model_feature_id' => 0, 'kind_feature_id' => 0]));
    }

    public function testSaveWritesKnownKeysAndMarksRebuild(): void
    {
        $written = [];
        $stub = $this->createStub(Settings::class);
        $stub->method('get')->willReturnCallback(function ($name) use (&$written) {
            return $written[$name] ?? null;
        });
        $stub->method('set')->willReturnCallback(function ($name, $value) use (&$written): void {
            $written[$name] = $value;
        });

        new BundleSettings($stub)->save(['enabled' => 1, 'auto_exclude_brand_ids' => [9], 'last_rebuild' => 'x']);

        $this->assertSame([
            'sviat_bundle_enabled' => 1,
            'sviat_bundle_auto_exclude_brand_ids' => [9],
            'sviat_bundle_full_rebuild_pending' => 1,
        ], $written);
    }

    /**
     * Перерахунок потрібен, лише коли змінилося те, з чого він рахує: властивості, автопідбір,
     * «лише дешевші». Увімкнення модуля й кількість у блоці читаються наживо.
     */
    public function testSaveMarksRebuildOnlyWhenCandidatesChange(): void
    {
        $stored = [];
        $stub = $this->createStub(Settings::class);
        $stub->method('get')->willReturnCallback(function ($name) use (&$stored) {
            return $stored[$name] ?? null;
        });
        $stub->method('set')->willReturnCallback(function ($name, $value) use (&$stored): void {
            $stored[$name] = $value;
        });
        $settings = new BundleSettings($stub);
        $form = ['enabled' => 1, 'auto_enabled' => 1, 'cheaper_only' => 1, 'model_feature_id' => 4, 'kind_feature_id' => 5,
            'auto_percent' => 5, 'show_limit' => 3, 'auto_exclude_kind_value_ids' => [], 'auto_exclude_category_ids' => [7], 'auto_exclude_brand_ids' => []];
        $settings->save($form);
        $settings->clearFullRebuildPending();

        $settings->save($form);
        $this->assertFalse($settings->fullRebuildPending(), 'те саме');
        $settings->save(['enabled' => 0, 'show_limit' => 5] + $form);
        $this->assertFalse($settings->fullRebuildPending(), 'вимкнення й кількість у блоці');

        $settings->save(['cheaper_only' => 0] + $form);
        $this->assertTrue($settings->fullRebuildPending(), '«лише дешевші»');
        $settings->clearFullRebuildPending();
        $settings->save(['auto_exclude_category_ids' => [7, 8]] + $form);
        $this->assertTrue($settings->fullRebuildPending(), 'виключення автопідбору');
    }

    public function testAutoConfig(): void
    {
        $auto = $this->settings([
            'sviat_bundle_auto_enabled' => '1',
            'sviat_bundle_kind_feature_id' => '5',
            'sviat_bundle_auto_percent' => '4',
            'sviat_bundle_auto_exclude_kind_value_ids' => [7],
        ])->autoConfig();

        $this->assertTrue($auto->enabled);
        $this->assertSame(4, $auto->percent);
        $this->assertSame([7], $auto->excludeKindValueIds);
        $this->assertSame([], $auto->excludeBrandIds);
    }

    /** Збережене раніше «увімкнено» без властивості типу товару не діє: форма вже не дасть так зберегти. */
    public function testAutoStaysOffWithoutKindFeature(): void
    {
        $settings = $this->settings(['sviat_bundle_auto_enabled' => '1']);

        $this->assertFalse($settings->autoEnabled());
        $this->assertFalse($settings->autoConfig()->enabled);
    }
}

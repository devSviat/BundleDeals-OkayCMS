<?php

namespace Modules\Sviat\BundleDeals;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Extenders\BackendExtender;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateRebuilder;
use Okay\Modules\Sviat\BundleDeals\Services\CatalogSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Перерахунок кандидатів на живій MariaDB. Фікстура — власні властивості сумісності й типу товару,
 * тож справжній каталог у вибірку правил не потрапляє. Усе в транзакції, що відкочується;
 * без бази чи таблиць модуля тест пропускається.
 */
class CandidateRebuilderDatabaseTest extends TestCase
{
    private const int BRAND = 990_000_001;
    private const int PARENT_CATEGORY = 990_000_001;
    private const int CHILD_CATEGORY = 990_000_002;
    private const int P1 = 990_000_001;
    private const int P2 = 990_000_002;
    private const int P3 = 990_000_003;

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    /** @var array<string, mixed> */
    private array $stored = [];
    private BundleSettings $settings;
    private CandidateRebuilder $rebuilder;
    private BackendExtender $extender;
    /** @var array<string, int> */
    private array $values = [];
    private ?string $failOnRead = null;

    protected function setUp(): void
    {
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->prefix = (string) ServiceLocator::getInstance()->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__bundle_candidates LIMIT 1");
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__bundle_dirty LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць BundleDeals: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id IN (" . implode(',', [self::P1, self::P2, self::P3]) . ')'
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $modelFeature = $this->feature('bundle-test-model');
        $kindFeature = $this->feature('bundle-test-kind');
        foreach (['A', 'B', 'C'] as $model) {
            $this->values[$model] = $this->value($modelFeature, $model);
        }
        $this->values['seal'] = $this->value($kindFeature, 'seal');
        $this->values['filter'] = $this->value($kindFeature, 'filter');

        $this->category(self::PARENT_CATEGORY, 0);
        $this->category(self::CHILD_CATEGORY, self::PARENT_CATEGORY);

        $this->product(self::P1, 'seal', ['A', 'B']);
        $this->product(self::P2, 'filter', ['A', 'B', 'C']);
        $this->product(self::P3, 'filter', ['A']);

        // Налаштування — у пам'яті: Settings ядра кешує значення в процесі,
        // і запис пережив би відкат транзакції.
        $this->stored = [
            BundleSettings::PREFIX . 'model_feature_id' => (string) $modelFeature,
            BundleSettings::PREFIX . 'kind_feature_id' => (string) $kindFeature,
        ];
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(function ($name) {
            if ($name === $this->failOnRead) {
                throw new \RuntimeException('збій під час перерахунку');
            }

            return $this->stored[$name] ?? null;
        });
        $settings->method('set')->willReturnCallback(function ($name, $value): void {
            $this->stored[$name] = $value;
        });
        $this->settings = new BundleSettings($settings);

        $locator = ServiceLocator::getInstance();
        $queryFactory = $locator->getService(QueryFactory::class);
        $this->rebuilder = new CandidateRebuilder(
            $queryFactory,
            $this->pdo,
            new BundleRules($locator->getService(EntityFactory::class)),
            $this->settings,
            new CandidateMatcher(),
            new CatalogSnapshot($queryFactory, $locator->getService(Database::class)),
            $locator->getService(Database::class),
        );
        $this->extender = new BackendExtender($queryFactory);
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
    }

    public function testRebuildWritesCoverageOnly(): void
    {
        $this->rule(['main_category_ids' => [self::PARENT_CATEGORY], 'main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);

        $result = $this->rebuilder->rebuildAll();

        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs(), 'P3 покриває лише значення A з {A,B} — не кандидат');
        $this->assertGreaterThanOrEqual(3, $result['products']);
        $this->assertGreaterThanOrEqual(1, $result['candidates']);
        $this->assertNotNull($this->settings->lastRebuild());
    }

    /** Контроль покриття: P1 {A,B} не покриває значення P2 {A,B,C}, хоч спільні значення є. */
    public function testRuleWithoutCoveringCandidateWritesNothing(): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 0 WHERE id = :id", ['id' => self::P3]);
        $this->rule(['main_kind_value_ids' => [$this->values['filter']]], 'seal', 15);

        $this->rebuilder->rebuildAll();

        $this->assertSame([], $this->pairs());
    }

    public function testRebuildReplacesRowsAndDropsHidden(): void
    {
        $rule = $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());

        $this->pdo->perform("UPDATE {$this->prefix}sviat__bundle_rules SET percent = 20 WHERE id = :id", ['id' => $rule]);
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 20]], $this->pairs(), 'рядок замінено, а не продубльовано');

        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 0 WHERE id = :id", ['id' => self::P2]);
        $this->rebuilder->rebuildAll();
        $this->assertSame([], $this->pairs(), 'прихований кандидат зникає');

        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 1 WHERE id = :id", ['id' => self::P2]);
        $this->rebuilder->rebuildAll();
        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 0 WHERE id = :id", ['id' => self::P1]);
        $this->rebuilder->rebuildAll();
        $this->assertSame([], $this->pairs(), 'рядки прихованого основного прибрано');
    }

    public function testDirtyQueueProcessed(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_dirty");

        $this->extender->markProductDirty(null, (object) ['id' => self::P1]);
        $this->extender->markProductDirty(self::P3, (object) ['name' => 'новий товар без id']);
        $this->extender->markProductDirty(null, (object) ['id' => self::P1]);
        $this->assertSame([self::P1, self::P3], $this->dirty());

        $this->assertSame(2, $this->rebuilder->rebuildDirty());

        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());
        $this->assertSame([], $this->dirty());

        $this->pdo->perform("UPDATE {$this->prefix}products SET visible = 0 WHERE id = :id", ['id' => self::P1]);
        $this->extender->markProductDirty(null, (object) ['id' => self::P1]);
        $this->assertSame(1, $this->rebuilder->rebuildDirty());
        $this->assertSame([], $this->pairs(), 'прихований основний — рядки прибрано');
    }

    /** Дії над вибраними в списку товарів (сховати, категорія, бренд) ставлять товари в чергу так само, як збереження. */
    public function testBulkActionMarksProductsAndTheirMainsDirty(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->rebuilder->rebuildAll();
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_dirty");

        $this->extender->markProductsDirty(null, [(string) self::P2, self::P3, 'junk']);

        $this->assertSame([self::P1, self::P2, self::P3], $this->dirty());
    }

    /** Видалений товар зникає з таблиці кандидатів одразу, а його основні стають у чергу, щоб заповнити місце. */
    public function testDeletedProductLeavesNoCandidateRows(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_dirty");

        $this->extender->forgetDeletedProducts(true, [self::P2]);

        $this->assertSame([], $this->pairs());
        $this->assertSame([self::P1], $this->dirty());

        $this->rebuilder->rebuildAll();
        $this->extender->forgetDeletedProducts(false, [self::P1]);
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs(), 'ядро нічого не видалило — рядки лишаються');
    }

    /**
     * Увесь каталог записується однією транзакцією: збій на будь-якому товарі лишає попередні
     * пропозиції цілими, як і каже адмінка. Порції з власними комітами лишали б перші вже переписаними.
     */
    public function testFullRebuildWritesInOneTransaction(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $chunk = (int) new \ReflectionClassConstant(CatalogSnapshot::class, 'CHUNK')->getValue();
        $visible = (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}products WHERE visible = 1");
        // На каталозі в одну порцію тест пройшов би й з комітом на кожну порцію.
        if ($visible <= $chunk) {
            $this->markTestSkipped("каталог стенду ($visible товарів) вміщається в одну порцію по $chunk, кілька порцій не перевірити");
        }

        $real = $this->pdo;
        $savepoints = 0;
        $pdo = $this->createStub(ExtendedPdo::class);
        $pdo->method('inTransaction')->willReturnCallback(static fn(): bool => $real->inTransaction());
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use ($real, &$savepoints): int|false {
            if (str_starts_with($sql, 'SAVEPOINT')) {
                $savepoints++;
            }

            return $real->exec($sql);
        });
        $locator = ServiceLocator::getInstance();
        $queryFactory = $locator->getService(QueryFactory::class);
        $rebuilder = new CandidateRebuilder(
            $queryFactory,
            $pdo,
            new BundleRules($locator->getService(EntityFactory::class)),
            $this->settings,
            new CandidateMatcher(),
            new CatalogSnapshot($queryFactory, $locator->getService(Database::class)),
            $locator->getService(Database::class),
        );

        $rebuilder->rebuildAll();

        $this->assertSame(1, $savepoints, 'одна точка збереження на весь запис');
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());
    }

    /**
     * Database ковтає помилку SQL і віддає порожній результат. Невдале читання правил дало б «жодного
     * увімкненого» і стерло б рядки всіх правил; невдале читання id правил у таблиці мовчки пропустило б
     * прибирання. Обидва зупиняють перерахунок, і запис відкочується.
     */
    #[DataProvider('failingCleanupReads')]
    public function testFailedCleanupReadRollsBackRebuild(string $marker): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs(), 'контроль: перерахунок пише пару');

        $error = null;
        try {
            $this->rebuilder(new FailingDatabase(ServiceLocator::getInstance()->getService(Database::class), $marker))->rebuildAll();
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        $this->assertStringContainsString('BundleDeals', (string) $error, 'перерахунок мав зупинитися');

        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());
    }

    /** @return array<string, array{string}> */
    public static function failingCleanupReads(): array
    {
        return ['правила' => ['FOR UPDATE'], 'id правил у таблиці' => ['DISTINCT']];
    }

    private function rebuilder(Database $database): CandidateRebuilder
    {
        $locator = ServiceLocator::getInstance();
        $queryFactory = $locator->getService(QueryFactory::class);

        return new CandidateRebuilder(
            $queryFactory,
            $this->pdo,
            new BundleRules($locator->getService(EntityFactory::class)),
            $this->settings,
            new CandidateMatcher(),
            new CatalogSnapshot($queryFactory, $locator->getService(Database::class)),
            $database,
        );
    }

    /**
     * Кошик і блок беруть відсоток із таблиці кандидатів: вимкнене чи видалене правило має зникнути
     * звідти одразу, а не після перерахунку. Звільнені місця заповнить перерахунок.
     */
    public function testDisabledOrDeletedRuleStopsDiscountAtOnce(): void
    {
        $rules = new BundleRules(ServiceLocator::getInstance()->getService(EntityFactory::class));
        $rule = $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->rule(['main_kind_value_ids' => [$this->values['filter']]], 'seal', 10);
        $kept = [[self::P3, self::P1, 10]];
        $rebuild = function (): void {
            $this->rebuilder->rebuildAll();
            // Рядок автопідбору (rule_id NULL) не належить жодному правилу і має лишитися.
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}sviat__bundle_candidates (product_id, candidate_product_id, rule_id, percent, position) VALUES (:p, :c, NULL, 5, 9)",
                ['p' => self::P2, 'c' => self::P3]
            );
        };
        $auto = [[self::P2, self::P3, 5]];
        $rebuild();
        $this->assertSame([[self::P1, self::P2, 15], ...$auto, ...$kept], $this->pairs());

        $rules->apply('enable', [$rule]);
        $this->assertSame([[self::P1, self::P2, 15], ...$auto, ...$kept], $this->pairs(), 'контроль: увімкнення рядків не чіпає');

        $this->assertTrue($rules->toggle($rule));
        $this->assertSame([...$auto, ...$kept], $this->pairs(), 'вимкнене перемикачем; інше правило й автопідбір лишились');

        $rules->toggle($rule);
        $rebuild();
        $rules->apply('disable', [$rule]);
        $this->assertSame([...$auto, ...$kept], $this->pairs(), 'вимкнене дією над списком');

        $rules->apply('enable', [$rule]);
        $rebuild();
        $saved = array_values(array_filter($rules->enabled(), static fn($dto): bool => $dto->id === $rule))[0];
        $rules->save($saved, 'bundle-test', false);
        $this->assertSame([...$auto, ...$kept], $this->pairs(), 'вимкнене у формі правила');

        $rules->apply('enable', [$rule]);
        $rebuild();
        $rules->apply('delete', [$rule]);
        $this->assertSame([...$auto, ...$kept], $this->pairs(), 'видалене');
    }

    /**
     * Перерахунок прочитав правило ще увімкненим, а менеджер вимкнув його до запису: рядки цього правила
     * в таблицю не повертаються, інакше знижка діяла б до наступного запуску черги.
     */
    public function testRuleDisabledDuringRebuildLeavesNoRows(): void
    {
        $rule = $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->pdo->perform("UPDATE {$this->prefix}sviat__bundle_rules SET enabled = 0 WHERE id = :id", ['id' => $rule]);

        $locator = ServiceLocator::getInstance();
        $real = $locator->getService(EntityFactory::class);
        $staleRules = $this->createStub(BundleRulesEntity::class);
        $staleRules->method('find')->willReturnCallback(static fn(array $filter): array => array_map(
            static fn(object $row): object => (object) (['enabled' => 1] + (array) $row),
            (array) $real->get(BundleRulesEntity::class)->find(['id' => $rule])
        ));
        $entities = $this->createStub(EntityFactory::class);
        $entities->method('get')->willReturn($staleRules);
        $queryFactory = $locator->getService(QueryFactory::class);
        $rebuilder = new CandidateRebuilder(
            $queryFactory,
            $this->pdo,
            new BundleRules($entities),
            $this->settings,
            new CandidateMatcher(),
            new CatalogSnapshot($queryFactory, $locator->getService(Database::class)),
            $locator->getService(Database::class),
        );

        $rebuilder->rebuildAll();
        $this->assertSame([], $this->pairs(), 'повний');

        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_dirty");
        $this->extender->markProductDirty(null, (object) ['id' => self::P1]);
        $rebuilder->rebuildDirty();
        $this->assertSame([], $this->pairs(), 'черга');
    }

    /** Правило видалили, поки його редагували в іншій вкладці: збереження не створює нового, а каже про це. */
    public function testSavingRuleDeletedMeanwhileCreatesNothing(): void
    {
        $rules = new BundleRules(ServiceLocator::getInstance()->getService(EntityFactory::class));
        $id = $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $edited = array_values(array_filter($rules->enabled(), static fn($dto): bool => $dto->id === $id))[0];
        $this->assertNull($rules->save($edited, 'bundle-test', true), 'контроль: правило є — збережено');
        $rules->apply('delete', [$id]);
        $before = (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}sviat__bundle_rules");

        $this->assertSame(BundleRules::GONE, $rules->save($edited, 'bundle-test', true));
        $this->assertSame($before, (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}sviat__bundle_rules"));
    }

    public function testPendingFlagTurnsDirtyRunIntoFullRebuild(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_dirty");

        $this->assertSame(0, $this->rebuilder->rebuildDirty(), 'порожня черга без прапорця — нічого');
        $this->assertSame([], $this->pairs());

        $this->settings->markFullRebuildPending();
        $this->assertTrue($this->settings->fullRebuildPending());

        $this->assertGreaterThan(0, $this->rebuilder->rebuildDirty());
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());
        $this->assertFalse($this->settings->fullRebuildPending());
    }

    public function testPendingFlagSurvivesFailedFullRebuild(): void
    {
        $this->settings->markFullRebuildPending();
        $this->failOnRead = BundleSettings::PREFIX . 'model_feature_id';

        try {
            $this->rebuilder->rebuildDirty();
            $this->fail('збій перерахунку мав дійти до планувальника');
        } catch (\RuntimeException) {
        }

        $this->failOnRead = null;
        $this->assertTrue($this->settings->fullRebuildPending(), 'наступний запуск черги повторить повний перерахунок');
    }

    /** @return list<array{int,int,int}> */
    private function pairs(): array
    {
        $ids = implode(',', [self::P1, self::P2, self::P3]);
        $rows = $this->pdo->fetchAll(
            "SELECT product_id, candidate_product_id, percent FROM {$this->prefix}sviat__bundle_candidates
             WHERE product_id IN ($ids) OR candidate_product_id IN ($ids) ORDER BY product_id, position"
        );

        return array_map(static fn(array $r): array => [(int) $r['product_id'], (int) $r['candidate_product_id'], (int) $r['percent']], $rows);
    }

    /**
     * Менеджер прибрав з кандидата значення сумісності, з яким він уже не підходить основному.
     * Черга мусить перерахувати й основні, для яких він кандидат, а не лише його власні пропозиції.
     */
    public function testSavedCandidateRemarksItsMains(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs());
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__bundle_dirty");

        $this->pdo->perform(
            "DELETE FROM {$this->prefix}products_features_values WHERE product_id = :p AND value_id = :v",
            ['p' => self::P2, 'v' => $this->values['A']]
        );
        $this->extender->markProductDirty(null, (object) ['id' => self::P2]);
        $this->assertSame([self::P1, self::P2], $this->dirty());

        $this->rebuilder->rebuildDirty();
        $this->assertSame([], $this->pairs(), 'P2 {B,C} уже не покриває значення P1 {A,B}');
    }

    /**
     * «Лише дешевші»: кандидат, усі варіанти якого дорожчі за найдорожчий варіант основного,
     * не пройде живої перевірки ніколи, тож місця серед збережених не займає. Товар без ціни
     * лишається: його перевірить показ.
     */
    public function testCheaperOnlyDropsCandidatesThatCanNeverPass(): void
    {
        $this->rule(['main_kind_value_ids' => [$this->values['seal']]], 'filter', 15);
        $this->variant(self::P1, 100);
        $this->variant(self::P1, 300);
        $this->variant(self::P2, 400);
        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';

        $this->rebuilder->rebuildAll();
        $this->assertSame([], $this->pairs(), 'P2 від 400 дорожчий за P1 до 300');

        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '0';
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs(), 'контроль: без «лише дешевших» — кандидат');

        $this->stored[BundleSettings::PREFIX . 'cheaper_only'] = '1';
        $this->variant(self::P2, 250);
        $this->rebuilder->rebuildAll();
        $this->assertSame([[self::P1, self::P2, 15]], $this->pairs(), 'варіант P2 за 250 дешевший за 300');
    }

    /** @return int[] */
    private function dirty(): array
    {
        return array_map(intval(...), $this->pdo->fetchCol(
            "SELECT product_id FROM {$this->prefix}sviat__bundle_dirty ORDER BY product_id"
        ));
    }

    private function feature(string $name): int
    {
        $this->pdo->perform("INSERT INTO {$this->prefix}features (name) VALUES (:name)", ['name' => $name]);

        return (int) $this->pdo->lastInsertId();
    }

    private function value(int $feature, string $value): int
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}features_values (feature_id, value, translit) VALUES (:f, :v, :v)",
            ['f' => $feature, 'v' => $value]
        );

        return (int) $this->pdo->lastInsertId();
    }

    private function category(int $id, int $parent): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}categories (id, parent_id, name, name_h1, meta_title, meta_keywords, meta_description, url, image, external_id, auto_meta_title, auto_meta_keywords, auto_meta_desc)
             VALUES (:id, :parent, 'bundle-test', '', '', '', '', :url, '', '', '', '', '')",
            ['id' => $id, 'parent' => $parent, 'url' => 'bundle-test-' . $id]
        );
    }

    /** @param string[] $models */
    private function product(int $id, string $kind, array $models): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products (id, url, brand_id, name, visible, meta_title, meta_keywords, meta_description, external_id, main_category_id)
             VALUES (:id, :url, :brand, 'bundle-test', 1, '', '', '', '', :cat)",
            ['id' => $id, 'url' => 'bundle-test-' . $id, 'brand' => self::BRAND, 'cat' => self::CHILD_CATEGORY]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products_categories (product_id, category_id, position) VALUES (:p, :c, 0)",
            ['p' => $id, 'c' => self::CHILD_CATEGORY]
        );
        foreach ([$kind, ...$models] as $value) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}products_features_values (product_id, value_id) VALUES (:p, :v)",
                ['p' => $id, 'v' => $this->values[$value]]
            );
        }
    }

    private function variant(int $productId, float $price): void
    {
        $currency = (int) $this->pdo->fetchValue("SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1");
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id) VALUES (:p, '', :price, 5, 0, :c)",
            ['p' => $productId, 'price' => $price, 'c' => $currency]
        );
    }

    /** @param array<string, int[]> $conditions */
    private function rule(array $conditions, string $offerKind, int $percent): int
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__bundle_rules (name, main_category_ids, main_brand_ids, main_kind_value_ids, offer_kind_value_ids, percent, universal, enabled, position)
             VALUES ('bundle-test', :cats, :brands, :kinds, :offer, :percent, 0, 1, 0)",
            [
                'cats' => json_encode($conditions['main_category_ids'] ?? []),
                'brands' => json_encode($conditions['main_brand_ids'] ?? []),
                'kinds' => json_encode($conditions['main_kind_value_ids'] ?? []),
                'offer' => json_encode([$this->values[$offerKind]]),
                'percent' => $percent,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }
}

/** Справжня база, що «ковтає» запит із $marker, як Database::query на помилці SQL. */
class FailingDatabase extends Database
{
    public function __construct(private readonly Database $real, private readonly string $marker)
    {
    }

    public function __destruct()
    {
    }

    public function query($query, $debug = false)
    {
        return str_contains((string) $query->getStatement(), $this->marker) ? false : $this->real->query($query, $debug);
    }

    public function results($field = null, $mapped = null)
    {
        return $this->real->results($field, $mapped);
    }
}

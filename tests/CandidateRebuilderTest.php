<?php

namespace Modules\Sviat\BundleDeals;

use Aura\Sql\ExtendedPdo;
use Aura\SqlQuery\QueryFactory as AuraQueryFactory;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\Delete;
use Okay\Core\QueryFactory\Select;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateRebuilder;
use Okay\Modules\Sviat\BundleDeals\Services\CatalogSnapshot;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/** Збої перерахунку без бази: запити — заглушки, що падають чи чекають там, де треба. */
class CandidateRebuilderTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $stored = [];
    private BundleSettings $settings;
    private int $deletes = 0;
    private int $lockGot = 1;
    private int $lockDelayMicros = 0;
    private bool $selectFails = false;
    private bool $catalogFails = false;

    protected function setUp(): void
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->stored[$name] ?? null);
        $settings->method('set')->willReturnCallback(function ($name, $value): void {
            $this->stored[$name] = $value;
        });
        $this->settings = new BundleSettings($settings);
    }

    /** Помилку SELECT Database ковтає й віддає порожньо; знімок мусить упасти, а не прочитати «каталог порожній». */
    public function testSnapshotThrowsWhenCatalogQueryFails(): void
    {
        $this->catalogFails = true;

        $this->expectException(RuntimeException::class);
        $this->snapshot()->load(4, 5);
    }

    /** Контроль до попереднього: справний запит без рядків — не помилка. */
    public function testSnapshotOfEmptyCatalogLoads(): void
    {
        $snapshot = $this->snapshot();
        $snapshot->load(4, 5);

        $this->assertSame([], $snapshot->productIds());
    }

    public function testFailedCatalogReadKeepsStoredCandidates(): void
    {
        $this->stored[BundleSettings::PREFIX . 'model_feature_id'] = '4';
        $this->catalogFails = true;

        try {
            $this->rebuilder()->rebuildAll();
            $this->fail('збій читання каталогу мав дійти до планувальника');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->deletes, 'жодного DELETE з таблиці кандидатів');
    }

    public function testPendingFlagSurvivesFailedQueueRead(): void
    {
        $this->settings->markFullRebuildPending();
        $this->selectFails = true;

        try {
            $this->rebuilder()->rebuildDirty();
            $this->fail('збій читання черги мав дійти до планувальника');
        } catch (RuntimeException) {
        }

        $this->assertTrue($this->settings->fullRebuildPending());
    }

    /** Кнопка в адмінці: перерахунок каталогу довший за max_execution_time FPM, а його фатал не Throwable. */
    public function testRebuildNowLiftsTimeLimitAndSurvivesDisconnect(): void
    {
        $previousLimit = (int) ini_get('max_execution_time');
        $previousAbort = ignore_user_abort(false);
        set_time_limit(30);
        $this->lockGot = 0;

        try {
            $this->assertNull($this->rebuilder()->rebuildAllNow());
            $this->assertSame('0', ini_get('max_execution_time'));
            $this->assertSame(1, ignore_user_abort());
        } finally {
            set_time_limit($previousLimit);
            ignore_user_abort((bool) $previousAbort);
        }
    }

    public function testRebuildSecondsExcludeLockWait(): void
    {
        $this->lockDelayMicros = 300_000;

        $result = $this->rebuilder()->rebuildAll();

        $this->assertLessThan(0.3, $result['seconds']);
        $this->assertLessThan(0.3, $this->settings->lastRebuild()['seconds'] ?? 1.0);
    }

    private function rebuilder(): CandidateRebuilder
    {
        return new CandidateRebuilder(
            $this->queryFactory(),
            $this->createStub(ExtendedPdo::class),
            new BundleRules($this->createStub(EntityFactory::class)),
            $this->settings,
            new CandidateMatcher(),
            $this->snapshot(),
            $this->database(),
        );
    }

    private function snapshot(): CatalogSnapshot
    {
        return new CatalogSnapshot($this->realSelects(), $this->database());
    }

    private function database(): Database
    {
        $fails = fn(): bool => $this->catalogFails;
        // Підклас, а не заглушка PHPUnit: деструктор Database від'єднує PDO, якого тут немає.
        return new class ($fails) extends Database {
            public function __construct(private readonly \Closure $fails)
            {
            }

            public function __destruct()
            {
            }

            public function query($query, $debug = false): bool
            {
                return !($this->fails)();
            }

            public function results($field = null, $mapped = null): array
            {
                return [];
            }
        };
    }

    /** QueryFactory, що будує справжні запити Aura, але без з'єднання з базою. */
    private function realSelects(): QueryFactory
    {
        $aura = new AuraQueryFactory('mysql');
        $queryFactory = $this->createStub(QueryFactory::class);
        $queryFactory->method('newSelect')->willReturnCallback(static function () use ($aura): Select {
            $select = new ReflectionClass(Select::class)->newInstanceWithoutConstructor();
            new \ReflectionProperty(Select::class, 'queryObject')->setValue($select, $aura->newSelect());

            return $select;
        });

        return $queryFactory;
    }

    private function queryFactory(): QueryFactory
    {
        $queryFactory = $this->createStub(QueryFactory::class);
        $queryFactory->method('newSelect')->willReturnCallback(function (): Select {
            if ($this->selectFails) {
                throw new RuntimeException('збій SELECT');
            }
            $select = $this->createStub(Select::class);
            foreach (['cols', 'from', 'where', 'orderBy', 'limit', 'distinct', 'bindValue', 'join', 'groupBy', 'forUpdate'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->method('results')->willReturn([]);

            return $select;
        });
        $queryFactory->method('newDelete')->willReturnCallback(function (): Delete {
            $this->deletes++;
            $delete = $this->createStub(Delete::class);
            foreach (['from', 'where', 'bindValue', 'execute'] as $method) {
                $delete->method($method)->willReturnSelf();
            }

            return $delete;
        });
        $queryFactory->method('newSqlQuery')->willReturnCallback(function (): SqlQuery {
            $query = $this->createStub(SqlQuery::class);
            $query->method('setStatement')->willReturnSelf();
            $query->method('bindValues')->willReturnSelf();
            $query->method('execute')->willReturnSelf();
            $query->method('result')->willReturnCallback(function (): int {
                usleep($this->lockDelayMicros);

                return $this->lockGot;
            });

            return $query;
        });

        return $queryFactory;
    }
}

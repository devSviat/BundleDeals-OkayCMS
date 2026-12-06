<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Database;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\Delete;
use Okay\Core\QueryFactory\Insert;
use Okay\Core\QueryFactory\Select;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Init\Init;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\AutoConfig;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;
use RuntimeException;

/**
 * Наповнює таблицю кандидатів у фоні: увесь каталог (щоночі або за прапорцем після зміни
 * правил) чи лише товари з черги «брудних» (збережені в адмінці).
 */
final readonly class CandidateRebuilder
{
    private const int INSERT_CHUNK = 1000;
    private const int DELETE_CHUNK = 1000;
    private const string LOCK = '.sviat_bundle_rebuild';
    // Нічний перерахунок і черга о 03:30 стартують разом: повний чекає, поки черга закінчить.
    private const int FULL_LOCK_WAIT = 600;

    public function __construct(
        private QueryFactory $queryFactory,
        private ExtendedPdo $pdo,
        private BundleRules $rules,
        private BundleSettings $settings,
        private CandidateMatcher $matcher,
        private CatalogSnapshot $snapshot,
        private Database $database,
    ) {
    }

    /** @return array{products:int,candidates:int,seconds:float} */
    public function rebuildAll(): array
    {
        $result = $this->fullRebuild(self::FULL_LOCK_WAIT);
        if ($result === null) {
            // Не дочекалися — повторить найближчий запуск черги.
            $this->settings->markFullRebuildPending();
            $result = ['products' => 0, 'candidates' => 0, 'seconds' => 0.0];
        }

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Повний перерахунок із кнопки в адмінці: не чекає, якщо вже йде фонова задача,
     * бо запит адмінки висів би до її кінця.
     *
     * @return ?array{products:int,candidates:int,seconds:float} null — зайнято іншим перерахунком
     */
    public function rebuildAllNow(): ?array
    {
        // Каталог рахується довше за max_execution_time FPM, а фатал за часом не Throwable:
        // прапорець нижче не повернувся б. Закрита вкладка теж не має обірвати перерахунок.
        set_time_limit(0);
        ignore_user_abort(true);
        $wasPending = $this->settings->fullRebuildPending();
        // Цей перерахунок уже врахує зміни правил, тож фоновий повтор не потрібен.
        $this->settings->clearFullRebuildPending();
        try {
            $result = $this->fullRebuild(0);
        } catch (\Throwable $e) {
            if ($wasPending) {
                $this->settings->markFullRebuildPending();
            }
            throw $e;
        }
        if ($result === null && $wasPending) {
            $this->settings->markFullRebuildPending();
        }

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @return ?array{products:int,candidates:int,seconds:float} null — блокування не отримано */
    private function fullRebuild(int $lockWait): ?array
    {
        $result = ['products' => 0, 'candidates' => 0, 'seconds' => 0.0];

        if (!$this->lock($lockWait)) {
            return null;
        }
        // Після блокування: в адмінці показуємо тривалість самого перерахунку, без очікування черги.
        $started = microtime(true);

        try {
            $modelFeatureId = $this->settings->modelFeatureId();
            $productIds = [];
            $rows = [];
            // Без властивості сумісності модуль нічого не пропонує, тож лишається порожня таблиця.
            if ($modelFeatureId !== null) {
                $this->snapshot->load($modelFeatureId, $this->settings->kindFeatureId());
                $productIds = $this->snapshot->productIds();
                $rows = $this->rowsFor($productIds, $this->rules->enabled(), $this->settings->autoConfig());
            }
            // Уся таблиця в одній транзакції: збій лишає попередні пропозиції цілими, а вітрина до
            // коміту читає старі рядки (MVCC). На 17 тис. рядків запис триває близько 0,4 с.
            $this->atomically(function () use ($rows): void {
                $this->run($this->queryFactory->newDelete()->from(BundleCandidatesEntity::getTable()));
                $this->insert($rows);
                $this->dropInactiveRules();
            });
            $result['candidates'] = count($rows);
        } finally {
            $this->unlock();
        }

        $result['products'] = count($productIds);
        $result['seconds'] = round(microtime(true) - $started, 2);
        $this->settings->setLastRebuild(['at' => date('Y-m-d H:i:s')] + $result);

        return $result;
    }

    /**
     * Перераховує товари з черги «брудних» і прибирає їх із черги. Якщо після зміни правил
     * чи налаштувань стоїть прапорець — замість черги перераховує весь каталог.
     *
     * @return int скільки основних товарів перераховано
     */
    public function rebuildDirty(int $max = 200): int
    {
        if ($this->settings->fullRebuildPending()) {
            // Черга — до зняття прапорця: збій її читання лишає прапорець на наступний запуск.
            $queued = $this->dirtyIds(PHP_INT_MAX);
            // Знімаємо до перерахунку: зміна правил під час нього знову поставить прапорець.
            $this->settings->clearFullRebuildPending();
            try {
                $done = $this->rebuildAll()['products'];
            } catch (\Throwable $e) {
                // Інакше зміна правил лишилася б незастосованою аж до нічного запуску.
                $this->settings->markFullRebuildPending();
                throw $e;
            }
            if (!$this->settings->fullRebuildPending()) {
                $this->forget($queued);
            }

            return ExtenderFacade::execute(__METHOD__, $done, func_get_args());
        }

        $ids = $this->dirtyIds($max);
        if ($ids === [] || !$this->lock(0)) {
            return ExtenderFacade::execute(__METHOD__, 0, func_get_args());
        }

        try {
            $modelFeatureId = $this->settings->modelFeatureId();
            if ($modelFeatureId === null) {
                $this->write($ids, []);
            } else {
                $this->snapshot->load($modelFeatureId, $this->settings->kindFeatureId());
                $this->write($ids, $this->rowsFor($ids, $this->rules->enabled(), $this->settings->autoConfig()));
            }
            $this->forget($ids);
        } finally {
            $this->unlock();
        }

        return ExtenderFacade::execute(__METHOD__, count($ids), func_get_args());
    }

    /**
     * Нові рядки цих основних товарів; прихований чи видалений товар рядків не має.
     *
     * @param int[] $productIds
     * @param Rule[] $rules
     * @return list<array<string, int|null>>
     */
    private function rowsFor(array $productIds, array $rules, AutoConfig $auto): array
    {
        $rows = [];
        $cheaperOnly = $this->settings->cheaperOnly();
        foreach ($productIds as $productId) {
            $main = $this->snapshot->main($productId);
            if ($main === null) {
                continue;
            }
            $pool = $this->snapshot->poolFor($productId, $rules);
            // Інакше дорожчі займали б місця збережених, а показ відкидав би їх щоразу. Наявність — лише наживо.
            if ($cheaperOnly) {
                $mainPrices = $this->snapshot->priceRange($productId);
                $pool = array_values(array_filter(
                    $pool,
                    fn(CandidateProduct $candidate): bool => CheaperOnly::canEverHold($this->snapshot->priceRange($candidate->id), $mainPrices)
                ));
            }
            foreach ($this->matcher->match($main, $pool, $rules, $auto, BundleCandidatesEntity::PER_PRODUCT) as $found) {
                $rows[] = [
                    'product_id' => $productId,
                    'candidate_product_id' => $found->candidateId,
                    'rule_id' => $found->ruleId,
                    'percent' => $found->percent,
                    'position' => $found->position,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param int[] $productIds
     * @param list<array<string, int|null>> $rows
     */
    private function write(array $productIds, array $rows): void
    {
        // Сторінка товару не бачить порожніх кандидатів між DELETE та INSERT.
        $this->atomically(function () use ($productIds, $rows): void {
            $this->run($this->queryFactory->newDelete()
                ->from(BundleCandidatesEntity::getTable())
                ->where('product_id IN (:ids)')
                ->bindValue('ids', $productIds));
            $this->insert($rows);
            $this->dropInactiveRules();
        });
    }

    /**
     * Правила читаються на початку, а запис іде за секунди: правило, вимкнене чи видалене між цим,
     * інакше повернуло б свої рядки до наступного запуску. FOR UPDATE читає останній закомічений стан
     * правил, а не знімок транзакції, і тримає його до коміту.
     *
     * DELETE лише за id правил, що справді лишились у таблиці: «NOT IN увімкнених» блокує межові
     * рядки індексу rule_id до коміту, і видалення правила в адмінці чекало б на перерахунок.
     * Знімок кандидатів тут свіжий: перший неблокувальний читач у транзакції, а інші перерахунки
     * чекають на блокування перерахунку.
     */
    private function dropInactiveRules(): void
    {
        $enabled = $this->ids($this->queryFactory->newSelect()
            ->cols(['id'])
            ->from(BundleRulesEntity::getTable())
            ->where('enabled = 1')
            ->forUpdate(), 'id');
        $stored = $this->ids($this->queryFactory->newSelect()
            ->distinct()
            ->cols(['rule_id'])
            ->from(BundleCandidatesEntity::getTable())
            ->where('rule_id IS NOT NULL'), 'rule_id');
        $inactive = array_values(array_diff($stored, $enabled));
        if ($inactive === []) {
            return;
        }
        $this->run($this->queryFactory->newDelete()
            ->from(BundleCandidatesEntity::getTable())
            ->where('rule_id IN (:inactive_rules)')
            ->bindValue('inactive_rules', $inactive));
    }

    /** @param list<array<string, int|null>> $rows */
    private function insert(array $rows): void
    {
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $this->run($this->queryFactory->newInsert()
                ->into(BundleCandidatesEntity::getTable())
                ->addRows($chunk));
        }
    }

    /** @return int[] */
    private function dirtyIds(int $max): array
    {
        $select = $this->queryFactory->newSelect()
            ->cols(['product_id'])
            ->from('__' . Init::DIRTY_TABLE)
            ->orderBy(['product_id']);
        if ($max < PHP_INT_MAX) {
            $select->limit($max);
        }

        return array_map(intval(...), (array) $select->results('product_id'));
    }

    /** @param int[] $ids */
    private function forget(array $ids): void
    {
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $this->run($this->queryFactory->newDelete()
                ->from('__' . Init::DIRTY_TABLE)
                ->where('product_id IN (:ids)')
                ->bindValue('ids', $chunk));
        }
    }

    /**
     * Іменоване блокування MariaDB, спільне для обох задач: два перерахунки однієї порції
     * одночасно сперечалися б за унікальний ключ пари. Ім'я з назвою бази — сервер може бути спільним.
     */
    private function lock(int $waitSeconds): bool
    {
        return (int) $this->queryFactory->newSqlQuery()
            ->setStatement('SELECT GET_LOCK(CONCAT(DATABASE(), :name), :wait) AS got')
            ->bindValues(['name' => self::LOCK, 'wait' => $waitSeconds])
            ->result('got') === 1;
    }

    private function unlock(): void
    {
        $this->queryFactory->newSqlQuery()
            ->setStatement('SELECT RELEASE_LOCK(CONCAT(DATABASE(), :name))')
            ->bindValues(['name' => self::LOCK])
            ->execute();
    }

    /** Database::query() ковтає помилку й повертає false; тут вона має відкотити порцію. */
    /**
     * Database ковтає помилку SQL і віддає порожній результат: «жодного увімкненого правила» стерло б
     * рядки всіх правил, тож помилка зупиняє перерахунок, і запис відкочується.
     *
     * @return int[]
     */
    private function ids(Select $select, string $column): array
    {
        if ($this->database->query($select) === false) {
            throw new RuntimeException('BundleDeals: rebuild query failed, see Okay/log/app-*.log');
        }

        return array_map(intval(...), (array) $this->database->results($column));
    }

    private function run(Delete|Insert $query): void
    {
        if ($query->execute() === false) {
            throw new RuntimeException('BundleDeals: rebuild query failed, see Okay/log/app-*.log');
        }
    }

    /**
     * Точка збереження замість власної транзакції, якщо зовнішня вже відкрита
     * (тест у транзакції, що відкочується): вкладений beginTransaction() PDO не дозволяє.
     */
    private function atomically(callable $work): void
    {
        $nested = $this->pdo->inTransaction();
        $nested ? $this->pdo->exec('SAVEPOINT sviat_bundle_batch') : $this->pdo->beginTransaction();
        try {
            $work();
        } catch (\Throwable $e) {
            if ($nested) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT sviat_bundle_batch');
            } else {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $nested ? $this->pdo->exec('RELEASE SAVEPOINT sviat_bundle_batch') : $this->pdo->commit();
    }
}

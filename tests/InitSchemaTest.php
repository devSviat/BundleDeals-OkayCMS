<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\Modules\EntityField;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Init\Init;
use PHPUnit\Framework\TestCase;

/** Схема лише на встановлення: модуль 1.0.0 ще ніде не встановлено, update_* немає. */
class InitSchemaTest extends TestCase
{
    /**
     * Перерахунок (dropInactiveRules) і видалення правила (deleteByRules) видаляють рядки за rule_id:
     * без індексу DELETE сканує таблицю й блокує всі її рядки до коміту.
     */
    public function testCandidatesAreIndexedByRule(): void
    {
        $indexes = $this->indexes(BundleCandidatesEntity::class);

        $this->assertSame([EntityField::INDEX], $indexes['rule_id']);
        $this->assertSame([EntityField::INDEX_UNIQUE], $indexes['product_id']);
        $this->assertSame([EntityField::INDEX], $indexes['candidate_product_id']);
    }

    public function testNoUpgradeMethods(): void
    {
        $methods = array_map(static fn(\ReflectionMethod $m): string => $m->getName(), new \ReflectionClass(Init::class)->getMethods());

        $this->assertSame([], array_values(array_filter($methods, static fn(string $m): bool => str_starts_with($m, 'update_'))));
    }

    /** @return array<string, list<string>> поле → типи індексів */
    private function indexes(string $entityClass): array
    {
        $init = new class extends Init {
            /** @var array<string, list<EntityField>> */
            public array $tables = [];

            public function __construct()
            {
            }

            protected function existingTables(): array
            {
                return [];
            }

            protected function setBackendMainController($className)
            {
            }

            protected function migrateEntityTable($entityClassName, array $fields)
            {
                $this->tables[$entityClassName] = $fields;
            }

            protected function migrateCustomTable($tableName, array $fields)
            {
            }
        };
        $init->install();

        $indexes = [];
        foreach ($init->tables[$entityClass] as $field) {
            $indexes[$field->getName()] = array_keys($field->getIndexes());
        }

        return $indexes;
    }
}

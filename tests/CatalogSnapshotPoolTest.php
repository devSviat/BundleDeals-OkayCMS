<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\CatalogSnapshot;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Пул кандидатів зі знімка в пам'яті, без бази: перетин груп значень сумісності. */
class CatalogSnapshotPoolTest extends TestCase
{
    public function testPoolHasOnlyProductsWithAllValuesOfMain(): void
    {
        $snapshot = $this->snapshot(
            models: [1 => [10, 20], 2 => [10], 3 => [10, 20, 30], 4 => [20]],
            groups: [10 => [1, 2, 3], 20 => [1, 3, 4], 30 => [3]],
        );

        $this->assertSame([3], $this->poolIds($snapshot, 1));
    }

    public function testSingleValueGivesWholeGroupWithoutMain(): void
    {
        $snapshot = $this->snapshot(models: [1 => [10], 2 => [10], 3 => [10]], groups: [10 => [1, 2, 3]]);

        $this->assertSame([2, 3], $this->poolIds($snapshot, 1));
    }

    public function testValueWithoutGroupGivesEmptyPool(): void
    {
        $snapshot = $this->snapshot(models: [1 => [10, 99], 2 => [10]], groups: [10 => [1, 2]]);

        $this->assertSame([], $this->poolIds($snapshot, 1));
    }

    public function testMainMissingFromItsGroupStillIntersects(): void
    {
        $snapshot = $this->snapshot(models: [1 => [10, 20], 2 => [10, 20], 3 => [10, 20]], groups: [10 => [2, 3], 20 => [1, 2, 3]]);

        $this->assertSame([2, 3], $this->poolIds($snapshot, 1));
    }

    public function testProductWithoutValuesOrOutsideSnapshotHasNoPool(): void
    {
        $snapshot = $this->snapshot(models: [2 => [10]], groups: [10 => [2]], extra: [1]);

        $this->assertSame([], $this->poolIds($snapshot, 1));
        $this->assertSame([], $this->poolIds($snapshot, 77));
    }

    /** @return int[] */
    private function poolIds(CatalogSnapshot $snapshot, int $productId): array
    {
        return array_map(static fn(CandidateProduct $candidate): int => $candidate->id, $snapshot->poolFor($productId));
    }

    /**
     * @param array<int, int[]> $models товар → значення сумісності
     * @param array<int, int[]> $groups значення → товари
     * @param int[] $extra товари без значень
     */
    private function snapshot(array $models, array $groups, array $extra = []): CatalogSnapshot
    {
        $reflection = new ReflectionClass(CatalogSnapshot::class);
        $snapshot = $reflection->newInstanceWithoutConstructor();
        $ids = array_unique([...array_keys($models), ...$extra]);
        $reflection->getProperty('brands')->setValue($snapshot, array_fill_keys($ids, 1));
        $reflection->getProperty('models')->setValue($snapshot, array_map(static fn(array $values): string => pack('N*', ...$values), $models));
        $reflection->getProperty('byModel')->setValue($snapshot, array_map(static fn(array $products): string => pack('N*', ...$products), $groups));

        return $snapshot;
    }
}

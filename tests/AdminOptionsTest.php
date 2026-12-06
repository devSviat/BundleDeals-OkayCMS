<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Sviat\BundleDeals\Backend\AdminOptions;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use PHPUnit\Framework\TestCase;

class AdminOptionsTest extends TestCase
{
    /**
     * Збереження налаштувань перевіряє вибрані властивості за цим списком: властивість поза ним
     * мовчки скинулася б на «не вибрано».
     */
    public function testFeatureListHasNoCap(): void
    {
        $features = new \ReflectionClass(FeaturesTable::class)->newInstanceWithoutConstructor();
        $features->total = 1500;
        $entityFactory = $this->createStub(EntityFactory::class);
        $entityFactory->method('get')->willReturn($features);
        $options = new AdminOptions($entityFactory, new BundleSettings($this->createStub(Settings::class)));

        $loaded = $options->load(['features']);

        $this->assertCount(1500, $loaded['features']);
        $this->assertArrayHasKey(1500, $loaded['features']);
    }
}

/** Таблиця властивостей, що, як Entity::find, віддає не більше 'limit' рядків. */
class FeaturesTable extends FeaturesEntity
{
    public int $total = 0;

    public function find(array $filter = [])
    {
        $count = isset($filter['limit']) ? min($this->total, (int) $filter['limit']) : $this->total;
        $rows = [];
        for ($id = 1; $id <= $count; $id++) {
            $rows[] = (object) ['id' => $id, 'name' => 'Властивість ' . $id];
        }

        return $rows;
    }
}

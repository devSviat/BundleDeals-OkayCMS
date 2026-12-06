<?php

namespace Modules\Sviat\BundleDeals;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Modules\Sviat\BundleDeals\Backend\BundleReport;
use PHPUnit\Framework\TestCase;

/**
 * Звіт рахує лише виконані замовлення (closed = 1), як продажі в CatalogSnapshot: скасовані й
 * неоплачені не роздувають ні кількості, ні суми. Фікстури в транзакції, що відкочується.
 */
class BundleReportDatabaseTest extends TestCase
{
    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->prefix = (string) ServiceLocator::getInstance()->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__bundle_order_lines LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць BundleDeals: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);
        $this->pdo->beginTransaction();
        $this->inTransaction = true;
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
    }

    public function testCountsCompletedOrdersOnly(): void
    {
        $before = $this->report()['periods'][30];

        $this->orderWithBundleLine(closed: true, price: 342, undiscounted: 380);
        $this->orderWithBundleLine(closed: false, price: 900, undiscounted: 1000);

        $after = $this->report()['periods'][30];
        $this->assertSame(1, $after->orders - $before->orders);
        $this->assertSame(1, $after->lines - $before->lines);
        $this->assertEqualsWithDelta(342.0, $after->total - $before->total, 0.001);
        $this->assertEqualsWithDelta(38.0, $after->discount - $before->discount, 0.001);
    }

    private function report(): array
    {
        return new BundleReport(ServiceLocator::getInstance()->getService(QueryFactory::class))->build();
    }

    private function orderWithBundleLine(bool $closed, float $price, float $undiscounted): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}orders (name, email, url, analytics_sent, date, closed) VALUES ('bundle-test', '', :url, 1, NOW(), :closed)",
            ['url' => 'bundle-report-test-' . bin2hex(random_bytes(6)), 'closed' => (int) $closed]
        );
        $orderId = (int) $this->pdo->lastInsertId();
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}purchases (order_id, product_id, variant_id, undiscounted_price, price, amount) VALUES (:o, 0, 0, :u, :p, 1)",
            ['o' => $orderId, 'u' => $undiscounted, 'p' => $price]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__bundle_order_lines (order_id, purchase_id, main_product_id, rule_id, percent) VALUES (:o, :pu, 1, NULL, 10)",
            ['o' => $orderId, 'pu' => (int) $this->pdo->lastInsertId()]
        );
    }
}

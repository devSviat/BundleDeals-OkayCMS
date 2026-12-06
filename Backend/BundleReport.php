<?php

namespace Okay\Modules\Sviat\BundleDeals\Backend;

use Okay\Core\QueryFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleOrderLinesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;

/**
 * Звіт на вкладці налаштувань: замовлення з позиціями, доданими через «Разом дешевше». Агрегати
 * з кількох таблиць, тож SQL, а не фільтри Entity. Лише закриті замовлення (closed = 1), як
 * продажі в CatalogSnapshot. Ядро ставить closed = 1 у статусі зі списанням товарів (is_close) і
 * знімає в статусі без нього, тож скасовані не рахуються, поки їхній статус товарів не списує.
 * Оплата не перевіряється.
 */
final readonly class BundleReport
{
    private const array PERIODS = [30, 90];

    public function __construct(private QueryFactory $queryFactory)
    {
    }

    /**
     * За останні 30 і 90 днів, і за правилами — за 90. percent у таблиці — відсоток правила, а не
     * фактична частка знижки при частковому покритті.
     *
     * @return array{periods: array<int, object>, rules: object[]}
     */
    public function build(): array
    {
        $periods = [];
        foreach (self::PERIODS as $days) {
            $row = $this->queryFactory->newSelect()
                ->cols([
                    'COUNT(DISTINCT bol.order_id) AS orders',
                    'COUNT(*) AS lines',
                    'COALESCE(SUM(pu.price * pu.amount), 0) AS total',
                    'COALESCE(SUM((pu.undiscounted_price - pu.price) * pu.amount), 0) AS discount',
                ])
                ->from(BundleOrderLinesEntity::getTable() . ' AS bol')
                ->join('INNER', '__orders AS o', 'o.id = bol.order_id AND o.closed = 1')
                ->join('INNER', '__purchases AS pu', 'pu.id = bol.purchase_id')
                ->where('o.date >= :since')
                ->bindValue('since', self::since($days))
                ->result();
            $periods[$days] = (object) [
                'days' => $days,
                'orders' => (int) ($row->orders ?? 0),
                'lines' => (int) ($row->lines ?? 0),
                'total' => (float) ($row->total ?? 0),
                'discount' => (float) ($row->discount ?? 0),
            ];
        }

        $byRule = [];
        foreach ($this->queryFactory->newSelect()
            ->cols([
                'bol.rule_id',
                'bol.percent',
                'br.name AS rule_name',
                'COUNT(DISTINCT bol.order_id) AS orders',
                'COALESCE(SUM(pu.price * pu.amount), 0) AS total',
            ])
            ->from(BundleOrderLinesEntity::getTable() . ' AS bol')
            ->join('INNER', '__orders AS o', 'o.id = bol.order_id AND o.closed = 1')
            ->join('INNER', '__purchases AS pu', 'pu.id = bol.purchase_id')
            ->join('LEFT', BundleRulesEntity::getTable() . ' AS br', 'br.id = bol.rule_id')
            ->where('o.date >= :since')
            ->bindValue('since', self::since(max(self::PERIODS)))
            ->groupBy(['bol.rule_id', 'bol.percent', 'br.name'])
            ->orderBy(['orders DESC'])
            ->results() as $row) {
            $byRule[] = (object) [
                'rule_id' => $row->rule_id === null ? null : (int) $row->rule_id,
                'rule_name' => $row->rule_name === null ? null : (string) $row->rule_name,
                'percent' => (int) $row->percent,
                'orders' => (int) $row->orders,
                'total' => (float) $row->total,
            ];
        }

        return ['periods' => $periods, 'rules' => $byRule];
    }

    private static function since(int $days): string
    {
        return new \DateTimeImmutable('-' . $days . ' days')->format('Y-m-d H:i:s');
    }
}

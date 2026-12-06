<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

/**
 * Які позиції кошика отримують знижку набору. Лише дані кошика й пари з таблиці кандидатів,
 * без запитів: окремого стану «набору» немає, тож прибраний основний товар прибирає знижку сам.
 */
final class BundlePairing
{
    /**
     * Строго по парах (рішення власника 06.12): кожен основний покриває стільки одиниць кандидата,
     * скільки його самого в кошику, зі своїм відсотком. Одиниці кандидата розподіляються від
     * найбільшого відсотка; при рівних — спершу основний з меншим id.
     *
     * @param array<int, array{amount:int, unitPrice:float, eligible:bool}> $lines товар → його живі
     *        позиції в кошику (видимий, у наявності, з ціною). Прихованих тут немає зовсім: вони ні
     *        знижки не отримують, ні інших не покривають. eligible=false — живий, але знижки набору
     *        не отримує (позиція з акцією Promo); такий товар основним лишається.
     * @param list<array{main:int, candidate:int, percent:int, ruleId:?int}> $pairs рядки таблиці кандидатів
     * @return array<int, list<array{mainId:int, percent:int, units:int, ruleId:?int}>> кандидат →
     *         покриття від його основних, від найбільшого відсотка
     */
    public static function compute(array $lines, array $pairs): array
    {
        /** @var array<int, array<int, array{percent:int, ruleId:?int}>> $mainsOf кандидат → основний → пара */
        $mainsOf = [];
        foreach ($pairs as $pair) {
            $main = $pair['main'];
            $candidate = $pair['candidate'];
            if ($pair['percent'] <= 0 || $main === $candidate || !isset($lines[$main], $lines[$candidate])) {
                continue;
            }
            if ($lines[$candidate]['eligible']) {
                $mainsOf[$candidate][$main] = ['percent' => $pair['percent'], 'ruleId' => $pair['ruleId']];
            }
        }
        $mainsOf = self::withoutCycles($mainsOf, $lines);
        ksort($mainsOf);

        $result = [];
        foreach ($mainsOf as $candidate => $mains) {
            uksort($mains, static fn(int $a, int $b): int => [$mains[$b]['percent'], $a] <=> [$mains[$a]['percent'], $b]);

            $left = $lines[$candidate]['amount'];
            $covers = [];
            foreach ($mains as $main => $pair) {
                if ($left <= 0) {
                    break;
                }
                $units = min($left, $lines[$main]['amount']);
                $left -= $units;
                $covers[] = ['mainId' => $main, 'percent' => $pair['percent'], 'units' => $units, 'ruleId' => $pair['ruleId']];
            }
            if ($covers !== []) {
                $result[$candidate] = $covers;
            }
        }

        return $result;
    }

    /**
     * Знижка лише на доданий товар: у циклі пар (A↔B чи A→B→C→A) хтось лишається основним за
     * повною ціною — найдорожчий, при рівних цінах більший id (у взаємній парі знижку отримує
     * дешевший). Товар без права на знижку (Promo) пар до себе не має, тож цикл з ним уже розірвано
     * і дешевший партнер знижки не втрачає. Після розриву перевіряємо знову: всередині компоненти
     * міг лишитися менший цикл.
     *
     * @param array<int, array<int, array{percent:int, ruleId:?int}>> $mainsOf кандидат → основний → пара
     * @param array<int, array{amount:int, unitPrice:float, eligible:bool}> $lines
     * @return array<int, array<int, array{percent:int, ruleId:?int}>>
     */
    private static function withoutCycles(array $mainsOf, array $lines): array
    {
        while (true) {
            $cycle = array_find(self::components($mainsOf), fn($component): bool => count($component) > 1);
            if ($cycle === null) {
                return $mainsOf;
            }

            usort($cycle, static fn(int $a, int $b): int => [$lines[$b]['unitPrice'], $b] <=> [$lines[$a]['unitPrice'], $a]);
            $anchor = $cycle[0];
            $mainsOf[$anchor] = array_diff_key($mainsOf[$anchor] ?? [], array_flip($cycle));
            if ($mainsOf[$anchor] === []) {
                unset($mainsOf[$anchor]);
            }
        }
    }

    /**
     * Компоненти сильної зв'язності графа «основний → кандидат» (алгоритм Тар'яна). Кошик — кілька
     * товарів, тож рекурсія неглибока.
     *
     * @param array<int, array<int, mixed>> $mainsOf кандидат → основний → …
     * @return list<list<int>>
     */
    private static function components(array $mainsOf): array
    {
        $next = [];
        foreach ($mainsOf as $candidate => $mains) {
            foreach ($mains as $main => $_) {
                $next[$main][] = $candidate;
                $next[$candidate] ??= [];
            }
        }

        $index = [];
        $low = [];
        $stack = [];
        $onStack = [];
        $components = [];
        $counter = 0;
        $visit = static function (int $node) use (&$visit, &$index, &$low, &$stack, &$onStack, &$components, &$counter, $next): void {
            $index[$node] = $low[$node] = $counter++;
            $stack[] = $node;
            $onStack[$node] = true;
            foreach ($next[$node] as $to) {
                if (!isset($index[$to])) {
                    $visit($to);
                    $low[$node] = min($low[$node], $low[$to]);
                } elseif (isset($onStack[$to])) {
                    $low[$node] = min($low[$node], $index[$to]);
                }
            }
            if ($low[$node] === $index[$node]) {
                $component = [];
                do {
                    $member = array_pop($stack);
                    unset($onStack[$member]);
                    $component[] = $member;
                } while ($member !== $node);
                $components[] = $component;
            }
        };
        foreach (array_keys($next) as $node) {
            if (!isset($index[$node])) {
                $visit($node);
            }
        }

        return $components;
    }
}

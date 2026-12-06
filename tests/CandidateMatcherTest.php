<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\AutoConfig;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateMatch;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\MainProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;
use PHPUnit\Framework\TestCase;

class CandidateMatcherTest extends TestCase
{
    private const int KIND_DEVICE = 100;
    private const int KIND_CARE = 200;

    private function main(array $models = [1, 2], int $brand = 5, ?int $kind = self::KIND_DEVICE): MainProduct
    {
        return new MainProduct(1, $brand, [10], $kind, $models);
    }

    private function cand(int $id, array $models, int $brand = 5, ?int $kind = self::KIND_CARE, int $sales = 0, array $cats = [20]): CandidateProduct
    {
        return new CandidateProduct($id, $brand, $cats, $kind, $models, $sales);
    }

    private function rule(int $id, int $percent, int $position = 0, array $offer = [self::KIND_CARE], bool $universal = false, ?int $universalCat = null, array $cats = [], array $brands = [], array $kinds = []): Rule
    {
        return new Rule($id, $cats, $brands, $kinds, $offer, $percent, $universal, $universalCat, $position);
    }

    private function auto(bool $enabled = true, int $percent = 3, array $kinds = [], array $cats = [], array $brands = []): AutoConfig
    {
        return new AutoConfig($enabled, $percent, $kinds, $cats, $brands);
    }

    private function ids(array $matches): array
    {
        return array_map(static fn($m) => $m->candidateId, $matches);
    }

    public function testRuleRequiresFullModelCoverage(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main([1, 2]),
            [$this->cand(2, [1, 2, 3]), $this->cand(3, [1])],
            [$this->rule(1, 10)],
            $this->auto(false),
        );
        $this->assertSame([2], $this->ids($matches));
    }

    public function testFirstRuleWinsPercent(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main(),
            [$this->cand(2, [1, 2])],
            [$this->rule(2, 5, 2), $this->rule(1, 10, 1)],
            $this->auto(false),
        );
        $this->assertCount(1, $matches);
        $this->assertSame(1, $matches[0]->ruleId);
        $this->assertSame(10, $matches[0]->percent);
    }

    public function testUniversalRuleIgnoresModels(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main([]),
            [$this->cand(2, [7]), $this->cand(3, [7], brand: 9)],
            [$this->rule(1, 10, universal: true)],
            $this->auto(false),
        );
        $this->assertSame([2], $this->ids($matches));
    }

    public function testUniversalRuleMatchesByCategory(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main([]),
            [$this->cand(2, [], brand: 9, cats: [77]), $this->cand(3, [], brand: 9, cats: [20])],
            [$this->rule(1, 10, universal: true, universalCat: 77)],
            $this->auto(false),
        );
        $this->assertSame([2], $this->ids($matches));
    }

    /** Товар без бренду (brand_id = 0) з іншим безбрендовим «того самого бренду» не має. */
    public function testNoBrandIsNotSameBrand(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main([1, 2], 0),
            [$this->cand(2, [9], 0)],
            [$this->rule(1, 10, 0, [self::KIND_CARE], true)],
            $this->auto(false),
        );
        $this->assertSame([], $this->ids($matches), 'універсальне правило');

        $matches = new CandidateMatcher()->match($this->main([1, 2], 0), [$this->cand(2, [1, 2], 0)], [], $this->auto());
        $this->assertSame([], $this->ids($matches), 'автопідбір');

        $matches = new CandidateMatcher()->match(
            $this->main([1, 2], 0),
            [$this->cand(2, [9], 0, self::KIND_CARE, 0, [30])],
            [$this->rule(1, 10, 0, [self::KIND_CARE], true, 30)],
            $this->auto(false),
        );
        $this->assertSame([2], $this->ids($matches), 'категорія універсального правила діє й без бренду');
    }

    public function testMainWithoutModelsOnlyUniversal(): void
    {
        $pool = [$this->cand(2, [1]), $this->cand(3, [])];
        $matches = new CandidateMatcher()->match(
            $this->main([]),
            $pool,
            [$this->rule(1, 10), $this->rule(2, 7, 1, universal: true)],
            $this->auto(true),
        );
        $this->assertSame([3, 2], $this->ids($matches));
        $this->assertSame([2, 2], array_map(static fn(CandidateMatch $m): ?int => $m->ruleId, $matches));

        $none = new CandidateMatcher()->match($this->main([]), $pool, [$this->rule(1, 10)], $this->auto(true));
        $this->assertSame([], $none);
    }

    public function testRuleConditionsOnMainProduct(): void
    {
        $pool = [$this->cand(2, [1, 2])];
        $matcher = new CandidateMatcher();
        $auto = $this->auto(false);

        $this->assertCount(1, $matcher->match($this->main(), $pool, [$this->rule(1, 10, cats: [10, 11], brands: [5], kinds: [self::KIND_DEVICE])], $auto));
        $this->assertSame([], $matcher->match($this->main(), $pool, [$this->rule(1, 10, cats: [99])], $auto));
        $this->assertSame([], $matcher->match($this->main(), $pool, [$this->rule(1, 10, brands: [6])], $auto));
        $this->assertSame([], $matcher->match($this->main(), $pool, [$this->rule(1, 10, kinds: [self::KIND_CARE])], $auto));
        $this->assertSame([], $matcher->match($this->main(), $pool, [$this->rule(1, 10, offer: [])], $auto));
    }

    public function testAutoFillsAfterRulesSortedByNarrowness(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main([1]),
            [
                $this->cand(2, [1, 2, 3], kind: 300, sales: 99),
                $this->cand(3, [1], kind: 300, sales: 1),
                $this->cand(4, [1], kind: 300, sales: 5),
                $this->cand(5, [1], kind: 300, sales: 5),
                $this->cand(6, [1, 2], kind: self::KIND_CARE, sales: 0),
            ],
            [$this->rule(1, 10)],
            $this->auto(true, 3),
        );
        $this->assertSame([6, 4, 5, 3, 2], $this->ids($matches));
        $this->assertSame([10, 3, 3, 3, 3], array_map(static fn(CandidateMatch $m): int => $m->percent, $matches));
        $this->assertSame([1, null, null, null, null], array_map(static fn(CandidateMatch $m): ?int => $m->ruleId, $matches));
        $this->assertSame([0, 1, 2, 3, 4], array_map(static fn(CandidateMatch $m): int => $m->position, $matches));
    }

    public function testAutoDisabledAddsNothing(): void
    {
        $this->assertSame([], new CandidateMatcher()->match($this->main(), [$this->cand(2, [1, 2])], [], $this->auto(false)));
    }

    public function testAutoRequiresSameBrandAndCoverage(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main([1, 2]),
            [$this->cand(2, [1, 2], brand: 9), $this->cand(3, [1]), $this->cand(4, [1, 2])],
            [],
            $this->auto(true),
        );
        $this->assertSame([4], $this->ids($matches));
    }

    public function testAutoExclusions(): void
    {
        $pool = [
            $this->cand(2, [1, 2], kind: 300),
            $this->cand(3, [1, 2], kind: 301),
            $this->cand(4, [1, 2], kind: 302, cats: [50]),
            $this->cand(5, [1, 2], kind: 303),
        ];
        $matches = new CandidateMatcher()->match(
            $this->main(),
            $pool,
            [],
            $this->auto(true, 3, kinds: [300], cats: [50]),
        );
        $this->assertSame([3, 5], $this->ids($matches));

        $byBrand = new CandidateMatcher()->match($this->main(), $pool, [], $this->auto(true, 3, brands: [5]));
        $this->assertSame([], $byBrand);
    }

    public function testSameKindAndSelfExcluded(): void
    {
        $self = new CandidateProduct(1, 5, [20], self::KIND_CARE, [1, 2], 0);
        $matches = new CandidateMatcher()->match(
            $this->main(),
            [$self, $this->cand(2, [1, 2], kind: self::KIND_DEVICE), $this->cand(3, [1, 2], kind: null)],
            [$this->rule(1, 10, offer: [self::KIND_DEVICE, self::KIND_CARE])],
            $this->auto(true),
        );
        $this->assertSame([3], $this->ids($matches));
    }

    public function testNullKindOfMainDoesNotExcludeNullKindCandidates(): void
    {
        $matches = new CandidateMatcher()->match(
            $this->main(kind: null),
            [$this->cand(2, [1, 2], kind: null)],
            [],
            $this->auto(true),
        );
        $this->assertSame([2], $this->ids($matches));
    }

    public function testLimitTen(): void
    {
        $pool = [];
        for ($i = 2; $i <= 20; $i++) {
            $pool[] = $this->cand($i, [1, 2]);
        }
        $matcher = new CandidateMatcher();
        $this->assertCount(10, $matcher->match($this->main(), $pool, [$this->rule(1, 10)], $this->auto(false)));
        $this->assertCount(10, $matcher->match($this->main(), $pool, [], $this->auto(true)));
        $this->assertCount(4, $matcher->match($this->main(), $pool, [], $this->auto(true), 4));
    }
}

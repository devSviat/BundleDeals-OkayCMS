<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\AutoConfig;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateMatch;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\MainProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use PHPUnit\Framework\TestCase;

/**
 * Причини, з яких пропозиція не дійшла до покупця: збережену відкинув показ
 * (classify) або товар не потрапив у збережені взагалі (CandidateMatcher::missReason).
 */
class OfferExplainerTest extends TestCase
{
    private const int KIND_MAIN = 100;
    private const int KIND_OFFER = 200;

    private static function row(bool $visible = true, ?int $stock = 5, float $price = 100.0, bool $exists = true): object
    {
        return (object) ['exists' => $exists, 'visible' => $visible, 'stock' => $stock, 'price' => $price];
    }

    public function testEveryDisplayReason(): void
    {
        $rows = [
            1 => self::row(),
            2 => self::row(visible: false),
            3 => self::row(exists: false),
            4 => self::row(stock: 0),
            5 => self::row(price: 0.0),
            6 => self::row(price: 600.0),
            7 => self::row(),
            8 => self::row(stock: null),
        ];

        $result = OfferExplainer::classify($rows, 500.0, true, [7 => true], [1]);

        $this->assertSame([
            2 => OfferExplainer::HIDDEN,
            3 => OfferExplainer::HIDDEN,
            4 => OfferExplainer::OUT_OF_STOCK,
            5 => OfferExplainer::NO_PRICE,
            6 => OfferExplainer::PRICIER,
            7 => OfferExplainer::PROMO,
        ], $result['rejected']);
        $this->assertSame([8], $result['reserve'], 'stock NULL — «необмежено», товар у запасі за лімітом показу');
    }

    /** Контроль до PRICIER: без «лише дешевші» дорожчий товар не відкидається. */
    public function testPricierAllowedWhenSettingOff(): void
    {
        $result = OfferExplainer::classify([6 => self::row(price: 600.0)], 500.0, false, [], []);

        $this->assertSame([], $result['rejected']);
        $this->assertSame([6], $result['reserve']);
    }

    public function testEqualPriceIsNotPricier(): void
    {
        $this->assertSame([], OfferExplainer::classify([6 => self::row(price: 500.0)], 500.0, true, [], [])['rejected']);
    }

    public function testShownIsNeitherRejectedNorReserve(): void
    {
        $result = OfferExplainer::classify([1 => self::row(), 2 => self::row()], 500.0, true, [], [2, 1]);

        $this->assertSame(['rejected' => [], 'reserve' => []], $result);
    }

    private function main(array $models = [1, 2], int $brand = 5, ?int $kind = self::KIND_MAIN): MainProduct
    {
        return new MainProduct(1, $brand, [10], $kind, $models);
    }

    private function candidate(array $models = [1, 2, 3], int $brand = 5, ?int $kind = self::KIND_OFFER, int $id = 2): CandidateProduct
    {
        return new CandidateProduct($id, $brand, [20], $kind, $models, 0);
    }

    private function rule(bool $universal = false, array $mainCats = []): Rule
    {
        return new Rule(1, $mainCats, [], [], [self::KIND_OFFER], 10, $universal, null, 0);
    }

    private function auto(bool $enabled = false, array $excludeKinds = []): AutoConfig
    {
        return new AutoConfig($enabled, 3, $excludeKinds, [], []);
    }

    public function testMissReasons(): void
    {
        $matcher = new CandidateMatcher();

        $this->assertNull($matcher->missReason($this->main(), $this->candidate(), [$this->rule()], $this->auto()), 'правило пропонує');
        $this->assertSame(
            CandidateMatcher::MISS_SELF,
            $matcher->missReason($this->main(), $this->candidate(id: 1), [$this->rule()], $this->auto())
        );
        $this->assertSame(
            CandidateMatcher::MISS_SAME_KIND,
            $matcher->missReason($this->main(), $this->candidate(kind: self::KIND_MAIN), [$this->rule()], $this->auto())
        );
        $this->assertSame(
            CandidateMatcher::MISS_NOT_COVERED,
            $matcher->missReason($this->main([1, 2]), $this->candidate([1]), [$this->rule()], $this->auto())
        );
        $this->assertSame(
            CandidateMatcher::MISS_NOT_COVERED,
            $matcher->missReason($this->main([]), $this->candidate(), [$this->rule()], $this->auto()),
            'в основного немає значень сумісності — звичайне правило не пропонує нічого'
        );
        $this->assertSame(
            CandidateMatcher::MISS_NO_RULE,
            $matcher->missReason($this->main(), $this->candidate(kind: 300), [$this->rule()], $this->auto())
        );
        $this->assertSame(
            CandidateMatcher::MISS_NO_RULE,
            $matcher->missReason($this->main(), $this->candidate(), [$this->rule(mainCats: [99])], $this->auto()),
            'правило не стосується основного товару'
        );
    }

    public function testMissReasonsWithAuto(): void
    {
        $matcher = new CandidateMatcher();

        $this->assertNull($matcher->missReason($this->main(), $this->candidate(kind: 300), [], $this->auto(true)));
        $this->assertSame(
            CandidateMatcher::MISS_NOT_COVERED,
            $matcher->missReason($this->main([1, 2]), $this->candidate([2], kind: 300), [], $this->auto(true))
        );
        $this->assertSame(
            CandidateMatcher::MISS_NO_RULE,
            $matcher->missReason($this->main(), $this->candidate(kind: 300), [], $this->auto(true, [300])),
            'тип виключено з автопідбору'
        );
        $this->assertSame(
            CandidateMatcher::MISS_NO_RULE,
            $matcher->missReason($this->main(), $this->candidate(brand: 6, kind: 300), [], $this->auto(true)),
            'автопідбір — лише той самий бренд'
        );
    }

    public function testUniversalRuleSkipsModels(): void
    {
        $matcher = new CandidateMatcher();

        $this->assertNull($matcher->missReason($this->main([1, 2]), $this->candidate([]), [$this->rule(true)], $this->auto()));
        $this->assertSame(
            CandidateMatcher::MISS_NO_RULE,
            $matcher->missReason($this->main(), $this->candidate([], brand: 6), [$this->rule(true)], $this->auto())
        );
    }

    /** missReason і match мусять погоджуватися: що match обрав, для того причини немає. */
    public function testMissReasonAgreesWithMatch(): void
    {
        $matcher = new CandidateMatcher();
        $main = $this->main([1, 2]);
        $pool = [
            $this->candidate([1, 2], id: 2),
            $this->candidate([1], id: 3),
            $this->candidate([1, 2], kind: self::KIND_MAIN, id: 4),
            $this->candidate([1, 2], kind: 300, id: 5),
            $this->candidate([1, 2], brand: 6, kind: 300, id: 6),
        ];
        $rules = [$this->rule()];
        $auto = $this->auto(true);

        $matched = array_map(static fn(CandidateMatch $m): int => $m->candidateId, $matcher->match($main, $pool, $rules, $auto));
        foreach ($pool as $candidate) {
            $this->assertSame(
                in_array($candidate->id, $matched, true),
                $matcher->missReason($main, $candidate, $rules, $auto) === null,
                'кандидат ' . $candidate->id
            );
        }
    }

    /**
     * Перевірка в адмінці не показує пропозицію, яку вітрина за першого варіанта основного ховає:
     * JS прибирає її за bundle_main_variant_ids.
     */
    public function testCheckTabHidesOfferStorefrontHidesForOpenedVariant(): void
    {
        $offer = (object) ['id' => 2, 'bundle_main_variant_ids' => '7'];
        $any = (object) ['id' => 3, 'bundle_main_variant_ids' => null];

        $this->assertSame([$any], BundleOffersHelper::shownFor([$offer, $any], 8, 3));
        $this->assertSame([$offer, $any], BundleOffersHelper::shownFor([$offer, $any], 7, 3));
        $this->assertSame([$offer], BundleOffersHelper::shownFor([$offer, $any], 7, 1), 'ліміт показу — на варіант');
        $this->assertSame([], BundleOffersHelper::shownFor([(object) ['id' => 1, 'bundle_main_variant_ids' => '']], 7, 3));
    }
}

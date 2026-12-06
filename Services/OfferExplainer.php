<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\EntityFactory;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\QueryFactory;
use Okay\Entities\ProductsEntity;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Helpers\BundleOffersHelper;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\MainProduct;

/**
 * Вкладка «Перевірка» в адмінці: що бачить покупець на сторінці товару і чому решта
 * збережених пропозицій до нього не дійшла. Показ рахує той самий BundleOffersHelper, що й вітрина.
 */
class OfferExplainer
{
    public const string HIDDEN = StoredCandidates::HIDDEN;
    public const string OUT_OF_STOCK = StoredCandidates::OUT_OF_STOCK;
    public const string NO_PRICE = StoredCandidates::NO_PRICE;
    public const string PRICIER = StoredCandidates::PRICIER;
    public const string PROMO = 'promo';
    /** Promo без потрібного контракту CartRewards: кошик знижки набору не дає ні на що. */
    public const string PROMO_OFF = 'promo_off';
    /** Правила товар пропонують, але в збережених його ще немає: перерахунок попереду або вже є 10 кращих. */
    public const string PENDING = 'pending';
    public const string NOT_CONFIGURED = 'not_configured';
    /** Основний прихований: перерахунок не зберігає для нього пропозицій. */
    public const string MAIN_HIDDEN = 'main_hidden';

    private const int SEARCH_LIMIT = 10;

    public function __construct(
        private readonly QueryFactory $queryFactory,
        private readonly EntityFactory $entityFactory,
        private readonly ProductsHelper $productsHelper,
        private readonly BundleOffersHelper $offersHelper,
        private readonly BundleSettings $settings,
        private readonly CandidateMatcher $matcher,
        private readonly PromoCampaigns $promoCampaigns,
        private readonly StoredCandidates $storedCandidates,
        private readonly CatalogSnapshot $snapshot,
        private readonly BundleRules $rules,
    ) {
    }

    /**
     * Товари за id, точним артикулом або частиною назви/артикула.
     *
     * @return array<int, object> id → товар (id, name)
     */
    public function findProducts(string $query): array
    {
        $query = trim($query);
        if ($query === '' || mb_strlen($query) > 255) {
            return [];
        }
        $products = $this->entityFactory->get(ProductsEntity::class);

        if (preg_match('/^\d{1,9}$/', $query) && ($product = $products->findOne(['id' => (int) $query]))) {
            return [(int) $product->id => $product];
        }

        $bySku = array_map(intval(...), (array) $this->queryFactory->newSelect()
            ->distinct()
            ->cols(['product_id'])
            ->from('__variants')
            ->where('sku = :sku')
            ->bindValue('sku', $query)
            ->limit(self::SEARCH_LIMIT)
            ->results('product_id'));
        $filter = $bySku !== [] ? ['id' => $bySku] : ['keyword' => $query];

        return ExtenderFacade::execute(
            __METHOD__,
            $products->mappedBy('id')->find($filter + ['limit' => self::SEARCH_LIMIT]),
            func_get_args()
        );
    }

    /**
     * @return array{
     *     main: ?object,
     *     offers: object[],
     *     reserve: object[],
     *     rejected: array<int, string>,
     *     candidates: array<int, object>,
     *     facts: ?MainProduct,
     *     no_variant: bool,
     *     main_sold_out: bool
     * }
     *   offers — що бачить покупець (з bundle_price і bundle_percent); reserve — пропозиції, що
     *   з'являться, коли якась із показаних відпаде; rejected — id → причина (константи класу);
     *   candidates — збережені пропозиції товару з назвою, правилом і станом; no_variant — у товару
     *   немає варіанта, тож блоку на його сторінці немає; main_sold_out — варіант, з яким відкривається
     *   сторінка, розпроданий, і блоку теж немає.
     */
    public function explain(int $productId): array
    {
        $result = ['main' => null, 'offers' => [], 'reserve' => [], 'rejected' => [], 'candidates' => [], 'facts' => null, 'no_variant' => false, 'main_sold_out' => false];

        $main = $this->productsHelper->getList(['id' => [$productId]])[$productId] ?? null;
        if ($main === null) {
            return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
        }
        $result['main'] = $main;
        $result['facts'] = $this->facts([$productId])[$productId] ?? null;

        $candidates = $this->storedCandidates($productId);
        $result['candidates'] = $candidates;
        if (empty($main->variant->id)) {
            $result['no_variant'] = true;

            return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
        }

        // Сторінка відкривається з першим варіантом за in_stock_first, як у getList; з розпроданим блоку
        // немає (BundleDealsBlockPlugin), хоч in_stock_first рахує від'ємний залишок наявністю.
        if ((int) ($main->variant->stock ?? 0) < 1) {
            $result['main_sold_out'] = true;

            return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
        }

        $offers = $this->offersHelper->forProduct($main, true)['offers'];
        $result['offers'] = BundleOffersHelper::shownFor($offers, (int) $main->variant->id, $this->settings->showLimit());
        $shown = array_map(static fn(object $offer): int => (int) $offer->id, $result['offers']);
        $fitting = BundleOffersHelper::shownFor($offers, (int) $main->variant->id, BundleCandidatesEntity::PER_PRODUCT);
        $hiddenByVariant = array_diff(
            array_map(static fn(object $offer): int => (int) $offer->id, $offers),
            array_map(static fn(object $offer): int => (int) $offer->id, $fitting)
        );

        // Перевірка показує сторінку з відкритим варіантом: дорожчі за нього блок для нього ховає.
        $mainPrice = round($this->promoCampaigns->basePrice($main->variant), 2);
        $cheaperOnly = $this->settings->cheaperOnly();
        $first = self::classify($candidates, $mainPrice, $cheaperOnly, [], $shown);
        if (!$this->promoCampaigns->promoHasCartContract()) {
            $result['rejected'] = $first['rejected'] + array_fill_keys($first['reserve'], self::PROMO_OFF);

            return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
        }
        $promo = $this->inPromo($first['reserve']);
        $classified = self::classify($candidates, $mainPrice, $cheaperOnly, $promo, $shown);

        $result['rejected'] = $classified['rejected'];
        foreach ($hiddenByVariant as $id) {
            $result['rejected'][$id] = self::PRICIER;
        }
        $classified['reserve'] = array_diff($classified['reserve'], $hiddenByVariant);
        foreach ($classified['reserve'] as $id) {
            $result['reserve'][] = $candidates[$id];
        }

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Чому конкретний товар не серед збережених пропозицій основного. null — його вже збережено
     * (тоді причину дає explain()).
     */
    public function explainPair(int $mainId, int $candidateId): ?string
    {
        if ($this->isStored($mainId, $candidateId)) {
            return ExtenderFacade::execute(__METHOD__, null, func_get_args());
        }
        if ($this->settings->modelFeatureId() === null) {
            return ExtenderFacade::execute(__METHOD__, self::NOT_CONFIGURED, func_get_args());
        }
        if (!$this->isVisible($mainId)) {
            return ExtenderFacade::execute(__METHOD__, self::MAIN_HIDDEN, func_get_args());
        }

        $facts = $this->facts([$mainId, $candidateId]);
        if (!isset($facts[$candidateId]) || !$this->isVisible($candidateId)) {
            return ExtenderFacade::execute(__METHOD__, self::HIDDEN, func_get_args());
        }
        $main = $facts[$mainId] ?? null;
        if ($main === null) {
            return ExtenderFacade::execute(__METHOD__, CandidateMatcher::MISS_NO_RULE, func_get_args());
        }

        $rules = $this->rules->enabled();
        $candidate = $facts[$candidateId];
        $reason = $this->matcher->missReason(
            $main,
            new CandidateProduct($candidateId, $candidate->brandId, $candidate->categoryIds, $candidate->kindValueId, $candidate->modelValueIds, 0),
            $rules,
            $this->settings->autoConfig()
        );

        if ($reason === null && $this->settings->cheaperOnly()) {
            $prices = $this->snapshot->priceRangesFor([$mainId, $candidateId]);
            if (!CheaperOnly::canEverHold($prices[$candidateId] ?? null, $prices[$mainId] ?? null)) {
                $reason = StoredCandidates::PRICIER;
            }
        }

        return ExtenderFacade::execute(__METHOD__, $reason ?? self::PENDING, func_get_args());
    }

    /**
     * Розкладає збережені пропозиції: показані — ні тут, ні там; відкинуті показом — з причиною;
     * решта — запас за лімітом показу.
     *
     * @param array<int, object> $rows id → рядок StoredCandidates::forMain()
     * @param array<int, true> $promoIds
     * @param int[] $shownIds
     * @return array{rejected: array<int, string>, reserve: int[]}
     */
    public static function classify(array $rows, float $mainPrice, bool $cheaperOnly, array $promoIds, array $shownIds): array
    {
        $shown = array_flip($shownIds);
        $result = ['rejected' => [], 'reserve' => []];
        foreach ($rows as $id => $row) {
            if (isset($shown[$id])) {
                continue;
            }
            $reason = StoredCandidates::rejection($row, $cheaperOnly ? $mainPrice : null)
                ?? (isset($promoIds[$id]) ? self::PROMO : null);
            if ($reason === null) {
                $result['reserve'][] = $id;
            } else {
                $result['rejected'][$id] = $reason;
            }
        }

        return $result;
    }

    /**
     * Збережені пропозиції з живим станом першого варіанта, назвою й правилом, у порядку показу.
     *
     * @return array<int, object>
     */
    private function storedCandidates(int $productId): array
    {
        $candidates = $this->storedCandidates->forMain($productId);
        foreach ($candidates as $candidate) {
            $candidate->rule_name = null;
            $candidate->name = null;
        }
        if ($candidates === []) {
            return [];
        }

        foreach ($this->entityFactory->get(ProductsEntity::class)->mappedBy('id')->find([
            'id' => array_keys($candidates),
            'limit' => count($candidates),
        ]) as $id => $product) {
            $candidates[(int) $id]->name = (string) $product->name;
        }

        $ruleIds = array_values(array_unique(array_filter(array_column($candidates, 'rule_id'))));
        if ($ruleIds !== []) {
            $names = [];
            foreach ($this->entityFactory->get(BundleRulesEntity::class)->find(['id' => $ruleIds, 'limit' => count($ruleIds)]) as $rule) {
                $names[(int) $rule->id] = (string) $rule->name;
            }
            foreach ($candidates as $candidate) {
                $candidate->rule_name = $candidate->rule_id !== null ? ($names[$candidate->rule_id] ?? null) : null;
            }
        }

        return $candidates;
    }

    /**
     * @param int[] $ids
     * @return array<int, true>
     */
    private function inPromo(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->promoCampaigns->inPromo($this->productsHelper->getList(['id' => $ids]));
    }

    private function isStored(int $mainId, int $candidateId): bool
    {
        return (bool) $this->entityFactory->get(BundleCandidatesEntity::class)
            ->cols(['product_id'])
            ->findOne(['product_id' => $mainId, 'candidate_product_id' => $candidateId]);
    }

    private function isVisible(int $productId): bool
    {
        return (bool) $this->entityFactory->get(ProductsEntity::class)
            ->cols(['visible'])
            ->findOne(['id' => $productId]);
    }

    /**
     * @param int[] $productIds
     * @return array<int, MainProduct>
     */
    private function facts(array $productIds): array
    {
        return $this->snapshot->factsFor($productIds, $this->settings->modelFeatureId(), $this->settings->kindFeatureId());
    }
}

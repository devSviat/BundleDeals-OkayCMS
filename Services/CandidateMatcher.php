<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Modules\Sviat\BundleDeals\Services\Dto\AutoConfig;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateMatch;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\CandidateProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\MainProduct;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;

/** Чиста логіка без БД: кандидати приходять із готовими категоріями (з предками) та значеннями сумісності. */
final class CandidateMatcher
{
    public const string MISS_SELF = 'self';
    public const string MISS_SAME_KIND = 'same_kind';
    public const string MISS_NOT_COVERED = 'not_covered';
    public const string MISS_NO_RULE = 'no_rule';

    /**
     * @param CandidateProduct[] $pool
     * @param Rule[] $rules
     * @return CandidateMatch[]
     */
    public function match(MainProduct $main, array $pool, array $rules, AutoConfig $auto, int $limit = 10): array
    {
        $eligible = array_values(array_filter($pool, fn(CandidateProduct $c): bool => $this->isEligible($main, $c)));
        usort($eligible, $this->byNarrowness(...));

        usort($rules, static fn(Rule $a, Rule $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);

        /** @var array<int, array{ruleId: ?int, percent: int}> $picked */
        $picked = [];
        foreach ($rules as $rule) {
            if (!$this->ruleAppliesTo($rule, $main)) {
                continue;
            }
            foreach ($eligible as $candidate) {
                if (!isset($picked[$candidate->id]) && $this->ruleOffers($rule, $main, $candidate)) {
                    $picked[$candidate->id] = ['ruleId' => $rule->id, 'percent' => $rule->percent];
                }
            }
        }

        $picked = array_slice($picked, 0, $limit, true);

        if ($auto->enabled && count($picked) < $limit && $main->modelValueIds !== []) {
            foreach ($eligible as $candidate) {
                if (!isset($picked[$candidate->id]) && $this->autoOffers($auto, $main, $candidate)) {
                    $picked[$candidate->id] = ['ruleId' => null, 'percent' => $auto->percent];
                    if (count($picked) >= $limit) {
                        break;
                    }
                }
            }
        }

        $matches = [];
        foreach ($picked as $candidateId => $info) {
            $matches[] = new CandidateMatch($candidateId, $info['ruleId'], $info['percent'], count($matches));
        }
        return $matches;
    }

    /**
     * Чому match() не обрав би цей товар для основного, без урахування ліміту кандидатів.
     * null — обрав би: правило чи автопідбір його пропонують.
     *
     * @param Rule[] $rules
     */
    public function missReason(MainProduct $main, CandidateProduct $candidate, array $rules, AutoConfig $auto): ?string
    {
        if ($candidate->id === $main->id) {
            return self::MISS_SELF;
        }
        if (!$this->isEligible($main, $candidate)) {
            return self::MISS_SAME_KIND;
        }

        $wantedButIncompatible = false;
        foreach ($rules as $rule) {
            if (!$this->ruleAppliesTo($rule, $main)) {
                continue;
            }
            if ($this->ruleOffers($rule, $main, $candidate)) {
                return null;
            }
            $wantedButIncompatible = $wantedButIncompatible || (!$rule->universal
                && $candidate->kindValueId !== null
                && in_array($candidate->kindValueId, $rule->offerKindValueIds, true));
        }

        if ($auto->enabled && $this->autoConsiders($auto, $main, $candidate)) {
            if ($main->modelValueIds !== [] && $this->coversModels($main, $candidate)) {
                return null;
            }
            $wantedButIncompatible = true;
        }

        return $wantedButIncompatible ? self::MISS_NOT_COVERED : self::MISS_NO_RULE;
    }

    private function isEligible(MainProduct $main, CandidateProduct $candidate): bool
    {
        if ($candidate->id === $main->id) {
            return false;
        }
        return $candidate->kindValueId === null
            || $main->kindValueId === null
            || $candidate->kindValueId !== $main->kindValueId;
    }

    private function ruleAppliesTo(Rule $rule, MainProduct $main): bool
    {
        return ($rule->mainCategoryIds === [] || array_intersect($rule->mainCategoryIds, $main->categoryIds) !== [])
            && ($rule->mainBrandIds === [] || in_array($main->brandId, $rule->mainBrandIds, true))
            && ($rule->mainKindValueIds === []
                || ($main->kindValueId !== null && in_array($main->kindValueId, $rule->mainKindValueIds, true)));
    }

    private function ruleOffers(Rule $rule, MainProduct $main, CandidateProduct $candidate): bool
    {
        if ($candidate->kindValueId === null || !in_array($candidate->kindValueId, $rule->offerKindValueIds, true)) {
            return false;
        }
        if ($rule->universal) {
            return self::sameBrand($main, $candidate)
                || ($rule->universalCategoryId !== null
                    && in_array($rule->universalCategoryId, $candidate->categoryIds, true));
        }
        return $this->coversModels($main, $candidate);
    }

    private function autoOffers(AutoConfig $auto, MainProduct $main, CandidateProduct $candidate): bool
    {
        return $this->autoConsiders($auto, $main, $candidate) && $this->coversModels($main, $candidate);
    }

    /** Автопідбір дивиться на товар, якщо той самий бренд і нічого не виключено; сумісність — окремо. */
    private function autoConsiders(AutoConfig $auto, MainProduct $main, CandidateProduct $candidate): bool
    {
        return self::sameBrand($main, $candidate)
            && !in_array($candidate->brandId, $auto->excludeBrandIds, true)
            && ($candidate->kindValueId === null || !in_array($candidate->kindValueId, $auto->excludeKindValueIds, true))
            && array_intersect($auto->excludeCategoryIds, $candidate->categoryIds) === [];
    }

    /** brand_id = 0 — бренду немає: два безбрендові товари одного бренду не мають. */
    private static function sameBrand(MainProduct $main, CandidateProduct $candidate): bool
    {
        return $main->brandId > 0 && $candidate->brandId === $main->brandId;
    }

    private function coversModels(MainProduct $main, CandidateProduct $candidate): bool
    {
        return $main->modelValueIds !== []
            && array_diff($main->modelValueIds, $candidate->modelValueIds) === [];
    }

    /** Вужчий підбір (менше значень сумісності) точніший; далі популярніші, далі за id для стабільності. */
    private function byNarrowness(CandidateProduct $a, CandidateProduct $b): int
    {
        return [count($a->modelValueIds), $b->sales90, $a->id] <=> [count($b->modelValueIds), $a->sales90, $b->id];
    }
}

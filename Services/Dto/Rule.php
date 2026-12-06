<?php

namespace Okay\Modules\Sviat\BundleDeals\Services\Dto;

/** Порожній список умови означає «будь-який»; порожній offerKindValueIds не підходить нікому. */
final readonly class Rule
{
    /**
     * @param int[] $mainCategoryIds
     * @param int[] $mainBrandIds
     * @param int[] $mainKindValueIds
     * @param int[] $offerKindValueIds
     */
    public function __construct(
        public int $id,
        public array $mainCategoryIds,
        public array $mainBrandIds,
        public array $mainKindValueIds,
        public array $offerKindValueIds,
        public int $percent,
        public bool $universal,
        public ?int $universalCategoryId,
        public int $position,
    ) {
    }
}

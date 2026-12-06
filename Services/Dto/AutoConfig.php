<?php

namespace Okay\Modules\Sviat\BundleDeals\Services\Dto;

final readonly class AutoConfig
{
    /**
     * @param int[] $excludeKindValueIds
     * @param int[] $excludeCategoryIds
     * @param int[] $excludeBrandIds
     */
    public function __construct(
        public bool $enabled,
        public int $percent,
        public array $excludeKindValueIds,
        public array $excludeCategoryIds,
        public array $excludeBrandIds,
    ) {
    }
}

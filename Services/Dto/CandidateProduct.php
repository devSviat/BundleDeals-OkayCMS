<?php

namespace Okay\Modules\Sviat\BundleDeals\Services\Dto;

final readonly class CandidateProduct
{
    /**
     * @param int[] $categoryIds категорії товару разом із предками
     * @param int[] $modelValueIds
     */
    public function __construct(
        public int $id,
        public int $brandId,
        public array $categoryIds,
        public ?int $kindValueId,
        public array $modelValueIds,
        public int $sales90,
    ) {
    }
}

<?php

namespace Okay\Modules\Sviat\BundleDeals\Services\Dto;

final readonly class CandidateMatch
{
    public function __construct(
        public int $candidateId,
        public ?int $ruleId,
        public int $percent,
        public int $position,
    ) {
    }
}

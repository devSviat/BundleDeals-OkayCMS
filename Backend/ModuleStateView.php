<?php

namespace Okay\Modules\Sviat\BundleDeals\Backend;

use Okay\Core\QueryFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Init\Init;
use Okay\Modules\Sviat\BundleDeals\Integration\PromoCampaigns;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;

/** Стан модуля для попереджень над вкладками. */
final class ModuleStateView
{
    public function __construct(
        private readonly BundleSettings $settings,
        private readonly QueryFactory $queryFactory,
        private readonly PromoCampaigns $promoCampaigns,
    ) {
    }

    public function build(): object
    {
        $counts = $this->queryFactory->newSelect()
            ->cols(['COUNT(*) AS offers', 'COUNT(DISTINCT product_id) AS products'])
            ->from(BundleCandidatesEntity::getTable())
            ->result();
        $lastRebuild = $this->settings->lastRebuild();
        $deleted = $this->settings->deletedFeatures();
        $rules = $this->queryFactory->newSelect()
            ->cols(['COUNT(*) AS total', 'SUM(enabled) AS enabled'])
            ->from(BundleRulesEntity::getTable())
            ->result();

        $state = (object) [
            'enabled' => $this->settings->enabled(),
            'configured' => $this->settings->modelFeatureId() !== null,
            'kind_configured' => $this->settings->kindFeatureId() !== null,
            'model_deleted' => in_array('model_feature_id', $deleted, true),
            'kind_deleted' => in_array('kind_feature_id', $deleted, true),
            'auto_enabled' => $this->settings->autoEnabled(),
            'pending' => $this->settings->fullRebuildPending(),
            'dirty' => (int) $this->queryFactory->newSelect()->cols(['COUNT(*) AS n'])->from('__' . Init::DIRTY_TABLE)->result('n'),
            'last_rebuild' => $lastRebuild,
            'last_rebuild_at' => $lastRebuild !== null && ($at = strtotime($lastRebuild['at'])) !== false ? date('d.m.Y H:i', $at) : null,
            'offers' => (int) ($counts->offers ?? 0),
            'products' => (int) ($counts->products ?? 0),
            'rules_total' => (int) ($rules->total ?? 0),
            'rules_enabled' => (int) ($rules->enabled ?? 0),
            'show_limit' => $this->settings->showLimit(),
            'promo_contract' => $this->promoCampaigns->promoHasCartContract(),
        ];
        // Те саме, з чим кошик дає знижку набору: інакше «Працює» поруч із вимкненою знижкою.
        $state->working = $state->enabled && $state->configured && $state->promo_contract;

        return $state;
    }
}

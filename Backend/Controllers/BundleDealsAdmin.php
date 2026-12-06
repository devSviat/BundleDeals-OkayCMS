<?php

namespace Okay\Modules\Sviat\BundleDeals\Backend\Controllers;

use Okay\Admin\Controllers\IndexAdmin;
use Okay\Modules\Sviat\BundleDeals\Backend\AdminOptions;
use Okay\Modules\Sviat\BundleDeals\Backend\BundleReport;
use Okay\Modules\Sviat\BundleDeals\Backend\ModuleStateView;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateRebuilder;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use Okay\Modules\Sviat\BundleDeals\Services\RuleForm;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;
use Psr\Log\LoggerInterface;

/**
 * Сторінка модуля: налаштування, правила, перевірка товару. Право модуля перевіряє ядро
 * (addBackendControllerPermission) до виклику, CSRF усіх POST — backend/index.php.
 */
class BundleDealsAdmin extends IndexAdmin
{
    public const array TABS = ['settings', 'rules', 'check'];

    public function fetch(
        BundleSettings $bundleSettings,
        BundleRules $rules,
        AdminOptions $adminOptions,
        CandidateRebuilder $rebuilder,
        OfferExplainer $explainer,
        ShownPrice $shownPrice,
        BundleReport $report,
        ModuleStateView $stateView,
        LoggerInterface $logger,
    ): void {
        $tab = $this->request->get('tab', 'string');
        if (!in_array($tab, self::TABS, true)) {
            $tab = 'settings';
        }

        $action = $this->request->method('post') ? (string) $this->request->post('bd_action', 'string') : null;
        $options = $adminOptions->load(AdminOptions::partsFor($tab, $action));

        if ($action !== null) {
            match ($action) {
                'save_settings' => $this->saveSettings($bundleSettings, $options),
                'rebuild_now' => $this->rebuildNow($rebuilder, $logger),
                'save_rule' => $this->saveRule(new RuleForm(), $rules, $bundleSettings, $adminOptions, $options),
                'rules_list' => $this->updateRulesList($rules, $bundleSettings),
                'rule_toggle' => $this->toggleRule($rules, $bundleSettings),
                default => null,
            };
        }

        $this->design->assign('bd_tab', $tab);
        $this->design->assign('bd_options', $options);
        $this->design->assign('bd_state', $stateView->build());

        match ($tab) {
            'settings' => $this->settingsTab($bundleSettings, $report),
            'rules' => $this->rulesTab($rules, $adminOptions, $options, $bundleSettings->kindFeatureId()),
            'check' => $this->checkTab($explainer, $shownPrice, $adminOptions, $logger),
        };

        $this->response->setContent($this->design->fetch('bundle_deals.tpl'));
    }

    /** @param array{features: array<int, string>, kinds: array<int, string>, category_names: array<int, string>, brands: array<int, string>} $options */
    private function saveSettings(BundleSettings $bundleSettings, array $options): void
    {
        $values = BundleSettings::settingsFromPost($this->postArray());
        if ($values === null) {
            $this->postRedirectGet->storeMessageError('settings_numbers');
            $this->redirectToTab('settings');
            return;
        }

        foreach (['model_feature_id', 'kind_feature_id'] as $feature) {
            if (!isset($options['features'][$values[$feature]])) {
                $values[$feature] = 0;
            }
        }
        $conflict = BundleSettings::settingsConflict($values);
        if ($conflict !== null) {
            $this->postRedirectGet->storeMessageError($conflict);
            $this->redirectToTab('settings');
            return;
        }
        // Значення типів належать вибраній властивості типу товару: змінили властивість — старі виключення вже нічого не значать.
        $kindsChanged = $values['kind_feature_id'] !== (int) $bundleSettings->kindFeatureId();
        $values['auto_exclude_kind_value_ids'] = $kindsChanged
            ? []
            : self::known($values['auto_exclude_kind_value_ids'], $options['kinds']);
        $values['auto_exclude_category_ids'] = self::known($values['auto_exclude_category_ids'], $options['category_names']);
        $values['auto_exclude_brand_ids'] = self::known($values['auto_exclude_brand_ids'], $options['brands']);

        $bundleSettings->save($values);
        $this->postRedirectGet->storeMessageSuccess('settings_saved');
        $this->redirectToTab('settings');
    }

    private function rebuildNow(CandidateRebuilder $rebuilder, LoggerInterface $logger): void
    {
        try {
            $result = $rebuilder->rebuildAllNow();
        } catch (\Throwable $e) {
            // Запис відкочено цілком; адміну — повідомлення, а не сторінка 500.
            $logger->error('Sviat/BundleDeals: rebuild failed: ' . $e->getMessage());
            $result = false;
        }
        if ($result === false) {
            $this->postRedirectGet->storeMessageError('rebuild_failed');
        } elseif ($result === null) {
            $this->postRedirectGet->storeMessageError('rebuild_busy');
        } else {
            $this->postRedirectGet->storeMessageSuccess('rebuild_done');
        }
        $tab = $this->request->post('return_tab', 'string');
        $this->redirectToTab(in_array($tab, self::TABS, true) ? $tab : 'settings');
    }

    /** @param array{kinds: array<int, string>, category_names: array<int, string>, brands: array<int, string>} $options */
    private function saveRule(RuleForm $ruleForm, BundleRules $rules, BundleSettings $bundleSettings, AdminOptions $adminOptions, array $options): void
    {
        $post = $this->postArray();
        $rule = $ruleForm->fromPost($post);
        if ($rule !== null) {
            $kinds = $options['kinds'] + $adminOptions->kindsBeyond([$rule], $options['kinds']);
            $rule = RuleForm::withKnownIds($rule, $options['category_names'], $options['brands'], $kinds);
            if ($rule->offerKindValueIds === []) {
                $rule = null;
            }
        }
        if ($rule === null) {
            // Без редіректу: менеджер бачить свої значення й помилку біля форми.
            $this->design->assign('bd_rule_error', $ruleForm->error() ?? RuleForm::ERROR_OFFER_KINDS);
            $this->design->assign('bd_rule_posted', $post);
            return;
        }

        $error = $rules->save($rule, $ruleForm->name(), $ruleForm->enabled());
        if ($error !== null) {
            $this->postRedirectGet->storeMessageError($error);
            $this->redirectToTab('rules');
            return;
        }

        $bundleSettings->markFullRebuildPending();
        $this->postRedirectGet->storeMessageSuccess('rule_saved');
        $this->redirectToTab('rules');
    }

    /**
     * Перемикач правила шле власну форму лише з id: відмічені рядки, дія над ними й порядок зі
     * списку сюди не потрапляють, навіть якщо їх дописано в запит.
     */
    private function toggleRule(BundleRules $rules, BundleSettings $bundleSettings): void
    {
        $toggle = $this->request->post('toggle_rule');
        if (self::isId($toggle) && $rules->toggle((int) $toggle)) {
            $bundleSettings->markFullRebuildPending();
            $this->postRedirectGet->storeMessageSuccess('rules_saved');
        }
        $this->redirectToTab('rules');
    }

    private function updateRulesList(BundleRules $rules, BundleSettings $bundleSettings): void
    {
        $changed = false;

        // Порядок рядків у формі й є новим порядком: перетягування міняє лише DOM.
        $positions = $this->request->post('positions');
        if (is_array($positions)) {
            $ids = array_map(intval(...), array_values(array_filter(array_keys($positions), self::isId(...))));
            $changed = $rules->reorder($ids);
        }

        $checked = array_map(intval(...), array_values(array_filter((array) $this->request->post('check'), self::isId(...))));
        $bulkAction = RuleForm::bulkAction($this->postArray());
        if ($checked !== [] && $bulkAction !== null) {
            $changed = $rules->apply($bulkAction, $checked) || $changed;
        }

        if ($changed) {
            $bundleSettings->markFullRebuildPending();
            $this->postRedirectGet->storeMessageSuccess('rules_saved');
        }
        $this->redirectToTab('rules');
    }

    private function settingsTab(BundleSettings $bundleSettings, BundleReport $report): void
    {
        $this->design->assign('bd_settings', (object) [
            'enabled' => $bundleSettings->enabled(),
            'model_feature_id' => $bundleSettings->modelFeatureId(),
            'kind_feature_id' => $bundleSettings->kindFeatureId(),
            'auto_enabled' => $bundleSettings->autoEnabled(),
            'auto_percent' => $bundleSettings->autoPercent(),
            'auto_exclude_kind_value_ids' => array_flip($bundleSettings->autoExcludeKindValueIds()),
            'auto_exclude_category_ids' => array_flip($bundleSettings->autoExcludeCategoryIds()),
            'auto_exclude_brand_ids' => array_flip($bundleSettings->autoExcludeBrandIds()),
            'cheaper_only' => $bundleSettings->cheaperOnly(),
            'show_limit' => $bundleSettings->showLimit(),
            'min_show_limit' => BundleSettings::MIN_SHOW_LIMIT,
            'max_show_limit' => BundleSettings::MAX_SHOW_LIMIT,
            'max_percent' => BundleSettings::MAX_PERCENT,
        ]);
        $this->design->assign('bd_report', $report->build());
    }

    /** @param array{kinds: array<int, string>, category_names: array<int, string>, brands: array<int, string>} $options */
    private function rulesTab(BundleRules $bundleRules, AdminOptions $adminOptions, array $options, ?int $kindFeatureId): void
    {
        $rules = [];
        $rows = $bundleRules->rows();
        $ruleObjects = array_map(BundleRules::fromRow(...), $rows);
        $kinds = $options['kinds'] + $adminOptions->kindsBeyond($ruleObjects, $options['kinds']);
        foreach ($rows as $i => $row) {
            $rule = $ruleObjects[$i];
            $rules[] = (object) [
                'id' => $rule->id,
                'name' => (string) $row->name,
                'enabled' => (bool) (int) $row->enabled,
                'percent' => $rule->percent,
                'universal' => $rule->universal,
                'kinds_state' => $kindFeatureId !== null ? RuleForm::kindsState($rule, $kinds) : RuleForm::KINDS_OK,
                'deleted_state' => RuleForm::deletedState($rule, $options['category_names'], $options['brands']),
                'main_any' => $rule->mainCategoryIds === [] && $rule->mainBrandIds === [] && $rule->mainKindValueIds === [],
                'main_categories' => self::names($rule->mainCategoryIds, $options['category_names']),
                'main_brands' => self::names($rule->mainBrandIds, $options['brands']),
                'main_kinds' => self::names($rule->mainKindValueIds, $kinds),
                'offer_kinds' => self::names($rule->offerKindValueIds, $kinds),
                'universal_category' => $rule->universalCategoryId !== null
                    ? ($options['category_names'][$rule->universalCategoryId] ?? null)
                    : null,
            ];
        }
        $this->design->assign('bd_rules', $rules);

        $edit = $this->request->get('edit', 'string');
        $posted = $this->design->getVar('bd_rule_posted');
        $view = null;
        if (is_array($posted)) {
            $view = self::ruleView($posted);
        } elseif ($edit === 'new') {
            $view = self::ruleView(['percent' => 10, 'enabled' => 1]);
        } elseif (self::isId($edit) && ($row = $bundleRules->row((int) $edit)) !== null) {
            $rule = BundleRules::fromRow($row);
            $this->design->assign('bd_edit_stale', $kindFeatureId !== null && RuleForm::kindsState($rule, $kinds) !== RuleForm::KINDS_OK);
            $view = self::ruleView([
                'id' => $rule->id,
                'name' => (string) $row->name,
                'percent' => $rule->percent,
                'enabled' => (int) $row->enabled,
                'universal' => (int) $rule->universal,
                'universal_category_id' => $rule->universalCategoryId,
                'main_category_ids' => $rule->mainCategoryIds,
                'main_brand_ids' => $rule->mainBrandIds,
                'main_kind_value_ids' => $rule->mainKindValueIds,
                'offer_kind_value_ids' => $rule->offerKindValueIds,
            ]);
        }
        if ($view === null) {
            return;
        }
        $kinds += $adminOptions->kindsBeyond([new Rule(0, [], [], array_keys($view->main_kind_value_ids), array_keys($view->offer_kind_value_ids), 0, false, null, 0)], $kinds);
        // Видалені з каталогу id форма показує окремими вибраними пунктами: інакше браузер їх не
        // надішле, і збереження зробило б умову «будь-які».
        $deleted = (object) [
            'categories' => array_keys(array_diff_key($view->main_category_ids, $options['category_names'])),
            'brands' => array_keys(array_diff_key($view->main_brand_ids, $options['brands'])),
            'kinds' => array_keys(array_diff_key($view->main_kind_value_ids, $kinds)),
            'universal_category' => $view->universal_category_id > 0 && !isset($options['category_names'][$view->universal_category_id])
                ? $view->universal_category_id
                : null,
        ];
        $this->design->assign('bd_edit', $view);
        $this->design->assign('bd_rule_kinds', $kinds);
        $this->design->assign('bd_edit_deleted', $deleted);
        $this->design->assign('bd_edit_has_deleted', $deleted->categories !== [] || $deleted->brands !== [] || $deleted->kinds !== [] || $deleted->universal_category !== null);
    }

    private function checkTab(OfferExplainer $explainer, ShownPrice $shownPrice, AdminOptions $adminOptions, LoggerInterface $logger): void
    {
        $query = trim((string) $this->request->get('q', 'string'));
        $this->design->assign('bd_query', $query);
        if ($query === '') {
            return;
        }

        $found = $explainer->findProducts($query);
        $productId = self::isId($this->request->get('product_id', 'string'))
            ? (int) $this->request->get('product_id', 'string')
            : (count($found) === 1 ? (int) array_key_first($found) : 0);
        if ($productId === 0) {
            $this->design->assign('bd_found', $found);
            return;
        }

        try {
            $explained = $explainer->explain($productId);
        } catch (\Throwable $e) {
            $logger->error('Sviat/BundleDeals: product check failed: ' . $e->getMessage());
            $this->design->assign('message_error', 'check_failed');
            return;
        }
        foreach ($explained['offers'] as $offer) {
            $offer->saving_shown = $shownPrice->differs((float) $offer->variant->price, (float) $offer->bundle_price)
                ? $shownPrice->difference((float) $offer->variant->price, (float) $offer->bundle_price)
                : null;
        }
        $this->design->assign('bd_check', $explained);
        if ($explained['facts'] !== null) {
            $this->design->assign('bd_check_kind', $adminOptions->kindName($explained['facts']->kindValueId));
            $this->design->assign('bd_check_models', count($explained['facts']->modelValueIds));
        }

        $pairQuery = trim((string) $this->request->get('pair', 'string'));
        $this->design->assign('bd_pair_query', $pairQuery);
        if ($pairQuery !== '' && $explained['main'] !== null) {
            $pairFound = $explainer->findProducts($pairQuery);
            if (count($pairFound) === 1) {
                $pairId = (int) array_key_first($pairFound);
                $this->design->assign('bd_pair', (object) [
                    'product' => reset($pairFound),
                    'reason' => $explainer->explainPair($productId, $pairId),
                    'stored' => isset($explained['candidates'][$pairId]),
                ]);
            } else {
                $this->design->assign('bd_pair_found', $pairFound);
            }
        }
    }

    /**
     * Значення форми правила для шаблону: після помилки — те, що надіслав менеджер.
     *
     * @param array<string, mixed> $values
     */
    private static function ruleView(array $values): object
    {
        $ids = static fn(string $key): array => array_flip(array_map(
            intval(...),
            array_filter((array) ($values[$key] ?? []), self::isId(...))
        ));

        return (object) [
            'id' => self::isId($values['id'] ?? null) ? (int) $values['id'] : 0,
            'name' => is_string($values['name'] ?? null) ? mb_substr($values['name'], 0, 255) : '',
            'percent' => is_scalar($values['percent'] ?? null) ? mb_substr((string) $values['percent'], 0, 3) : '',
            'enabled' => !empty($values['enabled']),
            'universal' => !empty($values['universal']),
            'universal_category_id' => self::isId($values['universal_category_id'] ?? null) ? (int) $values['universal_category_id'] : 0,
            'main_category_ids' => $ids('main_category_ids'),
            'main_brand_ids' => $ids('main_brand_ids'),
            'main_kind_value_ids' => $ids('main_kind_value_ids'),
            'offer_kind_value_ids' => $ids('offer_kind_value_ids'),
        ];
    }

    /**
     * @param mixed $ids
     * @param array<int, mixed> $known
     * @return int[]
     */
    private static function known(mixed $ids, array $known): array
    {
        return array_values(array_filter((array) $ids, static fn($id): bool => is_int($id) && isset($known[$id])));
    }

    /**
     * Назви через кому для підсумку правила; id, яких уже немає в каталозі, пропускаються.
     *
     * @param int[] $ids
     * @param array<int, string> $names
     */
    private static function names(array $ids, array $names): string
    {
        return implode(', ', array_filter(array_map(static fn(int $id) => $names[$id] ?? null, $ids), is_string(...)));
    }

    private static function isId(mixed $raw): bool
    {
        return (is_string($raw) || is_int($raw)) && preg_match('/^\d{1,9}$/', (string) $raw) === 1 && (int) $raw > 0;
    }

    /** @return array<string, mixed> */
    private function postArray(): array
    {
        return $_POST;
    }

    private function redirectToTab(string $tab): void
    {
        $this->response->redirectTo($this->request->getRootUrl()
            . '/backend/index.php?controller=Sviat.BundleDeals.BundleDealsAdmin&tab=' . urlencode($tab));
    }
}

{$meta_title = $btr->sviat_bundle_title scope=global}
{* Адмінка без autoescape: кожна змінна виводиться з |escape (AdminTemplateTest). *}
{$bd_base = 'index.php?controller=Sviat.BundleDeals.BundleDealsAdmin'}
{function name='bd_tip' text='' pos='bottom-left'}<i class="fn_tooltips fn_tip_wide hint-{$pos|escape}-t-white-s-small-mobile hint-anim bd-tip" data-hint="{$text|escape}" tabindex="0" role="img" aria-label="{$text|escape}">{include file='svg_icon.tpl' svgId='icon_tooltips'}</i>{/function}

<div class="main_header">
    <div class="main_header__item">
        <div class="main_header__inner">
            <div class="box_heading heading_page">
                {$btr->sviat_bundle_title|escape}
                <span class="bd-pill {if $bd_state->working}bd-pill--on{/if}">
                    <span class="bd-pill__dot"></span>{if $bd_state->working}{$btr->sviat_bundle_status_on|escape}{else}{$btr->sviat_bundle_status_off|escape}{/if}
                </span>
            </div>
        </div>
    </div>
</div>
<p class="bd-lead">{$btr->sviat_bundle_lead|escape}</p>

{* Після збереження, коли пропозиції ще не оновлено, повідомлення йде в ту саму плашку, що й кнопка перерахунку. *}
{if $message_success && !($bd_state->pending && ($message_success == 'settings_saved' || $message_success == 'rule_saved' || $message_success == 'rules_saved'))}
    <div class="alert alert--success bd-alert">
        <div class="alert__content">
            <div class="alert__title">
                {if $message_success == 'settings_saved'}{$btr->sviat_bundle_msg_settings_saved|escape}
                {elseif $message_success == 'rule_saved'}{$btr->sviat_bundle_msg_rule_saved|escape}
                {elseif $message_success == 'rules_saved'}{$btr->sviat_bundle_msg_rules_saved|escape}
                {elseif $message_success == 'rebuild_done'}{$btr->sviat_bundle_msg_rebuild_done|escape}
                {else}{$message_success|escape}{/if}
            </div>
            {if $message_success == 'rebuild_done' && $bd_state->last_rebuild}
                <p class="bd-alert__text">{$btr->sviat_bundle_msg_rebuild_stats|sprintf:$bd_state->last_rebuild.products:$bd_state->last_rebuild.candidates:$bd_state->last_rebuild.seconds|escape}</p>
            {/if}
        </div>
    </div>
{/if}
{if $message_error}
    <div class="alert alert--error bd-alert">
        <div class="alert__content">
            <div class="alert__title">
                {if $message_error == 'settings_numbers'}{$btr->sviat_bundle_err_settings_numbers|escape}
                {elseif $message_error == 'settings_same_feature'}{$btr->sviat_bundle_err_settings_same_feature|escape}
                {elseif $message_error == 'settings_auto_needs_kind'}{$btr->sviat_bundle_err_settings_auto_needs_kind|escape}
                {elseif $message_error == 'rebuild_busy'}{$btr->sviat_bundle_err_rebuild_busy|escape}
                {elseif $message_error == 'rebuild_failed'}{$btr->sviat_bundle_err_rebuild_failed|escape}
                {elseif $message_error == 'rule_not_saved'}{$btr->sviat_bundle_err_rule_not_saved|escape}
                {elseif $message_error == 'rule_gone'}{$btr->sviat_bundle_err_rule_gone|escape}
                {elseif $message_error == 'check_failed'}{$btr->sviat_bundle_err_check_failed|escape}
                {else}{$message_error|escape}{/if}
            </div>
        </div>
    </div>
{/if}

{if !$bd_state->enabled || !$bd_state->configured || $bd_state->kind_deleted || !$bd_state->promo_contract}
    <div class="alert alert--icon alert--warning bd-alert">
        <div class="alert__content">
            {if !$bd_state->promo_contract}
                <p>{$btr->sviat_bundle_warn_old_promo|escape}</p>
            {/if}
            {if !$bd_state->enabled}
                <p>{$btr->sviat_bundle_warn_disabled|escape}{if $bd_tab != 'settings'} <a href="{$bd_base|escape}&tab=settings">{$btr->sviat_bundle_warn_disabled_action|escape}</a>{/if}</p>
            {/if}
            {if !$bd_state->configured}
                <p>{if $bd_state->model_deleted}{$btr->sviat_bundle_warn_model_deleted|escape}{else}{$btr->sviat_bundle_warn_no_model|escape}{/if}{if $bd_tab != 'settings'} <a href="{$bd_base|escape}&tab=settings">{$btr->sviat_bundle_warn_no_model_action|escape}</a>{/if}</p>
            {/if}
            {if $bd_state->kind_deleted}
                <p>{$btr->sviat_bundle_warn_kind_deleted|escape}{if $bd_tab != 'settings'} <a href="{$bd_base|escape}&tab=settings">{$btr->sviat_bundle_warn_no_model_action|escape}</a>{/if}</p>
            {/if}
        </div>
    </div>
{/if}
{* Єдина кнопка «Перерахувати зараз», коли є що перераховувати; у картці налаштувань її тоді немає. *}
{if $bd_state->pending}
    <form method="post" class="alert alert--icon alert--info alert--center bd-alert">
        <input type="hidden" name="session_id" value="{$smarty.session.id}">
        <input type="hidden" name="bd_action" value="rebuild_now">
        <input type="hidden" name="return_tab" value="{$bd_tab|escape}">
        <div class="alert__content">
            <p>
                {if $message_success == 'settings_saved'}<strong>{$btr->sviat_bundle_msg_settings_saved|escape}</strong>
                {elseif $message_success == 'rule_saved'}<strong>{$btr->sviat_bundle_msg_rule_saved|escape}</strong>
                {elseif $message_success == 'rules_saved'}<strong>{$btr->sviat_bundle_msg_rules_saved|escape}</strong>{/if}
                {$btr->sviat_bundle_warn_pending|escape}
            </p>
        </div>
        <div class="bd-alert__action">
            <button type="submit" class="btn btn_small btn-warning fn_bd_rebuild">
                {include file='svg_icon.tpl' svgId='refresh_icon'}
                <span>{$btr->sviat_bundle_rebuild_now|escape}</span>
            </button>
        </div>
    </form>
{/if}

<nav class="bd-tabs" aria-label="{$btr->sviat_bundle_title|escape}">
    <a class="bd-tabs__link {if $bd_tab == 'settings'}is-active{/if}" href="{$bd_base|escape}&tab=settings" {if $bd_tab == 'settings'}aria-current="page"{/if}>{$btr->sviat_bundle_tab_settings|escape}</a>
    <a class="bd-tabs__link {if $bd_tab == 'rules'}is-active{/if}" href="{$bd_base|escape}&tab=rules" {if $bd_tab == 'rules'}aria-current="page"{/if}>{$btr->sviat_bundle_tab_rules|escape} <span class="bd-tabs__count">{$bd_state->rules_enabled|escape}/{$bd_state->rules_total|escape}</span></a>
    <a class="bd-tabs__link {if $bd_tab == 'check'}is-active{/if}" href="{$bd_base|escape}&tab=check" {if $bd_tab == 'check'}aria-current="page"{/if}>{$btr->sviat_bundle_tab_check|escape}</a>
</nav>

{if $bd_tab == 'settings'}
    <div class="bd-grid">
        <form method="post" action="{$bd_base|escape}&tab=settings" class="bd-form fn_fast_button">
            <input type="hidden" name="session_id" value="{$smarty.session.id}">
            <input type="hidden" name="bd_action" value="save_settings">

            <section class="boxed bd-card">
                <h2 class="bd-card__title">{$btr->sviat_bundle_section_main|escape}</h2>
                <div class="bd-field">
                    <div class="bd-toggle">
                        <label class="switch switch-default">
                            <input id="bd_enabled" class="switch-input" type="checkbox" name="enabled" value="1" {if $bd_settings->enabled}checked{/if}>
                            <span class="switch-label"></span>
                            <span class="switch-handle"></span>
                        </label>
                        <label for="bd_enabled" class="bd-toggle__text">{$btr->sviat_bundle_enabled|escape}</label>
                        {call name='bd_tip' text=$btr->sviat_bundle_enabled_hint pos='bottom-left'}
                    </div>
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_model_feature">{$btr->sviat_bundle_model_feature|escape} {call name='bd_tip' text=$btr->sviat_bundle_model_feature_tip pos='bottom-left'}</label>
                    <select id="bd_model_feature" name="model_feature_id" class="selectpicker form-control" data-live-search="true" aria-describedby="bd_model_feature_hint">
                        <option value="0">{$btr->sviat_bundle_not_selected|escape}</option>
                        {foreach $bd_options.features as $feature_id => $feature_name}
                            <option value="{$feature_id|escape}" {if $bd_settings->model_feature_id == $feature_id}selected{/if}>{$feature_name|escape}</option>
                        {/foreach}
                    </select>
                    <p class="bd-help" id="bd_model_feature_hint">{$btr->sviat_bundle_model_feature_hint|escape}</p>
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_kind_feature">{$btr->sviat_bundle_kind_feature|escape} {call name='bd_tip' text=$btr->sviat_bundle_kind_feature_tip pos='bottom-left'}</label>
                    <select id="bd_kind_feature" name="kind_feature_id" class="selectpicker form-control" data-live-search="true" aria-describedby="bd_kind_feature_hint">
                        <option value="0">{$btr->sviat_bundle_not_selected|escape}</option>
                        {foreach $bd_options.features as $feature_id => $feature_name}
                            <option value="{$feature_id|escape}" {if $bd_settings->kind_feature_id == $feature_id}selected{/if}>{$feature_name|escape}</option>
                        {/foreach}
                    </select>
                    <p class="bd-help" id="bd_kind_feature_hint">{$btr->sviat_bundle_kind_feature_hint|escape}</p>
                </div>
            </section>

            <section class="boxed bd-card">
                <h2 class="bd-card__title">{$btr->sviat_bundle_section_show|escape}</h2>
                <div class="bd-field">
                    <div class="bd-toggle">
                        <label class="switch switch-default">
                            <input id="bd_cheaper_only" class="switch-input" type="checkbox" name="cheaper_only" value="1" {if $bd_settings->cheaper_only}checked{/if}>
                            <span class="switch-label"></span>
                            <span class="switch-handle"></span>
                        </label>
                        <label for="bd_cheaper_only" class="bd-toggle__text">{$btr->sviat_bundle_cheaper_only|escape}</label>
                    </div>
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_show_limit">{$btr->sviat_bundle_show_limit|escape}</label>
                    <div class="input-group bd-num">
                        <input id="bd_show_limit" class="form-control" type="number" name="show_limit" min="{$bd_settings->min_show_limit|escape}" max="{$bd_settings->max_show_limit|escape}" step="1" required value="{$bd_settings->show_limit|escape}" aria-describedby="bd_show_limit_hint">
                        <span class="input-group-addon">{$btr->sviat_bundle_unit_items|escape}</span>
                    </div>
                    <p class="bd-help" id="bd_show_limit_hint">{$btr->sviat_bundle_show_limit_hint|escape}</p>
                </div>
            </section>

            <section class="boxed bd-card">
                <h2 class="bd-card__title">{$btr->sviat_bundle_section_auto|escape}</h2>
                <div class="bd-field">
                    <div class="bd-toggle">
                        <label class="switch switch-default">
                            <input id="bd_auto_enabled" class="switch-input" type="checkbox" name="auto_enabled" value="1" {if $bd_settings->auto_enabled}checked{/if}>
                            <span class="switch-label"></span>
                            <span class="switch-handle"></span>
                        </label>
                        <label for="bd_auto_enabled" class="bd-toggle__text">{$btr->sviat_bundle_auto_enabled|escape}</label>
                        {call name='bd_tip' text=$btr->sviat_bundle_auto_enabled_tip pos='bottom-left'}
                    </div>
                    <p class="bd-help">{$btr->sviat_bundle_auto_enabled_hint|escape}</p>
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_auto_percent">{$btr->sviat_bundle_auto_percent|escape}</label>
                    <div class="input-group bd-num">
                        <input id="bd_auto_percent" class="form-control" type="number" name="auto_percent" min="0" max="{$bd_settings->max_percent|escape}" step="1" required value="{$bd_settings->auto_percent|escape}" aria-describedby="bd_auto_percent_hint">
                        <span class="input-group-addon">%</span>
                    </div>
                    <p class="bd-help" id="bd_auto_percent_hint">{$btr->sviat_bundle_auto_percent_hint|escape}</p>
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_auto_exclude_kinds">{$btr->sviat_bundle_auto_exclude_kinds|escape}</label>
                    {if $bd_options.kinds}
                        <select id="bd_auto_exclude_kinds" name="auto_exclude_kind_value_ids[]" multiple class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 3" title="{$btr->sviat_bundle_none_selected|escape}" aria-describedby="bd_auto_exclude_kinds_hint">
                            {foreach $bd_options.kinds as $kind_id => $kind_name}
                                <option value="{$kind_id|escape}" {if isset($bd_settings->auto_exclude_kind_value_ids[$kind_id])}selected{/if}>{$kind_name|escape}</option>
                            {/foreach}
                        </select>
                        <p class="bd-help" id="bd_auto_exclude_kinds_hint">{$btr->sviat_bundle_auto_exclude_kinds_hint|escape}</p>
                    {else}
                        <p class="bd-help">{$btr->sviat_bundle_auto_exclude_kinds_empty|escape}</p>
                    {/if}
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_auto_exclude_categories">{$btr->sviat_bundle_auto_exclude_categories|escape}</label>
                    <select id="bd_auto_exclude_categories" name="auto_exclude_category_ids[]" multiple class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 3" title="{$btr->sviat_bundle_none_selected|escape}">
                        {foreach $bd_options.categories as $category}
                            <option value="{$category->id}" {if isset($bd_settings->auto_exclude_category_ids[$category->id])}selected{/if}>{section bd_indent $category->level}– {/section}{$category->name|escape}</option>
                        {/foreach}
                    </select>
                    <p class="bd-help">{$btr->sviat_bundle_auto_exclude_categories_hint|escape}</p>
                </div>
                <div class="bd-field">
                    <label class="heading_label" for="bd_auto_exclude_brands">{$btr->sviat_bundle_auto_exclude_brands|escape}</label>
                    <select id="bd_auto_exclude_brands" name="auto_exclude_brand_ids[]" multiple class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 3" title="{$btr->sviat_bundle_none_selected|escape}">
                        {foreach $bd_options.brands as $brand_id => $brand_name}
                            <option value="{$brand_id|escape}" {if isset($bd_settings->auto_exclude_brand_ids[$brand_id])}selected{/if}>{$brand_name|escape}</option>
                        {/foreach}
                    </select>
                </div>
            </section>

            <div class="bd-actions">
                <button type="submit" class="btn btn_small btn_blue">
                    {include file='svg_icon.tpl' svgId='checked'}
                    <span>{$btr->sviat_bundle_save_settings|escape}</span>
                </button>
            </div>
        </form>

        <aside class="bd-side">
            <section class="boxed bd-card">
                <h2 class="bd-card__title">{$btr->sviat_bundle_section_offers|escape}</h2>
                <p>{if $bd_state->offers}{$btr->sviat_bundle_offers_now|sprintf:$bd_state->offers:$bd_state->products|escape}{else}{$btr->sviat_bundle_offers_none|escape}{/if}</p>
                <p class="bd-help">{if $bd_state->last_rebuild}{$btr->sviat_bundle_last_rebuild|sprintf:$bd_state->last_rebuild_at:$bd_state->last_rebuild.seconds|escape}{else}{$btr->sviat_bundle_last_rebuild_never|escape}{/if}</p>
                {if $bd_state->dirty}<p class="bd-help">{$btr->sviat_bundle_dirty|sprintf:$bd_state->dirty|escape}</p>{/if}
                {if $bd_state->pending}
                    <p class="bd-help">{$btr->sviat_bundle_rebuild_pending_side|escape}</p>
                {elseif $bd_state->configured}
                    <form method="post">
                        <input type="hidden" name="session_id" value="{$smarty.session.id}">
                        <input type="hidden" name="bd_action" value="rebuild_now">
                        <input type="hidden" name="return_tab" value="settings">
                        <button type="submit" class="btn btn_small btn_border-info fn_bd_rebuild">
                            {include file='svg_icon.tpl' svgId='refresh_icon'}
                            <span>{$btr->sviat_bundle_rebuild_now|escape}</span>
                        </button>
                    </form>
                    <p class="bd-help">{$btr->sviat_bundle_rebuild_hint|escape} {call name='bd_tip' text=$btr->sviat_bundle_rebuild_tip pos='bottom-right'}</p>
                {/if}
            </section>
        </aside>
    </div>
    <section class="boxed bd-card bd-report">
        <h2 class="bd-card__title">{$btr->sviat_bundle_section_report|escape} {call name='bd_tip' text=$btr->sviat_bundle_report_note pos='bottom-right'}</h2>
        {if $bd_report.periods[90]->orders}
            <div class="bd-table-wrap">
                <table class="bd-table">
                    <thead>
                        <tr>
                            <th scope="col">{$btr->sviat_bundle_report_period|escape}</th>
                            <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_orders|escape}</th>
                            <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_lines|escape}</th>
                            <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_total|escape}</th>
                            <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_discount|escape}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $bd_report.periods as $period}
                            <tr>
                                <th scope="row">{$btr->sviat_bundle_report_days|sprintf:$period->days|escape}</th>
                                <td class="bd-num-cell">{$period->orders|escape}</td>
                                <td class="bd-num-cell">{$period->lines|escape}</td>
                                <td class="bd-num-cell">{$period->total|convert} {$currency->sign|escape}</td>
                                <td class="bd-num-cell">{$period->discount|convert} {$currency->sign|escape}</td>
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
            {if $bd_report.rules}
                <h3 class="bd-card__subtitle">{$btr->sviat_bundle_report_by_rule|escape}</h3>
                <div class="bd-table-wrap">
                    <table class="bd-table">
                        <thead>
                            <tr>
                                <th scope="col">{$btr->sviat_bundle_report_rule|escape}</th>
                                <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_rule_percent|escape} {call name='bd_tip' text=$btr->sviat_bundle_report_rule_percent_hint pos='bottom-right'}</th>
                                <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_orders|escape}</th>
                                <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_report_total|escape}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $bd_report.rules as $report_rule}
                                <tr>
                                    <th scope="row">{if $report_rule->rule_id === null}{$btr->sviat_bundle_report_auto|escape}{elseif $report_rule->rule_name !== null}{$report_rule->rule_name|escape}{else}{$btr->sviat_bundle_report_deleted_rule|escape}{/if}</th>
                                    <td class="bd-num-cell">{$report_rule->percent|escape}</td>
                                    <td class="bd-num-cell">{$report_rule->orders|escape}</td>
                                    <td class="bd-num-cell">{$report_rule->total|convert} {$currency->sign|escape}</td>
                                </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>
            {/if}
        {else}
            <p class="bd-empty">{$btr->sviat_bundle_report_empty|escape}</p>
        {/if}
    </section>
{/if}

{if $bd_tab == 'rules'}
    {if $bd_edit}
        <section class="boxed bd-card bd-editor">
            <h2 class="bd-card__title">{if $bd_edit->id}{$btr->sviat_bundle_edit_existing|escape}: {$bd_edit->name|escape}{else}{$btr->sviat_bundle_edit_new|escape}{/if}</h2>
            {if $bd_rule_error}
                <div class="alert alert--error bd-alert" role="alert">
                    <div class="alert__content"><div class="alert__title">
                        {if $bd_rule_error == 'name'}{$btr->sviat_bundle_err_rule_name|escape}
                        {elseif $bd_rule_error == 'percent'}{$btr->sviat_bundle_err_rule_percent|escape}
                        {else}{$btr->sviat_bundle_err_rule_offer_kinds|escape}{/if}
                    </div></div>
                </div>
            {/if}
            {if $bd_edit_stale}
                <div class="alert alert--icon alert--warning bd-alert">
                    <div class="alert__content"><p>{$btr->sviat_bundle_edit_stale|escape}</p></div>
                </div>
            {/if}
            {if $bd_edit_has_deleted}
                <div class="alert alert--icon alert--warning bd-alert">
                    <div class="alert__content"><p>{$btr->sviat_bundle_edit_deleted|escape}</p></div>
                </div>
            {/if}
            {if !$bd_options.kinds}
                <div class="alert alert--icon alert--warning bd-alert">
                    <div class="alert__content">
                        <p>{$btr->sviat_bundle_edit_no_kinds|escape} <a href="{$bd_base|escape}&tab=settings">{$btr->sviat_bundle_tab_settings|escape}</a></p>
                    </div>
                </div>
            {else}
                <form method="post" action="{$bd_base|escape}&tab=rules" class="bd-form fn_fast_button">
                    <input type="hidden" name="session_id" value="{$smarty.session.id}">
                    <input type="hidden" name="bd_action" value="save_rule">
                    <input type="hidden" name="id" value="{$bd_edit->id|escape}">

                    <div class="bd-field">
                        <label class="heading_label" for="bd_rule_name">{$btr->sviat_bundle_edit_name|escape}</label>
                        <input id="bd_rule_name" class="form-control" type="text" name="name" maxlength="255" required value="{$bd_edit->name|escape}" aria-describedby="bd_rule_name_hint">
                        <p class="bd-help" id="bd_rule_name_hint">{$btr->sviat_bundle_edit_name_hint|escape}</p>
                    </div>

                    <fieldset class="bd-fieldset">
                        <legend class="bd-card__subtitle">{$btr->sviat_bundle_edit_main|escape} {call name='bd_tip' text=$btr->sviat_bundle_edit_main_hint pos='bottom-left'}</legend>
                        <div class="bd-row">
                            <div class="bd-field">
                                <label class="heading_label" for="bd_rule_main_categories">{$btr->sviat_bundle_edit_main_categories|escape}</label>
                                <select id="bd_rule_main_categories" name="main_category_ids[]" multiple class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 2" title="{$btr->sviat_bundle_edit_any|escape}">
                                    {foreach $bd_edit_deleted->categories as $deleted_id}
                                        <option value="{$deleted_id|escape}" selected>{$btr->sviat_bundle_edit_deleted_option|sprintf:$deleted_id|escape}</option>
                                    {/foreach}
                                    {foreach $bd_options.categories as $category}
                                        <option value="{$category->id}" {if isset($bd_edit->main_category_ids[$category->id])}selected{/if}>{section bd_indent $category->level}– {/section}{$category->name|escape}</option>
                                    {/foreach}
                                </select>
                                <p class="bd-help">{$btr->sviat_bundle_edit_main_categories_hint|escape}</p>
                            </div>
                            <div class="bd-field">
                                <label class="heading_label" for="bd_rule_main_brands">{$btr->sviat_bundle_edit_main_brands|escape}</label>
                                <select id="bd_rule_main_brands" name="main_brand_ids[]" multiple class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 2" title="{$btr->sviat_bundle_edit_any|escape}">
                                    {foreach $bd_edit_deleted->brands as $deleted_id}
                                        <option value="{$deleted_id|escape}" selected>{$btr->sviat_bundle_edit_deleted_option|sprintf:$deleted_id|escape}</option>
                                    {/foreach}
                                    {foreach $bd_options.brands as $brand_id => $brand_name}
                                        <option value="{$brand_id|escape}" {if isset($bd_edit->main_brand_ids[$brand_id])}selected{/if}>{$brand_name|escape}</option>
                                    {/foreach}
                                </select>
                            </div>
                            <div class="bd-field">
                                <label class="heading_label" for="bd_rule_main_kinds">{$btr->sviat_bundle_edit_main_kinds|escape}</label>
                                <select id="bd_rule_main_kinds" name="main_kind_value_ids[]" multiple class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 2" title="{$btr->sviat_bundle_edit_any|escape}">
                                    {foreach $bd_edit_deleted->kinds as $deleted_id}
                                        <option value="{$deleted_id|escape}" selected>{$btr->sviat_bundle_edit_deleted_option|sprintf:$deleted_id|escape}</option>
                                    {/foreach}
                                    {foreach $bd_rule_kinds as $kind_id => $kind_name}
                                        <option value="{$kind_id|escape}" {if isset($bd_edit->main_kind_value_ids[$kind_id])}selected{/if}>{$kind_name|escape}</option>
                                    {/foreach}
                                </select>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset class="bd-fieldset">
                        <legend class="bd-card__subtitle">{$btr->sviat_bundle_edit_offer|escape}</legend>
                        <div class="bd-row">
                            <div class="bd-field bd-field--wide">
                                <label class="heading_label" for="bd_rule_offer_kinds">{$btr->sviat_bundle_edit_offer_kinds|escape} {call name='bd_tip' text=$btr->sviat_bundle_edit_offer_kinds_tip pos='bottom-left'}</label>
                                <select id="bd_rule_offer_kinds" name="offer_kind_value_ids[]" multiple required class="selectpicker form-control" data-live-search="true" data-size="10" data-selected-text-format="count > 3" title="{$btr->sviat_bundle_edit_choose|escape}" aria-describedby="bd_rule_offer_kinds_hint">
                                    {foreach $bd_rule_kinds as $kind_id => $kind_name}
                                        <option value="{$kind_id|escape}" {if isset($bd_edit->offer_kind_value_ids[$kind_id])}selected{/if}>{$kind_name|escape}</option>
                                    {/foreach}
                                </select>
                                <p class="bd-help" id="bd_rule_offer_kinds_hint">{$btr->sviat_bundle_edit_offer_kinds_hint|escape}</p>
                            </div>
                            <div class="bd-field">
                                <label class="heading_label" for="bd_rule_percent">{$btr->sviat_bundle_edit_percent|escape} {call name='bd_tip' text=$btr->sviat_bundle_edit_percent_tip pos='bottom-right'}</label>
                                <div class="input-group bd-num">
                                    <input id="bd_rule_percent" class="form-control" type="number" name="percent" min="0" max="50" step="1" required value="{$bd_edit->percent|escape}" aria-describedby="bd_rule_percent_hint">
                                    <span class="input-group-addon">%</span>
                                </div>
                                <p class="bd-help" id="bd_rule_percent_hint">{$btr->sviat_bundle_edit_percent_hint|escape}</p>
                            </div>
                        </div>
                        <div class="bd-field">
                            <div class="bd-toggle">
                                <label class="switch switch-default">
                                    <input id="bd_rule_universal" class="switch-input fn_bd_universal" type="checkbox" name="universal" value="1" {if $bd_edit->universal}checked{/if}>
                                    <span class="switch-label"></span>
                                    <span class="switch-handle"></span>
                                </label>
                                <label for="bd_rule_universal" class="bd-toggle__text">{$btr->sviat_bundle_edit_universal|escape}</label>
                                {call name='bd_tip' text=$btr->sviat_bundle_edit_universal_tip pos='bottom-left'}
                            </div>
                            <p class="bd-help">{$btr->sviat_bundle_edit_universal_hint|escape}</p>
                        </div>
                        <div class="bd-field bd-universal-category fn_bd_universal_category" {if !$bd_edit->universal}hidden{/if}>
                            <label class="heading_label" for="bd_rule_universal_category">{$btr->sviat_bundle_edit_universal_category|escape}</label>
                            <select id="bd_rule_universal_category" name="universal_category_id" class="selectpicker form-control" data-live-search="true" data-size="10">
                                <option value="">{$btr->sviat_bundle_not_selected|escape}</option>
                                {if $bd_edit_deleted->universal_category}
                                    <option value="{$bd_edit_deleted->universal_category|escape}" selected>{$btr->sviat_bundle_edit_deleted_option|sprintf:$bd_edit_deleted->universal_category|escape}</option>
                                {/if}
                                {foreach $bd_options.categories as $category}
                                    <option value="{$category->id}" {if $bd_edit->universal_category_id == $category->id}selected{/if}>{section bd_indent $category->level}– {/section}{$category->name|escape}</option>
                                {/foreach}
                            </select>
                            <p class="bd-help">{$btr->sviat_bundle_edit_universal_category_hint|escape}</p>
                        </div>
                    </fieldset>

                    <div class="bd-field">
                        <div class="bd-toggle">
                            <label class="switch switch-default">
                                <input id="bd_rule_enabled" class="switch-input" type="checkbox" name="enabled" value="1" {if $bd_edit->enabled}checked{/if}>
                                <span class="switch-label"></span>
                                <span class="switch-handle"></span>
                            </label>
                            <label for="bd_rule_enabled" class="bd-toggle__text">{$btr->sviat_bundle_edit_enabled|escape}</label>
                        </div>
                    </div>

                    <div class="bd-actions">
                        <button type="submit" class="btn btn_small btn_blue">
                            {include file='svg_icon.tpl' svgId='checked'}
                            <span>{$btr->sviat_bundle_save_rule|escape}</span>
                        </button>
                        <a class="btn btn_small btn_border-info" href="{$bd_base|escape}&tab=rules">{$btr->sviat_bundle_edit_cancel|escape}</a>
                    </div>
                </form>
            {/if}
        </section>
    {else}
        <div class="bd-toolbar">
            <p class="bd-help bd-toolbar__text">{$btr->sviat_bundle_rules_intro|escape}</p>
            {if $bd_rules}
                <a class="btn btn_small btn-info" href="{$bd_base|escape}&tab=rules&edit=new">
                    {include file='svg_icon.tpl' svgId='plus'}
                    <span>{$btr->sviat_bundle_rules_add|escape}</span>
                </a>
            {/if}
        </div>

        {if $bd_rules && !$bd_state->kind_configured}
            <div class="alert alert--icon alert--warning bd-alert">
                <div class="alert__content"><p>{$btr->sviat_bundle_rules_no_kind_feature|escape}</p></div>
            </div>
        {/if}
        {if !$bd_rules}
            <section class="boxed bd-card bd-empty-card">
                <p class="bd-empty__title">{$btr->sviat_bundle_rules_empty|escape} {if $bd_state->auto_enabled}{$btr->sviat_bundle_rules_empty_auto|escape}{/if}</p>
                <p class="bd-help">{$btr->sviat_bundle_rules_empty_hint|escape}</p>
                <a class="btn btn_small btn_blue" href="{$bd_base|escape}&tab=rules&edit=new">
                    {include file='svg_icon.tpl' svgId='plus'}
                    <span>{$btr->sviat_bundle_rules_add_first|escape}</span>
                </a>
            </section>
        {else}
            <form method="post" action="{$bd_base|escape}&tab=rules" class="fn_bd_toggle_form" hidden>
                <input type="hidden" name="session_id" value="{$smarty.session.id}">
                <input type="hidden" name="bd_action" value="rule_toggle">
                <input type="hidden" name="toggle_rule" value="">
            </form>
            <form method="post" action="{$bd_base|escape}&tab=rules" class="fn_form_list fn_fast_button bd-rules">
                <input type="hidden" name="session_id" value="{$smarty.session.id}">
                <input type="hidden" name="bd_action" value="rules_list">
                <p class="bd-help">{$btr->sviat_bundle_rules_order_hint|escape}</p>
                <div class="okay_list bd-list">
                    <div class="okay_list_head">
                        <div class="okay_list_heading okay_list_drag"></div>
                        <div class="okay_list_heading okay_list_check">
                            <input class="hidden_check fn_check_all" type="checkbox" id="bd_check_all_1" value="">
                            <label class="okay_ckeckbox" for="bd_check_all_1"></label>
                        </div>
                        <div class="okay_list_heading bd-col-name">{$btr->general_name|escape}</div>
                        <div class="okay_list_heading bd-col-percent">{$btr->sviat_bundle_rule_discount|escape}</div>
                        <div class="okay_list_heading bd-col-status">{$btr->general_enable|escape}</div>
                        <div class="okay_list_heading okay_list_close"></div>
                    </div>
                    <div class="okay_list_body sortable">
                        {foreach $bd_rules as $rule}
                            <div class="fn_row okay_list_body_item fn_sort_item {if !$rule->enabled}bd-rule--off{/if}">
                                <div class="okay_list_row">
                                    <input type="hidden" name="positions[{$rule->id}]" value="1">
                                    <div class="okay_list_boding okay_list_drag move_zone">
                                        {include file='svg_icon.tpl' svgId='drag_vertical'}
                                    </div>
                                    <div class="okay_list_boding okay_list_check">
                                        <input class="hidden_check" type="checkbox" id="bd_rule_{$rule->id}" name="check[]" value="{$rule->id}">
                                        <label class="okay_ckeckbox" for="bd_rule_{$rule->id}"></label>
                                    </div>
                                    <div class="okay_list_boding bd-col-name okay_list_rule_name">
                                        <a class="link text_600" href="{$bd_base|escape}&tab=rules&edit={$rule->id}">{$rule->name|escape}</a>
                                        <div class="bd-rule__summary">
                                            {if $rule->main_any}{$btr->sviat_bundle_rule_any_product|escape}{else}{$btr->sviat_bundle_rule_for|escape}{/if}
                                            {if $rule->main_categories}<span class="bd-rule__part">{$btr->sviat_bundle_rule_categories|escape} {$rule->main_categories|escape}</span>{/if}
                                            {if $rule->main_brands}<span class="bd-rule__part">{$btr->sviat_bundle_rule_brands|escape} {$rule->main_brands|escape}</span>{/if}
                                            {if $rule->main_kinds}<span class="bd-rule__part">{$btr->sviat_bundle_rule_kinds|escape} {$rule->main_kinds|escape}</span>{/if}
                                            → {$btr->sviat_bundle_rule_offer|escape} <strong>{$rule->offer_kinds|default:'—'|escape}</strong>
                                            {if $rule->universal}<span class="bd-tag">{$btr->sviat_bundle_rule_universal_badge|escape}{if $rule->universal_category} · {$rule->universal_category|escape}{/if}</span>{/if}
                                        </div>
                                        {if $rule->deleted_state == 'stale'}
                                            <p class="bd-rule__stale">{$btr->sviat_bundle_rule_deleted|escape}</p>
                                        {elseif $rule->deleted_state == 'partial'}
                                            <p class="bd-rule__stale">{$btr->sviat_bundle_rule_partly_deleted|escape}</p>
                                        {/if}
                                        {if $rule->kinds_state == 'stale'}
                                            <p class="bd-rule__stale">{$btr->sviat_bundle_rule_stale|escape}</p>
                                        {elseif $rule->kinds_state == 'partial'}
                                            <p class="bd-rule__stale">{$btr->sviat_bundle_rule_partly_stale|escape}</p>
                                        {/if}
                                    </div>
                                    <div class="okay_list_boding bd-col-percent"><span class="bd-percent">−{$rule->percent|escape} %</span></div>
                                    <div class="okay_list_boding bd-col-status">
                                        <label class="switch switch-default">
                                            <input class="switch-input fn_bd_toggle_rule" type="checkbox" data-rule="{$rule->id}" aria-label="{if $rule->enabled}{$btr->sviat_bundle_rule_toggle_off|escape}{else}{$btr->sviat_bundle_rule_toggle_on|escape}{/if}" {if $rule->enabled}checked{/if}>
                                            <span class="switch-label"></span>
                                            <span class="switch-handle"></span>
                                        </label>
                                    </div>
                                    <div class="okay_list_boding okay_list_close">
                                        <button type="button" data-hint="{$btr->sviat_bundle_rule_delete|escape}" aria-label="{$btr->sviat_bundle_rule_delete|escape}" class="btn_close fn_remove hint-bottom-right-t-info-s-small-mobile hint-anim" data-toggle="modal" data-target="#fn_action_modal" onclick="success_action($(this));">
                                            {include file='svg_icon.tpl' svgId='trash'}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        {/foreach}
                    </div>
                    <div class="okay_list_footer fn_action_block">
                        <div class="okay_list_foot_left">
                            <div class="okay_list_heading okay_list_check">
                                <input class="hidden_check fn_check_all" type="checkbox" id="bd_check_all_2" value="">
                                <label class="okay_ckeckbox" for="bd_check_all_2"></label>
                            </div>
                            <div class="okay_list_option">
                                <select name="action" class="selectpicker form-control">
                                    <option value="enable">{$btr->general_do_enable|escape}</option>
                                    <option value="disable">{$btr->general_do_disable|escape}</option>
                                    <option value="delete">{$btr->general_delete|escape}</option>
                                </select>
                            </div>
                        </div>
                        <div class="bd-actions">
                            <button type="submit" name="save_order" value="1" class="btn btn_small btn_border-info">
                                {include file='svg_icon.tpl' svgId='sorts'}
                                <span>{$btr->sviat_bundle_rules_save_order|escape}</span>
                            </button>
                            <button type="submit" class="btn btn_small btn_blue">
                                {include file='svg_icon.tpl' svgId='checked'}
                                <span>{$btr->general_apply|escape}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        {/if}
    {/if}
{/if}

{if $bd_tab == 'check'}
    <section class="boxed bd-card">
        <form method="get" action="index.php" class="bd-search" role="search">
            <input type="hidden" name="controller" value="Sviat.BundleDeals.BundleDealsAdmin">
            <input type="hidden" name="tab" value="check">
            <label class="heading_label" for="bd_q">{$btr->sviat_bundle_check_label|escape}</label>
            <div class="bd-search__row">
                <input id="bd_q" class="form-control" type="search" name="q" maxlength="255" value="{$bd_query|escape}" placeholder="{$btr->sviat_bundle_check_placeholder|escape}" autofocus>
                <button type="submit" class="btn btn_small btn_blue">
                    {include file='svg_icon.tpl' svgId='search'}
                    <span>{$btr->sviat_bundle_check_submit|escape}</span>
                </button>
            </div>
            <p class="bd-help">{$btr->sviat_bundle_check_intro|escape}</p>
        </form>
    </section>

    {if $bd_query !== '' && !$bd_check}
        <section class="boxed bd-card">
            {if $bd_found}
                <p>{$btr->sviat_bundle_check_choose|escape}</p>
                <ul class="bd-found">
                    {foreach $bd_found as $found}
                        <li><a class="link" href="{$bd_base|escape}&tab=check&q={$bd_query|escape:'url'}&product_id={$found->id}">{$found->name|escape}</a> <span class="text_grey">#{$found->id}</span></li>
                    {/foreach}
                </ul>
            {else}
                <p class="bd-empty">{$btr->sviat_bundle_check_not_found|escape}</p>
            {/if}
        </section>
    {/if}

    {if $bd_check}
        {if !$bd_check.main}
            <section class="boxed bd-card"><p class="bd-empty">{$btr->sviat_bundle_check_not_found|escape}</p></section>
        {else}
            {$bd_main = $bd_check.main}
            <section class="boxed bd-card bd-main">
                <div class="bd-main__head">
                    <h2 class="bd-card__title">{$bd_main->name|escape}</h2>
                    <a class="link" href="index.php?controller=ProductAdmin&id={$bd_main->id}" target="_blank" rel="noopener">{$btr->sviat_bundle_check_open_admin|escape}</a>
                </div>
                <dl class="bd-facts">
                    {if $bd_main->variant}
                        <div><dt>{$btr->sviat_bundle_check_sku|escape}</dt><dd>{$bd_main->variant->sku|default:'—'|escape}</dd></div>
                        <div><dt>{$btr->sviat_bundle_check_price|escape}</dt><dd>{$bd_main->variant->price|convert} {$currency->sign|escape}</dd></div>
                    {/if}
                    <div><dt>{$btr->sviat_bundle_check_kind|escape}</dt><dd>{$bd_check_kind|default:'—'|escape}</dd></div>
                    <div><dt>{$btr->sviat_bundle_check_models|escape}</dt><dd>{$bd_check_models|default:0|escape}</dd></div>
                </dl>
                {if !$bd_main->visible || $bd_check.no_variant || $bd_check.main_sold_out || ($bd_state->configured && !$bd_check_models) || !$bd_state->enabled || $bd_state->pending}
                    <div class="alert alert--icon alert--warning bd-alert">
                        <div class="alert__content">
                            {if !$bd_main->visible}<p>{$btr->sviat_bundle_check_main_hidden|escape}</p>{/if}
                            {if $bd_check.no_variant}<p>{$btr->sviat_bundle_check_no_variant|escape}</p>{/if}
                            {if $bd_check.main_sold_out}<p>{$btr->sviat_bundle_check_main_sold_out|escape}</p>{/if}
                            {if $bd_state->configured && !$bd_check_models}<p>{$btr->sviat_bundle_check_no_models|escape}</p>{/if}
                            {if !$bd_state->enabled}<p>{$btr->sviat_bundle_check_disabled|escape}</p>{/if}
                            {if $bd_state->pending}<p>{$btr->sviat_bundle_check_pending|escape}</p>{/if}
                        </div>
                    </div>
                {/if}
            </section>

            <section class="boxed bd-card">
                <h2 class="bd-card__title">{$btr->sviat_bundle_check_shown|escape}</h2>
                {if $bd_check.offers}
                    <div class="bd-table-wrap">
                        <table class="bd-table">
                            <thead>
                                <tr>
                                    <th scope="col">{$btr->sviat_bundle_check_col_product|escape}</th>
                                    <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_check_col_price|escape}</th>
                                    <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_check_col_bundle_price|escape}</th>
                                    <th scope="col" class="bd-num-cell">{$btr->sviat_bundle_check_col_percent|escape}</th>
                                    <th scope="col">{$btr->sviat_bundle_check_col_source|escape}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {foreach $bd_check.offers as $offer}
                                    {$offer_info = $bd_check.candidates[$offer->id]|default:null}
                                    <tr>
                                        <td><a class="link" href="index.php?controller=ProductAdmin&id={$offer->id}" target="_blank" rel="noopener">{$offer->name|escape}</a>{if $offer->variant->sku} <span class="text_grey">{$offer->variant->sku|escape}</span>{/if}</td>
                                        <td class="bd-num-cell">{$offer->variant->price|convert} {$currency->sign|escape}</td>
                                        <td class="bd-num-cell"><strong>{$offer->bundle_price|convert} {$currency->sign|escape}</strong></td>
                                        <td class="bd-num-cell">{if $offer->saving_shown !== null}−{$offer->saving_shown|escape} {$currency->sign|escape} <span class="text_grey">({$offer->bundle_percent|escape} %)</span>{else}—{/if}</td>
                                        <td>{if !$offer_info || $offer_info->rule_id === null}{$btr->sviat_bundle_check_auto|escape}{elseif $offer_info->rule_name !== null}<a class="link" href="{$bd_base|escape}&tab=rules&edit={$offer_info->rule_id|escape}">{$offer_info->rule_name|escape}</a>{else}{$btr->sviat_bundle_check_deleted_rule|escape}{/if}</td>
                                    </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                {else}
                    {if !$bd_check.main_sold_out}<p class="bd-empty">{$btr->sviat_bundle_check_shown_empty|escape}</p>{/if}
                    <p class="bd-help">{if $bd_check.no_variant}{$btr->sviat_bundle_check_no_variant_hint|escape}{elseif $bd_check.main_sold_out}{$btr->sviat_bundle_check_main_sold_out_hint|escape}{elseif $bd_check.candidates}{$btr->sviat_bundle_check_shown_empty_hint|escape}{else}{$btr->sviat_bundle_check_no_candidates_hint|escape}{/if}</p>
                {/if}
            </section>

            {if $bd_check.reserve}
                <section class="boxed bd-card">
                    <h2 class="bd-card__title">{$btr->sviat_bundle_check_reserve|escape}</h2>
                    <p class="bd-help">{$btr->sviat_bundle_check_reserve_hint|escape}</p>
                    <ul class="bd-found">
                        {foreach $bd_check.reserve as $reserve}
                            <li><a class="link" href="index.php?controller=ProductAdmin&id={$reserve->id}" target="_blank" rel="noopener">{$reserve->name|default:$btr->sviat_bundle_check_no_name|escape}</a> <span class="text_grey">{$reserve->sku|escape}</span> · −{$reserve->percent|escape} %</li>
                        {/foreach}
                    </ul>
                </section>
            {/if}

            {if $bd_check.rejected}
                <section class="boxed bd-card">
                    <h2 class="bd-card__title">{$btr->sviat_bundle_check_rejected|escape}</h2>
                    <div class="bd-table-wrap">
                        <table class="bd-table">
                            <thead>
                                <tr>
                                    <th scope="col">{$btr->sviat_bundle_check_col_product|escape}</th>
                                    <th scope="col">{$btr->sviat_bundle_check_col_reason|escape}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {foreach $bd_check.rejected as $rejected_id => $reason}
                                    {$rejected = $bd_check.candidates[$rejected_id]}
                                    <tr>
                                        <td><a class="link" href="index.php?controller=ProductAdmin&id={$rejected->id}" target="_blank" rel="noopener">{$rejected->name|default:$btr->sviat_bundle_check_no_name|escape}</a> <span class="text_grey">{$rejected->sku|escape}</span></td>
                                        <td>{$btr->getTranslation("sviat_bundle_reason_`$reason`")|escape}</td>
                                    </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                </section>
            {/if}

            <section class="boxed bd-card">
                <h2 class="bd-card__title">{$btr->sviat_bundle_check_pair_title|escape}</h2>
                <form method="get" action="index.php" class="bd-search">
                    <input type="hidden" name="controller" value="Sviat.BundleDeals.BundleDealsAdmin">
                    <input type="hidden" name="tab" value="check">
                    <input type="hidden" name="q" value="{$bd_query|escape}">
                    <input type="hidden" name="product_id" value="{$bd_main->id}">
                    <div class="bd-search__row">
                        <input class="form-control" type="search" name="pair" maxlength="255" value="{$bd_pair_query|escape}" placeholder="{$btr->sviat_bundle_check_pair_placeholder|escape}" aria-label="{$btr->sviat_bundle_check_pair_title|escape}">
                        <button type="submit" class="btn btn_small btn_border-info">
                            {include file='svg_icon.tpl' svgId='help_icon'}
                            <span>{$btr->sviat_bundle_check_pair_submit|escape}</span>
                        </button>
                    </div>
                </form>
                {if $bd_pair}
                    <div class="bd-pair" role="status">
                        <strong>{$bd_pair->product->name|escape}</strong>:
                        {if $bd_pair->reason === null}{$btr->sviat_bundle_check_pair_ok|escape}{else}{$btr->getTranslation("sviat_bundle_reason_`$bd_pair->reason`")|escape}{/if}
                    </div>
                {elseif $bd_pair_query !== ''}
                    {if $bd_pair_found}
                        <p>{$btr->sviat_bundle_check_pair_choose|escape}</p>
                        <ul class="bd-found">
                            {foreach $bd_pair_found as $found}
                                <li><a class="link" href="{$bd_base|escape}&tab=check&q={$bd_query|escape:'url'}&product_id={$bd_main->id}&pair={$found->id}">{$found->name|escape}</a> <span class="text_grey">#{$found->id}</span></li>
                            {/foreach}
                        </ul>
                    {else}
                        <p class="bd-empty">{$btr->sviat_bundle_check_not_found|escape}</p>
                    {/if}
                {/if}
            </section>
        {/if}
    {/if}
{/if}

<script>
    $(function () {
        // Не ajax-перемикач ядра: зміна правила мусить поставити повний перерахунок, тож іде POST.
        // Власна форма лише з id: відмічені рядки, дія над ними й порядок зі списку з ним не підуть.
        $('.fn_bd_toggle_rule').on('change', function () {
            var $form = $('.fn_bd_toggle_form');
            $form.find('input[name=toggle_rule]').val($(this).data('rule'));
            $form.trigger('submit');
        });
        $('.fn_bd_universal').on('change', function () {
            $('.fn_bd_universal_category').prop('hidden', !this.checked);
        });
        // Перерахунок триває до хвилини: блокуємо кнопку, щоб не відправити двічі.
        $('.fn_bd_rebuild').closest('form').on('submit', function () {
            $(this).find('.fn_bd_rebuild').prop('disabled', true).attr('aria-busy', 'true');
        });
    });
</script>

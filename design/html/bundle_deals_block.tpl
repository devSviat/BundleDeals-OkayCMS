{* Блок «Разом дешевше». Ціни в data-* — в основній валюті, JS переводить їх у поточну так само, як |convert. *}
<div class="block sviat_bundle_section">
    <div class="block--boxed block--border sviat_bundle fn_sviat_bundle"
         data-main-product="{$sviat_bundle_product->id}"
         data-main-variants="{$sviat_bundle_main_variants|escape}"
         data-cart-main-variants="{$sviat_bundle_cart_main_variants|escape}"
         data-show-limit="{$sviat_bundle_show_limit|escape}"
         data-rate-from="{$currency->rate_from|escape}"
         data-rate-to="{$currency->rate_to|escape}"
         data-cents="{$currency->cents|escape}"
         data-decimals-point="{$settings->decimals_point|escape}"
         data-thousands-separator="{$settings->thousands_separator|escape}">
        <div class="sviat_bundle__head">
            {if $sviat_bundle_has_discount}
                <h2 class="sviat_bundle__title" data-language="sviat_bundle__title">{$lang->sviat_bundle__title|escape}</h2>
                {if $sviat_bundle_compatible_only}
                    <div class="sviat_bundle__subtitle" data-language="sviat_bundle__subtitle">{$lang->sviat_bundle__subtitle|escape}</div>
                {else}
                    <div class="sviat_bundle__subtitle" data-language="sviat_bundle__subtitle_universal">{$lang->sviat_bundle__subtitle_universal|escape}</div>
                {/if}
            {else}
                {if $sviat_bundle_compatible_only}
                    <h2 class="sviat_bundle__title" data-language="sviat_bundle__title_advice">{$lang->sviat_bundle__title_advice|escape}</h2>
                {else}
                    <h2 class="sviat_bundle__title" data-language="sviat_bundle__title_advice_universal">{$lang->sviat_bundle__title_advice_universal|escape}</h2>
                {/if}
            {/if}
        </div>

        <div class="sviat_bundle__body">
            <ul class="sviat_bundle__list">
                <li class="sviat_bundle__item sviat_bundle__item--main fn_sviat_bundle_main_row" data-in-cart="{if isset($sviat_bundle_cart_ids[$sviat_bundle_product->id])}1{else}0{/if}">
                    <span class="sviat_bundle__check">
                        <span class="sviat_bundle__box sviat_bundle__box--fixed" aria-hidden="true"></span>
                    </span>
                    <span class="sviat_bundle__image">
                        {if $sviat_bundle_product->image->filename}
                            <img src="{$sviat_bundle_product->image->filename|resize:70:70}" alt="" width="48" height="48" loading="lazy">
                        {else}
                            {include file="svg.tpl" svgId="no_image"}
                        {/if}
                    </span>
                    <span class="sviat_bundle__info">
                        <span class="sviat_bundle__name">{$sviat_bundle_product->name|escape}</span>
                        {if $sviat_bundle_product->variant->sku}
                            <span class="sviat_bundle__sku"><span class="sviat_bundle__sku_label"><span data-language="product_sku">{$lang->product_sku|escape}</span>: </span>{$sviat_bundle_product->variant->sku|escape}</span>
                        {/if}
                        <span class="sviat_bundle__tags">
                            <span class="sviat_bundle__tag" data-language="sviat_bundle__this_item">{$lang->sviat_bundle__this_item|escape}</span>
                            <span class="sviat_bundle__tag sviat_bundle__tag--cart" data-language="sviat_bundle__in_cart">{$lang->sviat_bundle__in_cart|escape}</span>
                            <span class="sviat_bundle__tag sviat_bundle__tag--sold" data-language="sviat_bundle__sold_out">{$lang->sviat_bundle__sold_out|escape}</span>
                        </span>
                    </span>
                    <span class="sviat_bundle__prices">
                        <span class="sviat_bundle__price"><span class="fn_sviat_bundle_main_price">{$sviat_bundle_product->variant->price|convert}</span> <span class="currency">{$currency->sign|escape}</span></span>
                    </span>
                </li>
                {foreach $sviat_bundle_offers as $offer}
                    <li class="sviat_bundle__item fn_sviat_bundle_offer_row{if $offer->bundle_off} sviat_bundle__item--off hidden-xs-up{/if}" data-product="{$offer->id}" data-in-cart="{if isset($sviat_bundle_cart_ids[$offer->id])}1{else}0{/if}"{if $offer->bundle_main_variant_ids !== null} data-main-variants="{$offer->bundle_main_variant_ids|escape}"{/if}>
                        <label class="sviat_bundle__check">
                            <input type="checkbox" class="fn_sviat_bundle_offer" value="{$offer->variant->id}"
                                   data-product="{$offer->id}"
                                   data-price="{$offer->variant->price|escape}" data-bundle-price="{$offer->bundle_price|escape}"
                                   aria-label="{$offer->name|escape}"{if isset($sviat_bundle_checked[$offer->id])} checked{/if}{if isset($sviat_bundle_cart_ids[$offer->id])} disabled{/if}>
                            <span class="sviat_bundle__box" aria-hidden="true"></span>
                        </label>
                        <a class="sviat_bundle__image" href="{url_generator route='product' url=$offer->url}" tabindex="-1" aria-hidden="true">
                            {if $offer->image->filename}
                                <img src="{$offer->image->filename|resize:70:70}" alt="" width="48" height="48" loading="lazy">
                            {else}
                                {include file="svg.tpl" svgId="no_image"}
                            {/if}
                        </a>
                        <span class="sviat_bundle__info">
                            <a class="sviat_bundle__name" href="{url_generator route='product' url=$offer->url}">{$offer->name|escape}</a>
                            {if $offer->variant->sku}
                                <span class="sviat_bundle__sku"><span class="sviat_bundle__sku_label"><span data-language="product_sku">{$lang->product_sku|escape}</span>: </span>{$offer->variant->sku|escape}</span>
                            {/if}
                            <span class="sviat_bundle__tags">
                                <span class="sviat_bundle__tag sviat_bundle__tag--cart" data-language="sviat_bundle__in_cart">{$lang->sviat_bundle__in_cart|escape}</span>
                                <span class="sviat_bundle__tag sviat_bundle__tag--sold" data-language="sviat_bundle__sold_out">{$lang->sviat_bundle__sold_out|escape}</span>
                            </span>
                        </span>
                        <span class="sviat_bundle__prices">
                            {if $offer->bundle_saving_shown}
                                <del class="sviat_bundle__old">{$offer->variant->price|convert} <span class="currency">{$currency->sign|escape}</span></del>
                            {/if}
                            <span class="sviat_bundle__price">{$offer->bundle_price|convert} <span class="currency">{$currency->sign|escape}</span></span>
                        </span>
                    </li>
                {/foreach}
            </ul>

            <div class="sviat_bundle__footer">
                <div class="sviat_bundle__summary" aria-live="polite">
                    <div class="sviat_bundle__total">
                        <span class="sviat_bundle__total_label" data-language="sviat_bundle__total">{$lang->sviat_bundle__total|escape}</span>
                        <b class="sviat_bundle__total_price"><span class="fn_sviat_bundle_total">{$sviat_bundle_total|convert}</span> <span class="currency">{$currency->sign|escape}</span></b>
                        <del class="sviat_bundle__before fn_sviat_bundle_before_wrap{if !$sviat_bundle_show_saving} hidden-xs-up{/if}"><span class="fn_sviat_bundle_before">{$sviat_bundle_total_before|convert}</span> <span class="currency">{$currency->sign|escape}</span></del>
                    </div>
                    <div class="sviat_bundle__saving fn_sviat_bundle_saving_wrap{if !$sviat_bundle_show_saving} hidden-xs-up{/if}">
                        <span data-language="sviat_bundle__saving">{$lang->sviat_bundle__saving|escape}</span>
                        <span class="fn_sviat_bundle_saving">{$sviat_bundle_saving|escape}</span> <span class="currency">{$currency->sign|escape}</span>
                    </div>
                </div>
                <div class="sviat_bundle__actions">
                    <button type="button" class="product-page__button button--blick sviat_bundle__button fn_sviat_bundle_add">
                        {include file="svg.tpl" svgId="btn-shop-cart"}
                        <span class="fn_sviat_bundle_add_label" data-language="sviat_bundle__add">{$lang->sviat_bundle__add|escape}</span>
                    </button>
                    <a class="product-page__button sviat_bundle__button sviat_bundle__button--cart fn_sviat_bundle_go_cart hidden-xs-up" href="{url_generator route='cart'}" data-language="sviat_bundle__go_cart">{$lang->sviat_bundle__go_cart|escape}</a>
                </div>
            </div>
        </div>
        {if $sviat_bundle_has_discount}
            <p class="sviat_bundle__note" data-language="sviat_bundle__note">{$lang->sviat_bundle__note|escape}</p>
        {/if}
        <div class="sviat_bundle__error fn_sviat_bundle_error hidden-xs-up" role="alert">
            <span class="fn_sviat_bundle_error_sold hidden-xs-up" data-language="sviat_bundle__error_sold_out">{$lang->sviat_bundle__error_sold_out|escape}</span>
            <span class="fn_sviat_bundle_error_main_sold hidden-xs-up" data-language="sviat_bundle__error_main_sold">{$lang->sviat_bundle__error_main_sold|escape}</span>
            <span class="fn_sviat_bundle_error_sold_in_cart hidden-xs-up" data-language="sviat_bundle__error_sold_in_cart">{$lang->sviat_bundle__error_sold_in_cart|escape}</span>
            <span class="fn_sviat_bundle_error_network hidden-xs-up" data-language="sviat_bundle__error_network">{$lang->sviat_bundle__error_network|escape}</span>
            <span class="fn_sviat_bundle_error_partial hidden-xs-up" data-language="sviat_bundle__error_partial">{$lang->sviat_bundle__error_partial|escape}</span>
        </div>
    </div>
</div>

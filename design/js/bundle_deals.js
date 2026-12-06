/* «Разом дешевше»: перерахунок суми за галочками й варіантом основного, «Купити разом».
   Кошик змінює звичайний запит ядра add_citem, той самий, що й кнопка «Купити»:
   нової точки входу немає, а модуль Analytics бачить кожне додавання. */
(function ($) {
  "use strict";

  function block() {
    return $(".fn_sviat_bundle").first();
  }

  function mainForm($block) {
    return $block.closest(".fn_product").find("form.fn_variants").not(".preview_form").first();
  }

  function mainVariants($block) {
    var variants = $block.data("mainVariants");
    return variants && typeof variants === "object" ? variants : {};
  }

  function selectedMainVariantId($block) {
    var $form = mainForm($block),
      $checked = $form.find("input[name=variant]:checked");
    if ($checked.length) {
      return String($checked.val());
    }
    return String($form.find("[name=variant]").first().val() || "");
  }

  function cents($block) {
    return parseInt($block.data("cents"), 10) || 0;
  }

  /* Як Money::convert без форматування: ціна × rate_from / rate_to, округлена до копійок валюти. */
  function toCurrency($block, mainCurrencyAmount) {
    var rateFrom = parseFloat($block.data("rateFrom")) || 1,
      rateTo = parseFloat($block.data("rateTo")) || 1,
      factor = Math.pow(10, cents($block));
    return Math.round((mainCurrencyAmount * rateFrom) / rateTo * factor) / factor;
  }

  /* number_format з налаштуваннями магазину. */
  function formatNumber($block, value) {
    var parts = value.toFixed(cents($block)).split(".");
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, String($block.attr("data-thousands-separator")));
    return parts.length > 1 ? parts[0] + String($block.attr("data-decimals-point")) + parts[1] : parts[0];
  }

  function formatPrice($block, mainCurrencyAmount) {
    return formatNumber($block, toCurrency($block, mainCurrencyAmount));
  }

  function cartMainVariants($block) {
    var ids = String($block.attr("data-cart-main-variants") || "");
    return ids === "" ? [] : ids.split(",");
  }

  function offerRow($input) {
    return $input.closest(".fn_sviat_bundle_offer_row");
  }

  function offerInCart($input) {
    return String(offerRow($input).attr("data-in-cart")) === "1";
  }

  /* «Лише дешевші»: data-main-variants — варіанти основного, з якими кошик дасть ціну набору.
     З дешевшим варіантом пропозицію не показуємо, як і на сервері для такого варіанта. */
  function offerFitsMain($row, mainVariantId) {
    var allowed = $row.attr("data-main-variants");
    return allowed === undefined || $.inArray(mainVariantId, allowed.split(",")) !== -1;
  }

  /* Ціну набору тримає варіант основного, уже доданий у кошик: кошик міряє «лише дешевші»
     найдорожчим із них. Без такого варіанта кнопка додає обраний, інакше кошик не дасть показаної ціни. */
  function cartMainCovers($block, $row) {
    var inCart = cartMainVariants($block),
      allowed = $row.attr("data-main-variants");
    if (allowed === undefined) {
      return inCart.length > 0;
    }
    allowed = allowed.split(",");
    return $.grep(inCart, function (id) {
      return $.inArray(id, allowed) !== -1;
    }).length > 0;
  }

  function mainNeeded($block, $chosen) {
    return cartMainVariants($block).length === 0 || $chosen.filter(function () {
      return !cartMainCovers($block, offerRow($(this)));
    }).length > 0;
  }

  /* Відмічені й доступні: розпродані під час додавання й приховані за варіантом основного не рахуємо. */
  function chosenOffers($block) {
    return $block.find(".fn_sviat_bundle_offer:checked").filter(function () {
      var $row = offerRow($(this));
      return !$row.hasClass("sviat_bundle__item--sold") && !$row.hasClass("sviat_bundle__item--off");
    });
  }

  function offersToAdd($block) {
    return chosenOffers($block).filter(function () {
      return !offerInCart($(this));
    });
  }

  /* Стан «уже в кошику» береться лише з відповіді сервера (sviat_bundle_cart_products і
     sviat_bundle_cart_variants): з variant_id запиту його не вгадати, бо в кошику може лишитися
     інший варіант основного. Сервер шле лише позиції, що тримають ціну набору: розпроданий
     варіант передзамовлення чи подарунок Promo сюди не потрапляє, і кнопка додасть свій варіант. */
  function applyCart($block, productIds, variantIds) {
    var inCart = {},
      variants = mainVariants($block);
    $.each(productIds, function (_, id) {
      inCart[String(id)] = true;
    });

    $block.attr("data-cart-main-variants", $.grep($.map(variantIds, String), function (id) {
      return Object.prototype.hasOwnProperty.call(variants, id);
    }).join(","));

    $block.find(".fn_sviat_bundle_offer").each(function () {
      var $input = $(this),
        $row = offerRow($input),
        wasInCart = offerInCart($input),
        nowInCart = inCart[String($input.data("product"))] === true;
      $row.attr("data-in-cart", nowInCart ? "1" : "0");
      if (nowInCart) {
        $row.removeClass("sviat_bundle__item--sold");
        $input.prop("checked", true).prop("disabled", true);
      } else if (wasInCart || !$row.hasClass("sviat_bundle__item--sold")) {
        $input.prop("disabled", false);
      }
    });
    refresh($block);
  }

  function refresh($block) {
    var variantId = selectedMainVariantId($block),
      variant = mainVariants($block)[variantId],
      $rows = $block.find(".fn_sviat_bundle_offer_row"),
      $chosen,
      busy = $block.data("busy") === true,
      mainSoldNow = $block.hasClass("sviat_bundle--main-sold"),
      showLimit = parseInt($block.attr("data-show-limit"), 10) || $rows.length,
      shown = 0,
      nothingNew,
      saving,
      total,
      before;

    /* Ліміт показу — на кожен варіант основного: сервер дав по showLimit пропозицій кожному, тут
       лишаємо перші showLimit з тих, що тримає обраний варіант, як BundleOffersHelper::shownFor. */
    $rows.each(function () {
      var off = !offerFitsMain($(this), variantId) || shown >= showLimit;
      if (!off) {
        shown++;
      }
      $(this).toggleClass("sviat_bundle__item--off", off).toggleClass("hidden-xs-up", off);
    });
    /* Розпроданий основний чи жодної пропозиції до обраного варіанта — пари немає: блок ховаємо,
       щоб кнопка не додала лише пропозиції чи лише основний. Якщо ж основний закінчився просто
       під час додавання, блок лишаємо, щоб покупець прочитав чому. */
    if (!variant || (!variant.inStock && !mainSoldNow) || $rows.not(".sviat_bundle__item--off").length === 0) {
      $block.addClass("hidden-xs-up");
      return;
    }
    $block.removeClass("hidden-xs-up");
    $chosen = chosenOffers($block);

    total = before = variant.price;
    $chosen.each(function () {
      total += parseFloat($(this).data("bundlePrice"));
      before += parseFloat($(this).data("price"));
    });

    $block.find(".fn_sviat_bundle_main_price").text(formatPrice($block, variant.price));
    $block.find(".fn_sviat_bundle_total").text(formatPrice($block, total));
    $block.find(".fn_sviat_bundle_before").text(formatPrice($block, before));
    /* Різниця вже округлених сум, як ShownPrice на сервері: показані числа завжди сходяться. */
    saving = toCurrency($block, before) - toCurrency($block, total);
    $block.find(".fn_sviat_bundle_saving").text(formatNumber($block, saving));
    $block.find(".fn_sviat_bundle_before_wrap, .fn_sviat_bundle_saving_wrap").toggleClass("hidden-xs-up", saving < 0.005);

    /* «У кошику» біля основного — лише коли додавати його не треба. */
    $block.find(".fn_sviat_bundle_main_row").attr("data-in-cart", mainNeeded($block, $chosen) ? "0" : "1");
    /* Усе вибране вже в кошику — кнопка веде в кошик, а не додає товар удруге. */
    nothingNew = $chosen.length > 0 && !mainNeeded($block, $chosen) && offersToAdd($block).length === 0;
    $block.find(".fn_sviat_bundle_add").toggleClass("hidden-xs-up", nothingNew).prop("disabled", $chosen.length === 0 || busy || !variant.inStock);
    $block.find(".fn_sviat_bundle_go_cart").toggleClass("hidden-xs-up", !nothingNew);
  }

  function addOne(variantId, mainProductId) {
    return $.ajax({
      url: okay.router["cart_ajax"],
      type: "post",
      dataType: "json",
      data: {
        action: "add_citem",
        variant_id: variantId,
        amount: 1,
        customer_csrf_token: okayCsrfToken(),
        sviat_bundle_main: mainProductId,
      },
    });
  }

  function showCart(data) {
    $("#cart_informer").html(data.cart_informer);
    $("#fn_pop_up_cart").html(data.pop_up_cart);
  }

  function showError($block, kinds, partial) {
    var $error = $block.find(".fn_sviat_bundle_error");
    $error.children().addClass("hidden-xs-up");
    $.each(kinds, function (_, kind) {
      $error.find(".fn_sviat_bundle_error_" + kind).removeClass("hidden-xs-up");
    });
    $error.find(".fn_sviat_bundle_error_partial").toggleClass("hidden-xs-up", !partial);
    $error.removeClass("hidden-xs-up");
  }

  $(document).on("change", ".fn_sviat_bundle_offer", function () {
    refresh($(this).closest(".fn_sviat_bundle"));
  });

  $(document).on("change", ".fn_variants .fn_variant, .fn_variants input[name=variant]", function () {
    var $block = block();
    if ($block.length && $(this).closest("form.fn_variants").is(mainForm($block))) {
      $block.removeClass("sviat_bundle--main-sold");
      $block.find(".fn_sviat_bundle_main_row").removeClass("sviat_bundle__item--sold");
      $block.find(".fn_sviat_bundle_error").addClass("hidden-xs-up");
      refresh($block);
    }
  });

  $(document).on("click", ".fn_sviat_bundle_add", function () {
    var $block = $(this).closest(".fn_sviat_bundle"),
      $button = $(this),
      mainProductId = String($block.data("mainProduct")),
      queue = [],
      added = 0,
      sold = [],
      lastData = null;

    if ($block.data("busy") === true || !mainVariants($block)[selectedMainVariantId($block)]) {
      return;
    }

    if (mainNeeded($block, chosenOffers($block))) {
      queue.push({ variant: selectedMainVariantId($block), $input: null });
    }
    offersToAdd($block).each(function () {
      queue.push({ variant: String($(this).val()), $input: $(this) });
    });
    if (queue.length === 0) {
      return;
    }

    $block.data("busy", true);
    $button.prop("disabled", true).addClass("sviat_bundle__button--busy").attr("aria-busy", "true");
    $block.find(".fn_sviat_bundle_error").addClass("hidden-xs-up");

    function finish(errorKind) {
      var kinds = errorKind ? sold.concat([errorKind]) : sold;
      $block.data("busy", false);
      $button.removeClass("sviat_bundle__button--busy").removeAttr("aria-busy");
      if (lastData) {
        showCart(lastData);
      }
      if (kinds.length) {
        showError($block, kinds, added > 0);
      } else {
        $.fancybox.open({ src: "#fn_pop_up_cart_wrap", opts: { touch: false } });
      }
      refresh($block);
    }

    /* По одному й по черзі: паралельні запити до сесійного кошика перезаписали б один одного. */
    (function next() {
      var item;
      if (queue.length === 0) {
        finish(null);
        return;
      }
      item = queue.shift();
      addOne(item.variant, mainProductId)
        .done(function (data) {
          if (data && data.cart_informer) {
            lastData = data;
          }
          if (!data || typeof data.sviat_bundle_in_cart !== "boolean") {
            finish("network");
            return;
          }
          /* Розпроданий варіант, який створив цей клік, сервер виймає (in_cart = false). Той, що вже
             був у кошику, лишається (sold_out), але ціни набору не дасть. Решту набору додаємо далі. */
          if (data.sviat_bundle_in_cart === false) {
            if (item.$input) {
              offerRow(item.$input).addClass("sviat_bundle__item--sold");
              item.$input.prop("checked", false).prop("disabled", true);
              sold.push("sold");
            } else {
              if (mainVariants($block)[item.variant]) {
                mainVariants($block)[item.variant].inStock = false;
              }
              $block.addClass("sviat_bundle--main-sold");
              $block.find(".fn_sviat_bundle_main_row").addClass("sviat_bundle__item--sold");
              sold.push("main_sold");
            }
          } else {
            if (data.sviat_bundle_sold_out === true) {
              sold.push(item.$input ? "sold_in_cart" : "main_sold");
            }
            if (data.sviat_bundle_added === undefined || data.sviat_bundle_added > 0) {
              added++;
            }
          }
          next();
        })
        .fail(function () {
          finish("network");
        });
    })();
  });

  /* Будь-яка відповідь кошика на сторінці (наша кнопка, «Купити», попап кошика) несе список
     товарів у кошику — з нього й оновлюємо «у кошику». */
  $(document).ajaxSuccess(function (event, xhr) {
    var $block = block(),
      data = xhr.responseJSON;
    if ($block.length && data && Array.isArray(data.sviat_bundle_cart_products) && Array.isArray(data.sviat_bundle_cart_variants)) {
      applyCart($block, data.sviat_bundle_cart_products, data.sviat_bundle_cart_variants);
    }
  });

  /* Сторінку відновлено з кешу «назад/вперед»: кошик могли змінити в іншій вкладці.
     Невідома ядру дія нічого не змінює й повертає поточний кошик. */
  $(window).on("pageshow", function (event) {
    var $block = block();
    if ($block.length && event.originalEvent && event.originalEvent.persisted) {
      $.ajax({
        url: okay.router["cart_ajax"],
        type: "post",
        dataType: "json",
        data: { action: "sviat_bundle_state", customer_csrf_token: okayCsrfToken() },
      });
    }
  });

  $(function () {
    var $block = block();
    if ($block.length) {
      refresh($block);
    }
  });
})(jQuery);

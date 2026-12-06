<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Backend\AdminOptions;
use Okay\Modules\Sviat\BundleDeals\Services\CandidateMatcher;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Адмінка без autoescape: кожен вивід змінної в шаблоні модуля екранується явно.
 */
class AdminTemplateTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/Backend/design/html/bundle_deals.tpl';
    private const array LANGS = ['ua', 'en', 'ru'];

    /** Безпечні без |escape: id з бази, гроші через |convert, CSRF-токен ядра. */
    private const string SAFE = '/(->id|\.id|@iteration|\$smarty\.session\.id)\}$|\|convert\b/';

    public function testEveryPrintIsEscapedOrSafe(): void
    {
        $prints = $this->prints($this->template());
        $this->assertNotEmpty($prints);

        $unsafe = array_filter($prints, static fn(string $print): bool => !str_contains($print, '|escape') && !preg_match(self::SAFE, $print));

        $this->assertSame([], array_values($unsafe));
    }

    /** Контроль: перевірка ловить неекрановану назву, правило й рядок пошуку. */
    public function testCheckCatchesUnescapedPrint(): void
    {
        $prints = $this->prints('{$rule->name} {$bd_query} {$offer->name|escape} {$rule->id} {$total|convert} {$x = 5}');
        $unsafe = array_filter($prints, static fn(string $print): bool => !str_contains($print, '|escape') && !preg_match(self::SAFE, $print));

        $this->assertSame(['{$rule->name}', '{$bd_query}'], array_values($unsafe));
    }

    public function testNamesAndRulesAreEscaped(): void
    {
        $template = $this->template();
        preg_match_all('/\{\$[^}]*(->name|\$rule->|_name)[^}]*\}/', $template, $names);

        $this->assertNotEmpty($names[0]);
        foreach ($names[0] as $print) {
            if (str_contains($print, ' = ')) {
                continue;
            }
            $this->assertMatchesRegularExpression('/\|escape|->id\}$/', $print, $print);
        }
    }

    public function testFormsCarryCsrfAndNoLangId(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('lang_id', $template);
        $posts = preg_match_all('/<form[^>]*method="post"/i', $template);
        $this->assertGreaterThan(0, $posts);
        $this->assertSame($posts, substr_count($template, 'name="session_id" value="{$smarty.session.id}"'));
        $this->assertSame(0, preg_match_all('/<form(?![^>]*method=)[^>]*>/i', $template), 'форма без method піде GET-ом');
    }

    /** Заголовок і перемикачі — нативні компоненти адмінки (docs/admin-design.md), name/value форм ті самі. */
    public function testHeaderAndTogglesAreNative(): void
    {
        $template = $this->template();

        $this->assertMatchesRegularExpression('/<div class="main_header">\s*<div class="main_header__item">\s*<div class="main_header__inner">\s*<div class="box_heading heading_page">/', $template);
        $this->assertStringNotContainsString('bd-head', $template);
        foreach (['bd_enabled' => 'enabled', 'bd_cheaper_only' => 'cheaper_only', 'bd_auto_enabled' => 'auto_enabled', 'bd_rule_universal' => 'universal', 'bd_rule_enabled' => 'enabled'] as $id => $name) {
            $this->assertMatchesRegularExpression(
                '/<label class="switch switch-default">\s*<input id="' . $id . '" class="switch-input[^"]*" type="checkbox" name="' . $name . '" value="1" [^\n]*>\s*<span class="switch-label"><\/span>\s*<span class="switch-handle"><\/span>\s*<\/label>/',
                $template,
                $id
            );
        }
    }

    /**
     * Перемикач у списку правил — той самий нативний switch. Імені в нього немає: id правила йде власною
     * маленькою формою, без відмічених рядків, дії над ними й порядку зі списку.
     */
    public function testRuleListToggleIsNativeAndPostsOnlyTheClickedRule(): void
    {
        $template = $this->template();

        $this->assertStringNotContainsString('bd-switch', $template);
        $this->assertMatchesRegularExpression(
            '/<label class="switch switch-default">\s*<input class="switch-input fn_bd_toggle_rule" type="checkbox" data-rule="\{\$rule->id\}"[^\n]*>\s*<span class="switch-label"><\/span>\s*<span class="switch-handle"><\/span>\s*<\/label>/',
            $template
        );
        $this->assertDoesNotMatchRegularExpression('/fn_bd_toggle_rule"[^>\n]*name=/', $template);
        $this->assertMatchesRegularExpression('/<form method="post"[^>]*class="fn_bd_toggle_form" hidden>\s*<input type="hidden" name="session_id" value="\{\$smarty\.session\.id\}">\s*<input type="hidden" name="bd_action" value="rule_toggle">\s*<input type="hidden" name="toggle_rule" value="">\s*<\/form>/', $template);
    }

    /** Ключі $btr->sviat_bundle_… з шаблону мають переклад у кожній мові адмінки. */
    public function testEveryLabelIsTranslated(): void
    {
        preg_match_all('/\$btr->(sviat_bundle_[a-z0-9_]+)/', $this->template(), $keys);
        $keys = array_unique($keys[1]);
        $this->assertNotEmpty($keys);

        foreach (self::LANGS as $code) {
            $lang = [];
            include __DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/Backend/lang/' . $code . '.php';
            $this->assertSame([], array_values(array_diff($keys, array_keys($lang))), $code);
        }
    }

    /** Шаблон бере текст причини за кодом: кожен код з OfferExplainer і CandidateMatcher має переклад. */
    public function testEveryReasonIsTranslated(): void
    {
        $reasons = array_values(array_filter([
            ...array_values(new ReflectionClass(OfferExplainer::class)->getConstants()),
            ...array_values(array_filter(
                new ReflectionClass(CandidateMatcher::class)->getConstants(),
                static fn(string $name): bool => str_starts_with($name, 'MISS_'),
                ARRAY_FILTER_USE_KEY
            )),
        ], static fn($value): bool => is_string($value) && preg_match('/^[a-z_]+$/', $value)));
        $this->assertContains('not_covered', $reasons);
        $this->assertContains('promo', $reasons);

        foreach (self::LANGS as $code) {
            $lang = [];
            include __DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/Backend/lang/' . $code . '.php';
            foreach ($reasons as $reason) {
                $this->assertArrayHasKey('sviat_bundle_reason_' . $reason, $lang, $code);
            }
        }
    }

    public function testRussianOnlyInRuFile(): void
    {
        foreach (['ua', 'en'] as $code) {
            $text = (string) file_get_contents(__DIR__ . '/../../../../Okay/Modules/Sviat/BundleDeals/Backend/lang/' . $code . '.php');
            $this->assertDoesNotMatchRegularExpression('/[ыэъё]/iu', $text, $code);
        }
        $this->assertDoesNotMatchRegularExpression('/[ыэъё]/iu', $this->template());
    }

    /** @return string[] */
    private function prints(string $template): array
    {
        preg_match_all('/\{\$[^}]+\}/', $template, $prints);

        return array_values(array_filter($prints[0], static fn(string $print): bool => !preg_match('/^\{\$[\w.>\[\]$-]+\s*=/', $print)));
    }

    private function template(): string
    {
        $this->assertFileExists(self::TEMPLATE);

        return (string) file_get_contents(self::TEMPLATE);
    }

    /** Вкладка «Перевірка» не тягне тисячі типів і брендів; дія форми отримує списки, якими перевіряє id. */
    public function testOptionListsLoadedPerTab(): void
    {
        $this->assertSame([], AdminOptions::partsFor('check', null));
        $this->assertSame([], AdminOptions::partsFor('check', 'rebuild_now'));
        $this->assertSame(['kinds', 'categories', 'brands'], AdminOptions::partsFor('rules', null));
        $this->assertSame(['kinds', 'categories', 'brands'], AdminOptions::partsFor('check', 'save_rule'));
        $this->assertEqualsCanonicalizing(['features', 'kinds', 'categories', 'brands'], AdminOptions::partsFor('rules', 'save_settings'));
    }
}

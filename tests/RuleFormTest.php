<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;
use Okay\Modules\Sviat\BundleDeals\Services\RuleForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RuleFormTest extends TestCase
{
    private static function post(array $overrides = []): array
    {
        return $overrides + [
            'id' => '',
            'name' => 'Чохли до телефонів',
            'percent' => '10',
            'main_category_ids' => ['3'],
            'main_brand_ids' => [],
            'main_kind_value_ids' => [],
            'offer_kind_value_ids' => ['7'],
            'universal_category_id' => '',
        ];
    }

    public function testValidRule(): void
    {
        $form = new RuleForm();
        $rule = $form->fromPost(self::post(['id' => '12', 'enabled' => '1', 'universal' => '1', 'universal_category_id' => '5']));

        $this->assertNotNull($rule);
        $this->assertNull($form->error());
        $this->assertSame(12, $rule->id);
        $this->assertSame(10, $rule->percent);
        $this->assertSame([3], $rule->mainCategoryIds);
        $this->assertSame([7], $rule->offerKindValueIds);
        $this->assertTrue($rule->universal);
        $this->assertSame(5, $rule->universalCategoryId);
        $this->assertSame('Чохли до телефонів', $form->name());
        $this->assertTrue($form->enabled());
    }

    public function testNewRuleIsDisabledWithoutCheckbox(): void
    {
        $form = new RuleForm();
        $rule = $form->fromPost(self::post());

        $this->assertNotNull($rule);
        $this->assertSame(0, $rule->id);
        $this->assertFalse($rule->universal);
        $this->assertNull($rule->universalCategoryId);
        $this->assertFalse($form->enabled());
    }

    #[DataProvider('badPercents')]
    public function testBadPercentRejected(mixed $percent): void
    {
        $form = new RuleForm();

        $this->assertNull($form->fromPost(self::post(['percent' => $percent])));
        $this->assertSame(RuleForm::ERROR_PERCENT, $form->error());
    }

    public static function badPercents(): array
    {
        return [['51'], ['-1'], ['1.5'], ['abc'], [''], [['5']], ['1e1'], [' 5']];
    }

    #[DataProvider('goodPercents')]
    public function testPercentBounds(string $percent, int $expected): void
    {
        $this->assertSame($expected, new RuleForm()->fromPost(self::post(['percent' => $percent]))?->percent);
    }

    public static function goodPercents(): array
    {
        return [['0', 0], ['50', 50], ['07', 7]];
    }

    public function testIdListsAreCleaned(): void
    {
        $rule = new RuleForm()->fromPost(self::post([
            'main_brand_ids' => ['', '7'],
            'main_kind_value_ids' => ['4', '4', 'x', '-2', '0', '1234567890', ['9']],
            'main_category_ids' => 'not-a-list',
        ]));

        $this->assertNotNull($rule);
        $this->assertSame([7], $rule->mainBrandIds);
        $this->assertSame([4], $rule->mainKindValueIds, 'дублікати, нечисла, нуль, 10 цифр і вкладені масиви відкидаються');
        $this->assertSame([], $rule->mainCategoryIds);
    }

    public function testMissingListMeansAny(): void
    {
        $post = self::post();
        unset($post['main_category_ids'], $post['main_brand_ids'], $post['main_kind_value_ids']);

        $rule = new RuleForm()->fromPost($post);

        $this->assertSame([], $rule?->mainCategoryIds);
        $this->assertSame([], $rule?->mainBrandIds);
    }

    public function testNameRequiredAndLimited(): void
    {
        $form = new RuleForm();
        $this->assertNull($form->fromPost(self::post(['name' => '   '])));
        $this->assertSame(RuleForm::ERROR_NAME, $form->error());

        $this->assertNull($form->fromPost(self::post(['name' => str_repeat('я', 256)])));
        $this->assertSame(RuleForm::ERROR_NAME, $form->error());

        $this->assertNull($form->fromPost(self::post(['name' => ['x']])));

        $this->assertNotNull($form->fromPost(self::post(['name' => '  ' . str_repeat('я', 255) . ' '])));
        $this->assertSame(str_repeat('я', 255), $form->name());
        $this->assertNull($form->error(), 'помилка попереднього виклику не лишається');
    }

    public function testOfferKindsRequired(): void
    {
        $form = new RuleForm();

        $this->assertNull($form->fromPost(self::post(['offer_kind_value_ids' => ['']])));
        $this->assertSame(RuleForm::ERROR_OFFER_KINDS, $form->error());
    }

    public function testBadIdAndUniversalCategoryIgnored(): void
    {
        $rule = new RuleForm()->fromPost(self::post(['id' => '5; DROP', 'universal' => '1', 'universal_category_id' => '12345678901']));

        $this->assertSame(0, $rule?->id);
        $this->assertNull($rule?->universalCategoryId);
    }

    public function testToRowStoresJsonLists(): void
    {
        $form = new RuleForm();
        $rule = $form->fromPost(self::post(['main_brand_ids' => ['2', '9'], 'enabled' => '1']));

        $this->assertNotNull($rule);
        $this->assertSame([
            'name' => 'Чохли до телефонів',
            'main_category_ids' => '[3]',
            'main_brand_ids' => '[2,9]',
            'main_kind_value_ids' => '[]',
            'offer_kind_value_ids' => '[7]',
            'percent' => 10,
            'universal' => 0,
            'universal_category_id' => null,
            'enabled' => 1,
        ], BundleRules::toRow($rule, $form->name(), $form->enabled()));
    }

    /** «Зберегти порядок» з відміченими рядками не має видаляти їх без підтвердження. */
    public function testBulkActionOnlyFromApplyButton(): void
    {
        $post = ['check' => ['1', '2'], 'action' => 'delete'];

        $this->assertSame('delete', RuleForm::bulkAction($post));
        $this->assertSame('enable', RuleForm::bulkAction(['action' => 'enable'] + $post));
        $this->assertNull(RuleForm::bulkAction(['save_order' => '1'] + $post));
        $this->assertNull(RuleForm::bulkAction(['toggle_rule' => '2'] + $post));
        $this->assertNull(RuleForm::bulkAction(['action' => 'drop'] + $post));
        $this->assertNull(RuleForm::bulkAction(['action' => ['delete']] + $post));
    }

    /** Після зміни властивості типу товару старі id типів правила вже нічого не означають. */
    /**
     * Збереження правила не розширює його: умова основного, усі id якої видалено з каталогу, лишається
     * з видаленими id (правило нікому не підходить, як і до збереження), а не стає «будь-які».
     */
    public function testSaveNeverWidensRuleWithDeletedIds(): void
    {
        $rule = new Rule(1, [99], [3, 98], [97], [7, 96], 10, true, 95, 0);
        $known = RuleForm::withKnownIds($rule, [3 => 'cat'], [3 => 'brand'], [7 => 'kind']);

        $this->assertSame([99], $known->mainCategoryIds, 'лише видалені — лишаються');
        $this->assertSame([3], $known->mainBrandIds, 'видалені поруч із живими — прибираються');
        $this->assertSame([97], $known->mainKindValueIds);
        $this->assertSame([7], $known->offerKindValueIds);
        $this->assertSame(95, $known->universalCategoryId);

        $this->assertSame([], RuleForm::withKnownIds(new Rule(1, [], [], [], [96], 10, false, null, 0), [], [], [7 => 'kind'])->offerKindValueIds, 'типів пропозицій не лишилось — помилка форми, не розширення');
    }

    public function testDeletedConditionsState(): void
    {
        $categories = [3 => 'cat'];
        $brands = [5 => 'brand'];

        $this->assertSame(RuleForm::KINDS_OK, RuleForm::deletedState(new Rule(1, [3], [5], [], [7], 10, false, null, 0), $categories, $brands));
        $this->assertSame(RuleForm::KINDS_PARTIAL, RuleForm::deletedState(new Rule(1, [3, 99], [], [], [7], 10, false, null, 0), $categories, $brands));
        $this->assertSame(RuleForm::KINDS_STALE, RuleForm::deletedState(new Rule(1, [3], [99], [], [7], 10, false, null, 0), $categories, $brands));
        $this->assertSame(RuleForm::KINDS_PARTIAL, RuleForm::deletedState(new Rule(1, [], [], [], [7], 10, true, 99, 0), $categories, $brands), 'універсальне лишається з тим самим брендом');
    }

    public function testRuleKindsStateTellsStaleFromPartlyStale(): void
    {
        $known = [7 => 'Чохол', 8 => 'Захисне скло'];
        $rule = static fn(array $main, array $offer): Rule => new Rule(1, [], [], $main, $offer, 10, false, null, 1);

        $this->assertSame(RuleForm::KINDS_OK, RuleForm::kindsState($rule([], [7, 8]), $known));
        $this->assertSame(RuleForm::KINDS_OK, RuleForm::kindsState($rule([8], [7]), $known));
        // Типи в правилі працюють як «будь-який із»: один живий тип лишає правило робочим.
        $this->assertSame(RuleForm::KINDS_PARTIAL, RuleForm::kindsState($rule([], [7, 99]), $known));
        $this->assertSame(RuleForm::KINDS_PARTIAL, RuleForm::kindsState($rule([8, 99], [7]), $known));
        $this->assertSame(RuleForm::KINDS_STALE, RuleForm::kindsState($rule([], [98, 99]), $known));
        $this->assertSame(RuleForm::KINDS_STALE, RuleForm::kindsState($rule([99], [7]), $known));
        $this->assertSame(RuleForm::KINDS_STALE, RuleForm::kindsState($rule([], []), $known));
    }
}

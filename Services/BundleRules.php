<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Core\EntityFactory;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;

/**
 * Правила підбору в таблиці BundleRulesEntity: формат рядка (списки id — JSON) і зміни зі списку
 * правил в адмінці. Будь-яка зміна вимагає повного перерахунку — про це дбає той, хто викликає.
 */
final class BundleRules
{
    public const string GONE = 'rule_gone';
    public const string NOT_SAVED = 'rule_not_saved';

    private const int LIST_LIMIT = 10000;

    public function __construct(private readonly EntityFactory $entityFactory)
    {
    }

    /** Рядок як Rule; зіпсовані списки й відсоток поза межами не ламають перерахунок. */
    public static function fromRow(object $row): Rule
    {
        $universalCategoryId = (int) ($row->universal_category_id ?? 0);

        return new Rule(
            (int) $row->id,
            self::idList($row->main_category_ids ?? null),
            self::idList($row->main_brand_ids ?? null),
            self::idList($row->main_kind_value_ids ?? null),
            self::idList($row->offer_kind_value_ids ?? null),
            max(0, min(BundleSettings::MAX_PERCENT, (int) $row->percent)),
            (bool) (int) $row->universal,
            $universalCategoryId > 0 ? $universalCategoryId : null,
            (int) $row->position,
        );
    }

    /**
     * Поля рядка без id і position.
     *
     * @return array<string, mixed>
     */
    public static function toRow(Rule $rule, string $name, bool $enabled): array
    {
        return [
            'name' => $name,
            'main_category_ids' => json_encode($rule->mainCategoryIds),
            'main_brand_ids' => json_encode($rule->mainBrandIds),
            'main_kind_value_ids' => json_encode($rule->mainKindValueIds),
            'offer_kind_value_ids' => json_encode($rule->offerKindValueIds),
            'percent' => $rule->percent,
            'universal' => (int) $rule->universal,
            'universal_category_id' => $rule->universalCategoryId,
            'enabled' => (int) $enabled,
        ];
    }

    /** @return Rule[] увімкнені правила в порядку списку */
    public function enabled(): array
    {
        return array_map(self::fromRow(...), array_values((array) $this->entity()->find(['enabled' => 1])));
    }

    /** @return object[] рядки всіх правил у порядку списку */
    public function rows(): array
    {
        return array_values((array) $this->entity()->find(['limit' => self::LIST_LIMIT]));
    }

    public function row(int $id): ?object
    {
        return $this->entity()->findOne(['id' => $id]) ?: null;
    }

    /**
     * Нове правило (id 0) стає в кінець списку: ядро ставить position = id.
     *
     * @return ?string null — збережено; GONE — правило видалили, поки його редагували; NOT_SAVED — збій запису
     */
    public function save(Rule $rule, string $name, bool $enabled): ?string
    {
        $row = self::toRow($rule, $name, $enabled);
        if ($rule->id > 0) {
            if ($this->row($rule->id) === null) {
                return self::GONE;
            }
            $this->entity()->update($rule->id, $row);
            if (!$enabled) {
                $this->forgetCandidates([$rule->id]);
            }

            return null;
        }

        return empty($this->entity()->add($row)) ? self::NOT_SAVED : null;
    }

    /**
     * @param int[] $ids правила в новому порядку
     * @return bool false — порядок той самий, нічого не записано
     */
    public function reorder(array $ids): bool
    {
        $current = array_values(array_intersect(array_map(static fn(object $row): int => (int) $row->id, $this->rows()), $ids));
        if ($current === array_values($ids)) {
            return false;
        }
        $position = 0;
        foreach ($ids as $id) {
            $this->entity()->update($id, ['position' => ++$position]);
        }

        return true;
    }

    /** @return bool false — правила немає */
    public function toggle(int $id): bool
    {
        $rule = $this->row($id);
        if ($rule === null) {
            return false;
        }
        $this->entity()->update($id, ['enabled' => (int) !$rule->enabled]);
        if ($rule->enabled) {
            $this->forgetCandidates([$id]);
        }

        return true;
    }

    /**
     * Дія лише над правилами, які вона змінює: увімкнути вже увімкнене — не зміна.
     *
     * @param 'enable'|'disable'|'delete' $action
     * @param int[] $ids
     * @return bool false — нічого не змінено
     */
    public function apply(string $action, array $ids): bool
    {
        $ids = array_values(array_map(
            static fn(object $row): int => (int) $row->id,
            array_filter(
                (array) $this->entity()->find(['id' => $ids, 'limit' => count($ids)]),
                static fn(object $row): bool => match ($action) {
                    'enable' => !$row->enabled,
                    'disable' => (bool) $row->enabled,
                    'delete' => true,
                }
            )
        ));
        if ($ids === []) {
            return false;
        }
        match ($action) {
            'enable' => $this->entity()->update($ids, ['enabled' => 1]),
            'disable' => $this->entity()->update($ids, ['enabled' => 0]),
            'delete' => $this->entity()->delete($ids),
        };
        if ($action !== 'enable') {
            $this->forgetCandidates($ids);
        }

        return true;
    }

    /**
     * Кошик і блок беруть відсоток із таблиці кандидатів, тож рядки вимкненого чи видаленого правила
     * прибираються одразу; звільнені місця заповнить перерахунок.
     *
     * @param int[] $ids
     */
    private function forgetCandidates(array $ids): void
    {
        $this->entityFactory->get(BundleCandidatesEntity::class)->deleteByRules($ids);
    }

    private function entity(): BundleRulesEntity
    {
        return $this->entityFactory->get(BundleRulesEntity::class);
    }

    /** @return int[] */
    private static function idList(mixed $json): array
    {
        $decoded = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $ids = [];
        foreach ($decoded as $id) {
            if (is_int($id) && $id > 0) {
                $ids[$id] = $id;
            } elseif (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }
}

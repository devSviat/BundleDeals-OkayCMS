<?php

namespace Okay\Modules\Sviat\BundleDeals\Services;

use Okay\Modules\Sviat\BundleDeals\Services\Dto\Rule;

/**
 * Перевіряє форму правила з адмінки. Позиція у формі не приходить: її задає список правил.
 */
final class RuleForm
{
    public const string ERROR_NAME = 'name';
    public const string ERROR_PERCENT = 'percent';
    public const string ERROR_OFFER_KINDS = 'offer_kinds';

    private const int NAME_MAX = 255;
    private const string ID_PATTERN = '/^\d{1,9}$/';

    private ?string $error = null;
    private string $name = '';
    private bool $enabled = false;

    /**
     * @param array<string, mixed> $post
     * @return ?Rule null — форма невалідна, код помилки в error()
     */
    public function fromPost(array $post): ?Rule
    {
        $this->error = null;
        $this->name = '';
        $this->enabled = !empty($post['enabled']);

        $name = is_string($post['name'] ?? null) ? trim($post['name']) : '';
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            return $this->fail(self::ERROR_NAME);
        }

        $clean = BundleSettings::fromForm([
            'percent' => $post['percent'] ?? null,
            'main_category_ids' => $post['main_category_ids'] ?? [],
            'main_brand_ids' => $post['main_brand_ids'] ?? [],
            'main_kind_value_ids' => $post['main_kind_value_ids'] ?? [],
            'offer_kind_value_ids' => $post['offer_kind_value_ids'] ?? [],
        ]);
        if ($clean === null || !is_int($clean['percent'])) {
            return $this->fail(self::ERROR_PERCENT);
        }
        // Правило без типів пропозицій нічого не пропонує — найімовірніше, поле забули заповнити.
        if ($clean['offer_kind_value_ids'] === []) {
            return $this->fail(self::ERROR_OFFER_KINDS);
        }

        $universal = !empty($post['universal']);
        $this->name = $name;

        return new Rule(
            self::id($post['id'] ?? null) ?? 0,
            self::ids($clean['main_category_ids']),
            self::ids($clean['main_brand_ids']),
            self::ids($clean['main_kind_value_ids']),
            self::ids($clean['offer_kind_value_ids']),
            $clean['percent'],
            $universal,
            $universal ? self::id($post['universal_category_id'] ?? null) : null,
            0,
        );
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Дія над відміченими правилами — лише з кнопки «Застосувати». Відмічені рядки йдуть у тій
     * самій формі, що й «Зберегти порядок» та перемикачі, і без цього видалялися б без підтвердження.
     *
     * @param array<string, mixed> $post
     * @return 'enable'|'disable'|'delete'|null
     */
    public static function bulkAction(array $post): ?string
    {
        if (isset($post['save_order']) || isset($post['toggle_rule'])) {
            return null;
        }
        $action = $post['action'] ?? null;

        return match ($action) {
            'enable', 'disable', 'delete' => $action,
            default => null,
        };
    }

    public const string KINDS_OK = 'ok';
    public const string KINDS_PARTIAL = 'partial';
    public const string KINDS_STALE = 'stale';

    /**
     * Чи лишилися типи правила серед значень поточної властивості типу товару (її могли змінити).
     * Список типів працює як «будь-який із» (CandidateMatcher), тож правило не спрацює лише тоді,
     * коли з основних або з пропонованих не лишилося жодного відомого.
     *
     * @param array<int, mixed> $knownKinds id значення => назва
     * @return self::KINDS_*
     */
    public static function kindsState(Rule $rule, array $knownKinds): string
    {
        $known = static fn(array $ids): int => count(array_filter($ids, static fn(int $id) => isset($knownKinds[$id])));
        $mainKnown = $known($rule->mainKindValueIds);
        $offerKnown = $known($rule->offerKindValueIds);

        if ($offerKnown === 0 || ($rule->mainKindValueIds !== [] && $mainKnown === 0)) {
            return self::KINDS_STALE;
        }

        return $mainKnown === count($rule->mainKindValueIds) && $offerKnown === count($rule->offerKindValueIds)
            ? self::KINDS_OK
            : self::KINDS_PARTIAL;
    }

    /**
     * Лише id, що є в каталозі. Умова основного, від якої не лишилося жодного відомого id (категорію чи
     * бренд видалили), зберігається з видаленими id: порожній список означав би «будь-які», і
     * збереження розширило б правило на весь каталог. З ними правило нікому не підходить, як і до
     * збереження ({@see CandidateMatcher}); так само категорія універсального правила. Типи пропозицій
     * лише фільтруються: порожні — помилка форми.
     *
     * @param array<int, mixed> $categories id => назва
     * @param array<int, mixed> $brands
     * @param array<int, mixed> $kinds
     */
    public static function withKnownIds(Rule $rule, array $categories, array $brands, array $kinds): Rule
    {
        return new Rule(
            $rule->id,
            self::knownOrDeleted($rule->mainCategoryIds, $categories),
            self::knownOrDeleted($rule->mainBrandIds, $brands),
            self::knownOrDeleted($rule->mainKindValueIds, $kinds),
            self::known($rule->offerKindValueIds, $kinds),
            $rule->percent,
            $rule->universal,
            $rule->universalCategoryId,
            $rule->position,
        );
    }

    /**
     * Чи лишилися категорії й бренди правила в каталозі. Умови йдуть через «і», а список — через
     * «будь-який із», тож правило не спрацює, коли з категорій чи брендів основного не лишилося
     * жодного відомого id. Видалена категорія універсального правила лише звужує його до того самого
     * бренду. Типи — {@see kindsState}.
     *
     * @param array<int, mixed> $categories id => назва
     * @param array<int, mixed> $brands
     * @return self::KINDS_*
     */
    public static function deletedState(Rule $rule, array $categories, array $brands): string
    {
        $state = $rule->universal && $rule->universalCategoryId !== null && !isset($categories[$rule->universalCategoryId])
            ? self::KINDS_PARTIAL
            : self::KINDS_OK;
        foreach ([[$rule->mainCategoryIds, $categories], [$rule->mainBrandIds, $brands]] as [$ids, $known]) {
            $left = count(self::known($ids, $known));
            if ($ids !== [] && $left === 0) {
                return self::KINDS_STALE;
            }
            if ($left < count($ids)) {
                $state = self::KINDS_PARTIAL;
            }
        }

        return $state;
    }

    /**
     * @param int[] $ids
     * @param array<int, mixed> $known
     * @return int[]
     */
    private static function known(array $ids, array $known): array
    {
        return array_values(array_filter($ids, static fn(int $id): bool => isset($known[$id])));
    }

    /**
     * @param int[] $ids
     * @param array<int, mixed> $known
     * @return int[]
     */
    private static function knownOrDeleted(array $ids, array $known): array
    {
        $left = self::known($ids, $known);

        return $left === [] ? $ids : $left;
    }

    private function fail(string $error): null
    {
        $this->error = $error;

        return null;
    }

    private static function id(mixed $raw): ?int
    {
        return (is_string($raw) || is_int($raw)) && preg_match(self::ID_PATTERN, (string) $raw) && (int) $raw > 0
            ? (int) $raw
            : null;
    }

    /** @return int[] */
    private static function ids(mixed $clean): array
    {
        return is_array($clean) ? array_values(array_filter($clean, is_int(...))) : [];
    }
}

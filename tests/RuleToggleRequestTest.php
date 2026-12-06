<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\BackendPostRedirectGet;
use Okay\Core\EntityFactory;
use Okay\Core\Request;
use Okay\Core\Response;
use Okay\Core\Settings;
use Okay\Modules\Sviat\BundleDeals\Backend\Controllers\BundleDealsAdmin;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleCandidatesEntity;
use Okay\Modules\Sviat\BundleDeals\Entities\BundleRulesEntity;
use Okay\Modules\Sviat\BundleDeals\Services\BundleRules;
use Okay\Modules\Sviat\BundleDeals\Services\BundleSettings;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Перемикач правила шле власну форму. Навіть якщо в запит потрапили відмічені рядки, дія над ними
 * чи порядок (стара сторінка з кешу «назад», підроблений запит), змінюється лише це правило.
 */
class RuleToggleRequestTest extends TestCase
{
    /** @var list<array{0: string, 1: mixed, 2?: mixed}> */
    private array $calls = [];

    private array $post = [];

    /** @var list<string> */
    private array $messages = [];

    /** @var array<string, mixed> */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->post = $_POST;
    }

    protected function tearDown(): void
    {
        $_POST = $this->post;
    }

    public function testToggleIgnoresCheckedRowsActionAndOrder(): void
    {
        $this->submit('toggleRule', ['bd_action' => 'rule_toggle', 'toggle_rule' => '7', 'check' => ['7', '8'], 'action' => 'delete', 'positions' => ['8' => '8', '7' => '7']]);

        $this->assertSame([['update', 7, ['enabled' => 0]]], $this->calls);
    }

    /** Контроль: той самий набір полів у формі списку справді видаляє й переставляє. */
    public function testListFormWouldApplyThem(): void
    {
        $this->submit('updateRulesList', ['bd_action' => 'rules_list', 'check' => ['7', '8'], 'action' => 'delete', 'positions' => ['8' => '8', '7' => '7']]);

        $this->assertContains(['delete', [7, 8]], $this->calls);
        $this->assertContains(['update', 8, ['position' => 1]], $this->calls);
        $this->assertSame(['rules_saved'], $this->messages);
        $this->assertSame(1, $this->stored['sviat_bundle_full_rebuild_pending'] ?? null);
    }

    /**
     * Форма списку шле порядок завжди. Той самий порядок і дія, що нічого не міняє (увімкнути
     * увімкнені), — не зміна: ні запису, ні «Правила оновлено», ні перерахунку.
     */
    public function testListFormWithoutChangesChangesNothing(): void
    {
        $this->submit('updateRulesList', ['bd_action' => 'rules_list', 'check' => ['7', '8'], 'action' => 'enable', 'positions' => ['7' => '7', '8' => '8']]);

        $this->assertSame([], $this->calls);
        $this->assertSame([], $this->messages);
        $this->assertArrayNotHasKey('sviat_bundle_full_rebuild_pending', $this->stored);
    }

    /** @param array<string, mixed> $post */
    private function submit(string $method, array $post): void
    {
        $_POST = $post;
        $entity = $this->createStub(BundleRulesEntity::class);
        $entity->method('findOne')->willReturn((object) ['id' => 7, 'enabled' => 1]);
        $rows = [7 => (object) ['id' => 7, 'enabled' => 1, 'position' => 1], 8 => (object) ['id' => 8, 'enabled' => 1, 'position' => 2]];
        $entity->method('find')->willReturnCallback(static fn(array $filter): array => array_values(
            isset($filter['id']) ? array_intersect_key($rows, array_flip((array) $filter['id'])) : $rows
        ));
        $entity->method('update')->willReturnCallback(function ($ids, $fields) {
            $this->calls[] = ['update', $ids, $fields];

            return true;
        });
        $entity->method('delete')->willReturnCallback(function ($ids) {
            $this->calls[] = ['delete', $ids];

            return true;
        });
        $candidates = $this->createStub(BundleCandidatesEntity::class);
        $factory = $this->createStub(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static fn(string $class): object => $class === BundleCandidatesEntity::class ? $candidates : $entity);

        $controller = new ReflectionClass(BundleDealsAdmin::class)->newInstanceWithoutConstructor();
        new ReflectionProperty($controller, 'request')->setValue($controller, new class extends Request {
            public function __construct()
            {
            }

            public function post($name = null, $type = null, $default = null)
            {
                return $name === null ? $_POST : ($_POST[$name] ?? $default);
            }

            public static function getRootUrl()
            {
                return 'http://shop.test';
            }

        });
        new ReflectionProperty($controller, 'response')->setValue($controller, new class extends Response {
            public function __construct()
            {
            }

            public static function redirectTo(string $resource, int $responseCode = 302): void
            {
            }
        });
        new ReflectionProperty($controller, 'postRedirectGet')->setValue($controller, new class extends BackendPostRedirectGet {
            public function __construct()
            {
            }

            public function __destruct()
            {
            }

            /** @var list<string> */
            public array $messages = [];

            public function storeMessageSuccess($message)
            {
                $this->messages[] = $message;
            }
        });
        $prg = new ReflectionProperty($controller, 'postRedirectGet')->getValue($controller);
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->stored[$name] ?? null);
        $settings->method('set')->willReturnCallback(function ($name, $value): void {
            $this->stored[$name] = $value;
        });

        new ReflectionMethod($controller, $method)->invoke(
            $controller,
            new BundleRules($factory),
            new BundleSettings($settings),
        );
        $this->messages = $prg->messages;
    }
}

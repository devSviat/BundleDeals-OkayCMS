<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Admin\Helpers\BackendProductsHelper;
use Okay\Core\Scheduler\Schedule;
use Okay\Entities\ProductsEntity;
use Okay\Modules\Sviat\BundleDeals\Extenders\BackendExtender;
use Okay\Modules\Sviat\BundleDeals\Init\Init;
use PHPUnit\Framework\TestCase;

/**
 * Розширення модуля чіпляються до методів ядра за назвою: перейменування в ядрі мовчки вимкнуло б
 * чергу перерахунку чи прибирання видалених товарів. Тест кличе справжній Init::init() і перевіряє,
 * що кожен розширюваний метод і кожен обробник існують.
 */
class InitExtensionsTest extends TestCase
{
    public function testEveryExtensionTargetsExistingMethods(): void
    {
        $init = new class extends Init {
            /** @var list<array{0: array{0: class-string, 1: string}, 1: array{0: class-string, 1: string}}> */
            public array $extensions = [];

            public function __construct()
            {
            }

            protected function registerChainExtension($expandable, $extension)
            {
                $this->extensions[] = [$expandable, $extension];
            }

            protected function registerQueueExtension($expandable, $extension)
            {
                $this->extensions[] = [$expandable, $extension];
            }

            protected function addPermission($permission)
            {
            }

            protected function addBackendControllerPermission($controllerClass, $permission)
            {
            }

            protected function registerBackendController($controllerClass)
            {
            }

            protected function extendBackendMenu($firstLevelName, array $menuItemsByControllers, $icon = null)
            {
            }

            public function registerPurchaseDiscountSign(string $sign, string $name, string $description)
            {
            }

            public function registerSchedule(Schedule $schedule): void
            {
            }
        };

        $init->init();

        $this->assertNotEmpty($init->extensions);
        foreach ($init->extensions as [$expandable, $extension]) {
            $this->assertTrue(method_exists($expandable[0], $expandable[1]), implode('::', $expandable));
            $this->assertTrue(method_exists($extension[0], $extension[1]), implode('::', $extension));
        }
        foreach (['add', 'update', 'enable', 'disable', 'actionAddSecondCategories', 'actionMoveToCategory', 'actionMoveToBrand'] as $method) {
            $this->assertContains([BackendProductsHelper::class, $method], array_column($init->extensions, 0), $method);
        }
        $this->assertContains(
            [[ProductsEntity::class, 'delete'], [BackendExtender::class, 'forgetDeletedProducts']],
            $init->extensions
        );
    }
}

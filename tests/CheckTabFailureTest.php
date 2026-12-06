<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\Design;
use Okay\Core\Request;
use Okay\Modules\Sviat\BundleDeals\Backend\AdminOptions;
use Okay\Modules\Sviat\BundleDeals\Backend\Controllers\BundleDealsAdmin;
use Okay\Modules\Sviat\BundleDeals\Services\OfferExplainer;
use Okay\Modules\Sviat\BundleDeals\Services\ShownPrice;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** Помилка бази на вкладці «Перевірка»: менеджер бачить повідомлення, а не сторінку 500. */
class CheckTabFailureTest extends TestCase
{
    public function testExplainFailureShowsMessageAndLogs(): void
    {
        $explainer = $this->createStub(OfferExplainer::class);
        $explainer->method('findProducts')->willReturn([]);
        $explainer->method('explain')->willThrowException(new \RuntimeException('db gone'));

        $assigned = [];
        $design = $this->createStub(Design::class);
        $design->method('assign')->willReturnCallback(function ($name, $value = null) use (&$assigned): void {
            $assigned[$name] = $value;
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('db gone'));

        $controller = new ReflectionClass(BundleDealsAdmin::class)->newInstanceWithoutConstructor();
        new ReflectionProperty($controller, 'design')->setValue($controller, $design);
        new ReflectionProperty($controller, 'request')->setValue($controller, new class extends Request {
            public function __construct()
            {
            }

            public function get($name, $type = null, $default = null, $stripTags = true)
            {
                return ['q' => 'чохол', 'product_id' => '5'][$name] ?? $default;
            }
        });

        new ReflectionMethod($controller, 'checkTab')->invoke(
            $controller,
            $explainer,
            new ReflectionClass(ShownPrice::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(AdminOptions::class)->newInstanceWithoutConstructor(),
            $logger,
        );

        $this->assertSame('check_failed', $assigned['message_error'] ?? null);
        $this->assertArrayNotHasKey('bd_check', $assigned);
    }
}

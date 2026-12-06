<?php

namespace Modules\Sviat\BundleDeals;

use Okay\Core\EntityFactory;
use Okay\Core\Request;
use Okay\Entities\UserCartItemsEntity;
use Okay\Modules\Sviat\BundleDeals\Services\BundleOrigins;
use PHPUnit\Framework\TestCase;

/**
 * Знімок кошика береться на старті модулів, а ядро зливає кошик пізніше: гостю — з куки (Cart::init),
 * покупцю з кабінетом — з user_cart_items (UserHelper::mergeCart). Рядок, що є лише там, теж «був».
 */
class BundleOriginsSnapshotTest extends TestCase
{
    private array $post = [];
    private ?array $session = null;
    private array $cookie = [];

    protected function setUp(): void
    {
        $this->post = $_POST;
        $this->session = $_SESSION ?? null;
        $this->cookie = $_COOKIE;
        $_SESSION = [];
        $_POST = ['sviat_bundle_main' => '7'];
    }

    protected function tearDown(): void
    {
        $_POST = $this->post;
        $_COOKIE = $this->cookie;
        if ($this->session === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->session;
        }
    }

    public function testGuestLineOnlyInCookieWasThere(): void
    {
        $_COOKIE['shopping_cart'] = json_encode(['30' => 2]);
        $_SESSION['shopping_cart'] = [50 => 1];

        $origins = $this->origins([]);
        $origins->snapshotCart();

        $this->assertFalse($origins->lineCreatedNow(30));
        $this->assertSame(2, $origins->amountBefore(30));
        $this->assertFalse($origins->lineCreatedNow(50));
        $this->assertTrue($origins->lineCreatedNow(40));
        $this->assertSame(0, $origins->amountBefore(40));
    }

    /** Гостьовий кошик зливається з кукою за більшою кількістю, як Cart::init. */
    public function testGuestCookieAndSessionMergeByLargerAmount(): void
    {
        $_COOKIE['shopping_cart'] = json_encode(['30' => 2]);
        $_SESSION['shopping_cart'] = [30 => 5];

        $origins = $this->origins([]);
        $origins->snapshotCart();

        $this->assertSame(5, $origins->amountBefore(30));
    }

    public function testLoggedInLineOnlyInDatabaseWasThere(): void
    {
        $_SESSION['user_id'] = 5;
        $_COOKIE['shopping_cart'] = json_encode(['60' => 1]);

        $origins = $this->origins([(object) ['variant_id' => 30, 'amount' => 3]]);
        $origins->snapshotCart();

        $this->assertFalse($origins->lineCreatedNow(30));
        $this->assertSame(3, $origins->amountBefore(30));
        $this->assertTrue($origins->lineCreatedNow(60), 'кука гостя покупцю з кабінетом не зливається');
    }

    /** Фронт ядра для покупця з кабінетом викликає mergeCart(true): кошик — лише рядки з бази, сесію скинуто. */
    public function testLoggedInCartIsDatabaseOnly(): void
    {
        $_SESSION['user_id'] = 5;
        $_SESSION['shopping_cart'] = [30 => 9, 50 => 1];

        $origins = $this->origins([(object) ['variant_id' => 30, 'amount' => 3]]);
        $origins->snapshotCart();

        $this->assertSame(3, $origins->amountBefore(30));
        $this->assertTrue($origins->lineCreatedNow(50));
    }

    public function testNoSnapshotWithoutBundleRequest(): void
    {
        $_POST = [];
        $origins = $this->origins([]);
        $origins->snapshotCart();

        $this->assertFalse($origins->lineCreatedNow(40));
        $this->assertNull($origins->amountBefore(40));
    }

    /** @param array<int, object> $dbItems */
    private function origins(array $dbItems): BundleOrigins
    {
        $items = $this->createStub(UserCartItemsEntity::class);
        $items->method('find')->willReturn($dbItems);
        $factory = $this->createStub(EntityFactory::class);
        $factory->method('get')->willReturn($items);

        return new BundleOrigins(new Request(), $factory);
    }
}

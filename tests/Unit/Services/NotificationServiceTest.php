<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Customer;
use App\Models\Notification;
use App\Models\Product;
use App\Models\SavTicket;
use App\Models\Shop;
use App\Models\User;
use App\Services\NotificationService;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NotificationServiceTest extends TestCase
{
    private NotificationService $service;
    private Shop $shopA;
    private Shop $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(NotificationService::class);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'technicien', 'guard_name' => 'web']);

        $this->shopA = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $this->shopB = Shop::create(['name' => 'Boutique B', 'code' => 'SHB', 'is_active' => true]);
    }

    private function makeUser(string $role, ?int $shopId): User
    {
        $user = User::factory()->create(['shop_id' => $shopId, 'is_active' => true]);
        $user->assignRole($role);
        return $user;
    }

    public function test_create_populates_type_config_icon_and_color(): void
    {
        $user = $this->makeUser('admin', $this->shopA->id);

        $notification = $this->service->create($user, Notification::TYPE_SYSTEM, 'Titre', 'Message');

        $this->assertSame($user->id, $notification->user_id);
        $this->assertSame('Titre', $notification->title);
        $this->assertNotEmpty($notification->icon);
    }

    public function test_notify_role_only_targets_given_role(): void
    {
        $admin      = $this->makeUser('admin', $this->shopA->id);
        $technician = $this->makeUser('technicien', $this->shopA->id);

        $this->service->notifyRole('technicien', Notification::TYPE_SYSTEM, 'T', 'M');

        $this->assertSame(1, Notification::where('user_id', $technician->id)->count());
        $this->assertSame(0, Notification::where('user_id', $admin->id)->count());
    }

    public function test_stock_low_only_notifies_admins_of_products_shop(): void
    {
        $adminShopA  = $this->makeUser('admin', $this->shopA->id);
        $adminShopB  = $this->makeUser('admin', $this->shopB->id);
        $product     = Product::factory()->create(['shop_id' => $this->shopA->id, 'quantity_in_stock' => 2, 'stock_alert_threshold' => 5]);

        $this->service->stockLow($product);

        $this->assertSame(1, Notification::where('user_id', $adminShopA->id)->where('type', Notification::TYPE_STOCK_LOW)->count());
        $this->assertSame(0, Notification::where('user_id', $adminShopB->id)->count());
    }

    public function test_sav_created_notifies_shop_staff_and_super_admins_without_shop(): void
    {
        $shopStaff  = $this->makeUser('caissiere', $this->shopA->id);
        $otherShop  = $this->makeUser('caissiere', $this->shopB->id);
        $superAdmin = $this->makeUser('admin', null);

        $customer = Customer::factory()->create(['shop_id' => $this->shopA->id]);
        $ticket = SavTicket::create([
            'shop_id'           => $this->shopA->id,
            'ticket_number'     => 'SAV-0001',
            'customer_id'       => $customer->id,
            'type'              => 'complaint',
            'issue_description' => 'Test',
            'priority'          => 'medium',
            'status'            => 'open',
            'created_by'        => $shopStaff->id,
        ]);

        $this->service->savCreated($ticket);

        $this->assertSame(1, Notification::where('user_id', $shopStaff->id)->count());
        $this->assertSame(1, Notification::where('user_id', $superAdmin->id)->count());
        $this->assertSame(0, Notification::where('user_id', $otherShop->id)->count());
    }

    public function test_sale_completed_only_notifies_when_above_threshold(): void
    {
        $admin = $this->makeUser('admin', $this->shopA->id);
        $sale  = \App\Models\Sale::create([
            'shop_id' => $this->shopA->id, 'user_id' => $admin->id, 'client_type' => 'customer',
            'subtotal' => 50_000, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 50_000,
            'amount_paid' => 50_000, 'amount_given' => 50_000, 'amount_due' => 0,
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);

        $this->service->saleCompleted($sale, threshold: 100_000);
        $this->assertSame(0, Notification::where('type', Notification::TYPE_SALE_COMPLETED)->count());

        $this->service->saleCompleted($sale, threshold: 10_000);
        $this->assertSame(1, Notification::where('type', Notification::TYPE_SALE_COMPLETED)->count());
    }

    public function test_mark_all_as_read_only_affects_target_user(): void
    {
        $user  = $this->makeUser('admin', $this->shopA->id);
        $other = $this->makeUser('admin', $this->shopA->id);

        $this->service->create($user, Notification::TYPE_SYSTEM, 'A', 'A');
        $this->service->create($user, Notification::TYPE_SYSTEM, 'B', 'B');
        $this->service->create($other, Notification::TYPE_SYSTEM, 'C', 'C');

        $updated = $this->service->markAllAsRead($user);

        $this->assertSame(2, $updated);
        $this->assertSame(0, $this->service->unreadCount($user));
        $this->assertSame(1, $this->service->unreadCount($other));
    }

    public function test_broadcast_reaches_all_active_users_only(): void
    {
        $active   = $this->makeUser('admin', $this->shopA->id);
        $inactive = User::factory()->create(['shop_id' => $this->shopA->id, 'is_active' => false]);

        $this->service->broadcast('Titre', 'Message');

        $this->assertSame(1, Notification::where('user_id', $active->id)->count());
        $this->assertSame(0, Notification::where('user_id', $inactive->id)->count());
    }
}

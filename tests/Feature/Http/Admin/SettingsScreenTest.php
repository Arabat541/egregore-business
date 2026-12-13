<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Écran Paramètres (admin). */
final class SettingsScreenTest extends TestCase
{
    private User $admin;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true]);
        $this->admin->assignRole('admin');
        $this->shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
    }

    private function share(?int $shopId): ?string
    {
        return Setting::where('key', 'technician_labor_share')->where('shop_id', $shopId)->value('value');
    }

    public function test_main_save_does_not_touch_technician_shares(): void
    {
        $this->actingAs($this->admin)->post(route('admin.settings.labor-shares'), [
            'global_share' => 40, 'shop_shares' => [$this->shop->id => 30],
        ]);

        $this->put(route('admin.settings.update'), ['company_name' => 'EGREGORE']);
        $this->assertSame('40', $this->share(null));

        $this->put(route('admin.settings.update'), ['shop_id' => $this->shop->id, 'company_name' => 'EGREGORE B1']);
        $this->assertSame('30', $this->share($this->shop->id));
    }

    public function test_a_new_payment_method_keeps_its_type_and_methods_are_toggled_not_deleted(): void
    {
        $this->actingAs($this->admin)->post(route('admin.payment-methods.store'), [
            'name' => 'Djamo', 'code' => 'djamo', 'type' => 'mobile_money', 'is_active' => '1',
        ])->assertSessionHas('success');
        $djamo = PaymentMethod::where('code', 'djamo')->firstOrFail();
        $this->assertSame('mobile_money', $djamo->type);

        $this->post(route('admin.payment-methods.store'), ['name' => 'X', 'code' => 'x', 'type' => 'bitcoin'])
            ->assertSessionHasErrors('type');

        $page = $this->get(route('admin.settings.index'))->getContent();
        $this->assertStringContainsString('name="type"', $page);
        $this->assertStringNotContainsString('payment-methods/' . $djamo->id . '"', $page); // plus de suppression

        $this->post(route('admin.payment-methods.toggle', $djamo))->assertSessionHas('success');
        $this->assertFalse($djamo->fresh()->is_active);
        $this->delete('/admin/payment-methods/' . $djamo->id);
        $this->assertNotNull($djamo->fresh());

        $cash = PaymentMethod::create(['name' => 'Espèces', 'code' => 'cash', 'type' => 'cash', 'is_active' => true, 'sort_order' => 1]);
        $this->post(route('admin.payment-methods.toggle', $cash))->assertSessionHas('error');
        $this->assertTrue($cash->fresh()->is_active);
    }

    public function test_settings_that_do_nothing_are_gone_and_logo_switch_works(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.settings.index'))->getContent();
        foreach (['company_website', 'company_tva', 'invoice_prefix', 'quote_prefix', 'repair_prefix', 'default_tva_rate',
                  'invoice_footer', 'repair_default_diagnostic_fee', 'repair_terms', 'notify_low_stock', 'notify_repair_ready',
                  'send_sms_notifications', 'receipt_printer_name', 'receipt_width', 'auto_print_receipt'] as $key) {
            $this->assertStringNotContainsString('name="' . $key . '"', $page, $key);
        }
        $this->assertStringContainsString('name="print_logo"', $page);

        $this->put(route('admin.settings.update'), ['company_name' => 'EGREGORE']); // logo décoché
        $this->assertSame('0', Setting::where('key', 'print_logo')->whereNull('shop_id')->value('value'));
        $this->assertFalse((bool) Setting::get('print_logo', '1', null));
    }

    public function test_company_tab_says_where_it_is_used(): void
    {
        $this->actingAs($this->admin)->get(route('admin.settings.index'))
            ->assertSee('Le reçu de vente utilise la fiche de la boutique');
    }

    public function test_backup_file_is_not_left_on_the_server(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Admin/SettingController.php'));
        $this->assertStringContainsString('deleteFileAfterSend', $src);
    }

    public function test_unknown_shop_and_shop_checkbox_inheritance(): void
    {
        $this->actingAs($this->admin)->get(route('admin.settings.index', ['shop_id' => 999]))
            ->assertRedirect(route('admin.settings.index'));
        $this->put(route('admin.settings.update'), ['shop_id' => 999, 'company_name' => 'X'])
            ->assertSessionHasErrors('shop_id');

        // Même valeur que le global : pas de réglage propre à la boutique
        Setting::updateOrCreate(['key' => 'print_logo', 'shop_id' => null], ['value' => '1', 'is_global' => true]);
        $this->put(route('admin.settings.update'), ['shop_id' => $this->shop->id, 'print_logo' => '1']);
        $this->assertNull(Setting::where('key', 'print_logo')->where('shop_id', $this->shop->id)->value('value'));

        $this->put(route('admin.settings.update'), ['shop_id' => $this->shop->id]); // décoché : diffère du global
        $this->assertSame('0', Setting::where('key', 'print_logo')->where('shop_id', $this->shop->id)->value('value'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use App\Models\Shop;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Couche mobile commune : fichiers chargés partout, écran d'accueil du téléphone, comportements de base. */
final class MobileLayerTest extends TestCase
{
    private function cashier(): User
    {
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $shop = Shop::create(['name' => 'Boutique A', 'code' => 'SHA', 'is_active' => true]);
        $user = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);
        $user->assignRole('caissiere');

        return $user;
    }

    public function test_layout_loads_mobile_assets_with_cache_busting(): void
    {
        $this->actingAs($this->cashier())->get(route('cashier.dashboard'))->assertOk()
            ->assertSee('css/mobile.css?v=', false)
            ->assertSee('js/mobile.js?v=', false)
            ->assertSee('rel="manifest"', false)
            ->assertSee('name="theme-color"', false)
            ->assertSee('apple-touch-icon', false);
    }

    /** Les listes deviennent des fiches au téléphone ; les tableaux de saisie, de fenêtre ou sans en-tête restent des tableaux. */
    public function test_mobile_js_turns_list_tables_into_cards_and_skips_form_tables(): void
    {
        $js = (string) file_get_contents(public_path('js/mobile.js'));

        foreach (["matchMedia('(max-width: 767.98px)')", 'table-keep', 'data-label', 'MutationObserver', 'tbody input, tbody select, tbody textarea', '.modal', 'thead'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
        $this->assertStringContainsString('table.table-cards', (string) file_get_contents(public_path('css/mobile.css')));
    }

    /** Composants de l'étape 2 : filtres repliés, sections repliables, barre d'action fixe, claviers numériques. */
    public function test_mobile_js_provides_filters_collapse_action_bar_and_keyboards(): void
    {
        $js = (string) file_get_contents(public_path('js/mobile.js'));

        foreach (['data-mobile-filters', 'data-mobile-collapse', 'data-mirror', 'data-mirror-disabled', 'inputmode', "'invalid'"] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
        $this->assertStringContainsString('.mobile-action-bar', (string) file_get_contents(public_path('css/mobile.css')));
    }

    /** Étape 4 : cartes de chiffres en grille de deux au téléphone ; raccourcis de période visibles hors des filtres repliés. */
    public function test_mobile_layer_has_kpi_grid_and_keeps_period_shortcuts(): void
    {
        $this->assertStringContainsString(':has(> .card, > a > .card)', (string) file_get_contents(public_path('css/mobile.css')));
        $this->assertStringContainsString('data-mobile-keep', (string) file_get_contents(public_path('js/mobile.js')));
    }

    /** Pas de touches F2/F3 ni de flèches au doigt : l'aide clavier n'apparaît que sur grand écran avec une souris. */
    public function test_keyboard_hints_are_hidden_on_phones(): void
    {
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertStringContainsString("matchMedia('(min-width: 768px) and (hover: hover) and (pointer: fine)')", $layout);
        $this->assertStringContainsString('<div class="modal-footer border-0 pt-0 justify-content-start d-none d-md-flex">', $layout);
    }

    /** Sous 16 px, Safari iPhone zoome à chaque toucher d'un champ : la règle doit viser aussi les tailles -sm, au téléphone seulement. */
    public function test_mobile_css_prevents_ios_zoom_on_fields(): void
    {
        $css = (string) file_get_contents(public_path('css/mobile.css'));

        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 767\.98px\) \{[^@]*\.form-control-sm[^{]*\.form-select-sm[^{]*\{[^}]*font-size: 16px/s',
            $css,
            'Champs de 16 px au téléphone absents (zoom iPhone)'
        );
    }

    public function test_manifest_is_valid_and_its_icons_exist(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true);

        $this->assertIsArray($manifest, 'Le manifeste doit être du JSON valide');
        $this->assertSame('EGREGORE BUSINESS', $manifest['name']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/', $manifest['start_url']);
        $this->assertSame(['192x192', '512x512', '512x512'], array_column($manifest['icons'], 'sizes'));
        $this->assertSame(['any', 'any', 'maskable'], array_column($manifest['icons'], 'purpose'));
        foreach ($manifest['icons'] as $icon) {
            $file = public_path(ltrim((string) parse_url($icon['src'], PHP_URL_PATH), '/'));
            [$width, $height] = (array) getimagesize($file);
            $this->assertSame($icon['sizes'], "{$width}x{$height}");
            // Fond opaque : l'iPhone remplit une icône transparente en noir.
            $corner = imagecolorsforindex($image = imagecreatefrompng($file), imagecolorat($image, 0, 0));
            $this->assertSame(['red' => 255, 'green' => 255, 'blue' => 255, 'alpha' => 0], $corner);
        }
    }

    public function test_every_page_head_shows_the_logo_in_the_browser_tab(): void
    {
        $this->assertSame('image/vnd.microsoft.icon', getimagesize(public_path('favicon.ico'))['mime'] ?? null);

        foreach (['layouts/app', 'storefront/layouts/app', 'auth/login', 'auth/two-factor', 'public/repair-tracking',
            'public/sale-tracking', 'public/reseller-portal/login', 'public/reseller-portal/dashboard'] as $view) {
            $this->assertStringContainsString('<link rel="icon" href="{{ asset(\'favicon.ico\') }}?v=2">',
                (string) file_get_contents(resource_path("views/{$view}.blade.php")), $view);
        }
    }

    public function test_login_page_offers_the_installation(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('apple-touch-icon', false);
    }
}

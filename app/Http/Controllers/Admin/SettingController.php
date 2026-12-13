<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use App\Support\MysqlClient;

/**
 * Paramétrage du système - Admin uniquement
 * Supporte les paramètres globaux et par boutique
 */
class SettingController extends Controller
{
    public const PAYMENT_TYPES = [
        'cash'         => 'Espèces (entre dans le tiroir-caisse)',
        'mobile_money' => 'Mobile money',
        'card'         => 'Carte bancaire',
        'bank'         => 'Virement bancaire',
    ];

    public function index(Request $request)
    {
        $shops = Shop::active()->orderBy('name')->get();
        $selectedShopId = $request->get('shop_id');
        $selectedShop = $selectedShopId ? Shop::find($selectedShopId) : null;
        if ($selectedShopId && !$selectedShop) {
            return redirect()->route('admin.settings.index')->with('error', 'Cette boutique n\'existe pas.');
        }
        
        // Récupérer les paramètres selon le contexte
        if ($selectedShopId) {
            // Paramètres pour une boutique spécifique
            // D'abord les globaux, puis on override avec ceux de la boutique
            $globalSettings = Setting::whereNull('shop_id')->pluck('value', 'key')->toArray();
            $shopSettings = Setting::where('shop_id', $selectedShopId)->pluck('value', 'key')->toArray();
            $settings = array_merge($globalSettings, $shopSettings);
        } else {
            // Paramètres globaux uniquement
            $settings = Setting::whereNull('shop_id')->pluck('value', 'key')->toArray();
        }
        
        $paymentMethods = PaymentMethod::ordered()->get();

        // Part technicien par boutique : override shop ou valeur globale
        $globalLaborShare = (int) (Setting::whereNull('shop_id')->where('key', 'technician_labor_share')->value('value') ?? 50);
        $shopLaborShares  = $shops->mapWithKeys(function ($shop) use ($globalLaborShare) {
            $shopValue = Setting::where('key', 'technician_labor_share')->where('shop_id', $shop->id)->value('value');
            return [$shop->id => [
                'shop'       => $shop,
                'percent'    => $shopValue !== null ? (int) $shopValue : null,
                'effective'  => $shopValue !== null ? (int) $shopValue : $globalLaborShare,
                'is_custom'  => $shopValue !== null,
            ]];
        });

        return view('admin.settings.index', compact('settings', 'paymentMethods', 'shops', 'selectedShopId', 'selectedShop', 'globalLaborShare', 'shopLaborShares'));
    }

    public function update(Request $request)
    {
        $request->validate(['shop_id' => 'nullable|integer|exists:shops,id']);
        $shopId = $request->shop_id;

        // Seulement les réglages réellement utilisés par l'application.
        // La part technicien a son propre formulaire (updateLaborShares) : jamais ici,
        // sinon ce bouton l'effacerait.
        $settingKeys = [
            'company_name', 'company_phone', 'company_email', 'company_whatsapp',
            'company_facebook', 'company_address', 'company_siret',
            'repair_warranty_days', 'sale_warranty_days',
            'print_logo',
        ];

        // Valeurs des checkboxes (si non cochées, elles ne sont pas envoyées)
        $checkboxKeys = ['print_logo'];

        foreach ($settingKeys as $key) {
            $value = $request->input($key);

            // Pour les checkboxes, mettre 0 si non présentes
            if (in_array($key, $checkboxKeys)) {
                $value = $request->has($key) ? '1' : '0';
                // Boutique : identique au global = pas de réglage propre (elle suit le global)
                if ($shopId && $value === (string) (Setting::where('key', $key)->whereNull('shop_id')->value('value') ?? '1')) {
                    $value = null;
                }
            }

            // Si la valeur est vide et on est sur une boutique, on ne sauvegarde pas (utilise global)
            if ($shopId && ($value === null || $value === '')) {
                // Supprimer le paramètre de la boutique si existant
                Setting::where('key', $key)->where('shop_id', $shopId)->delete();
                continue;
            }
            
            if ($shopId) {
                // Paramètre spécifique à une boutique
                $existing = Setting::where('key', $key)->where('shop_id', $shopId)->first();
                
                if ($existing) {
                    $existing->update(['value' => $value]);
                } else {
                    // Récupérer info du paramètre global
                    $global = Setting::where('key', $key)->whereNull('shop_id')->first();
                    
                    Setting::create([
                        'key' => $key,
                        'value' => $value,
                        'type' => $global->type ?? 'string',
                        'group' => $global->group ?? 'general',
                        'description' => $global->description ?? null,
                        'shop_id' => $shopId,
                        'is_global' => false,
                    ]);
                }
            } else {
                // Paramètre global
                Setting::updateOrCreate(
                    ['key' => $key, 'shop_id' => null],
                    ['value' => $value, 'is_global' => true]
                );
            }
        }

        // Vider le cache des paramètres modifiés
        foreach ($settingKeys as $key) {
            Cache::forget("setting.{$key}.global");
            if ($shopId) {
                Cache::forget("setting.{$key}.shop.{$shopId}");
            }
        }

        $shopName = $shopId ? Shop::find($shopId)->name : 'Global';
        ActivityLog::log('update', null, null, null, "Mise à jour des paramètres: {$shopName}");

        $redirectUrl = route('admin.settings.index');
        if ($shopId) {
            $redirectUrl .= '?shop_id=' . $shopId;
        }

        return redirect($redirectUrl)->with('success', 'Paramètres mis à jour avec succès.');
    }

    /**
     * Mettre à jour la part technicien (global + par boutique en une seule soumission)
     */
    public function updateLaborShares(Request $request)
    {
        $request->validate([
            'global_share'    => 'required|integer|min:0|max:100',
            'shop_shares'     => 'nullable|array',
            'shop_shares.*'   => 'nullable|integer|min:0|max:100',
        ]);

        // Valeur globale
        Setting::updateOrCreate(
            ['key' => 'technician_labor_share', 'shop_id' => null],
            ['value' => (string) $request->integer('global_share'), 'type' => 'integer', 'group' => 'repairs', 'is_global' => true]
        );
        Cache::forget('setting.technician_labor_share.global');
        // Invalider aussi les caches boutiques (qui pourraient avoir mis en cache le taux global)
        foreach (Shop::pluck('id') as $sid) {
            Cache::forget("setting.technician_labor_share.shop.{$sid}");
        }

        // Valeurs par boutique
        foreach ((array) $request->input('shop_shares', []) as $shopId => $percent) {
            $shopId = (int) $shopId;
            if ($percent === null || $percent === '') {
                Setting::where('key', 'technician_labor_share')->where('shop_id', $shopId)->delete();
            } else {
                Setting::updateOrCreate(
                    ['key' => 'technician_labor_share', 'shop_id' => $shopId],
                    ['value' => (string) (int) $percent, 'type' => 'integer', 'group' => 'repairs', 'is_global' => false]
                );
            }
            Cache::forget("setting.technician_labor_share.shop.{$shopId}");
        }

        ActivityLog::log('update', null, null, null, 'Mise à jour des parts techniciens par boutique');

        return redirect()->route('admin.settings.index')
            ->with('success', 'Parts techniciens mises à jour.')
            ->withFragment('pane-reparations');
    }

    /**
     * Réinitialiser les paramètres d'une boutique aux valeurs globales
     */
    public function resetToGlobal($shopId)
    {
        $shop = Shop::findOrFail($shopId);
        
        // Supprimer tous les paramètres spécifiques à cette boutique
        Setting::where('shop_id', $shopId)->delete();

        ActivityLog::log('update', null, null, null, "Réinitialisation des paramètres: {$shop->name}");

        return redirect()
            ->route('admin.settings.index', ['shop_id' => $shopId])
            ->with('success', "Paramètres de {$shop->name} réinitialisés aux valeurs globales.");
    }

    /**
     * Créer une sauvegarde de la base de données
     */
    public function backup(Request $request)
    {
        try {
            $filename = 'backup_' . date('Y-m-d_His') . '.sql';
            $backupPath = storage_path('backups/' . $filename);

            if (!file_exists(storage_path('backups'))) {
                mkdir(storage_path('backups'), 0755, true);
            }

            if (config('database.connections.' . config('database.default') . '.driver') !== 'mysql') {
                return back()->with('error', 'Ce téléchargement SQL ne fonctionne qu\'avec MySQL. Utilisez la page Maintenance.');
            }

            // mysqldump lancé par proc_open : exec() est désactivé chez Hostinger.
            MysqlClient::dump($backupPath);

            if (file_exists($backupPath)) {
                ActivityLog::log('create', null, null, null, "Sauvegarde créée: {$filename}");

                // Une copie complète de la base ne reste pas sur le serveur
                return response()->download($backupPath, $filename, [
                    'Content-Type' => 'application/sql',
                ])->deleteFileAfterSend(true);
            }

            return back()->with('error', 'Erreur lors de la création de la sauvegarde.');
        } catch (\Throwable $e) {
            return back()->with('error', $this->handleException($e, 'backup'));
        }
    }

    public function storePaymentMethod(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50|unique:payment_methods,code',
            // Le type décide si l'argent entre dans le tiroir-caisse (espèces) ou non
            'type' => 'required|in:' . implode(',', array_keys(self::PAYMENT_TYPES)),
            'is_active' => 'nullable',
        ], ['type.required' => 'Choisissez le type du mode de paiement.']);

        $paymentMethod = PaymentMethod::create([
            'name'       => $validated['name'],
            'code'       => $validated['code'],
            'type'       => $validated['type'],
            'is_active'  => $request->has('is_active'),
            'sort_order' => (int) PaymentMethod::max('sort_order') + 1,
        ]);

        ActivityLog::log('create', $paymentMethod, null, $paymentMethod->toArray(), "Création mode de paiement: {$paymentMethod->name}");

        return back()->with('success', 'Mode de paiement créé avec succès.');
    }

    /** Activer / désactiver (jamais supprimer : les anciennes ventes s'y réfèrent). */
    public function togglePaymentMethod(PaymentMethod $paymentMethod)
    {
        if ($paymentMethod->code === 'cash' && $paymentMethod->is_active) {
            return back()->with('error', 'Le mode « Espèces » ne peut pas être désactivé.');
        }

        $paymentMethod->update(['is_active' => !$paymentMethod->is_active]);
        $status = $paymentMethod->is_active ? 'activé' : 'désactivé';
        ActivityLog::log('update', $paymentMethod, null, null, "Mode de paiement {$status}: {$paymentMethod->name}");

        return back()->with('success', "Mode de paiement « {$paymentMethod->name} » {$status}.");
    }
}

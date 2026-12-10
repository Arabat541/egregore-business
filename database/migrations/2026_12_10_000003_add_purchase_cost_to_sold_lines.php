<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coût d'achat unitaire figé au moment de la vente / de la pose / du retour.
 * Avant, les marges se calculaient avec products.purchase_price, le prix
 * d'AUJOURD'HUI : changer un prix d'achat réécrivait les marges passées.
 *
 * Les lignes existantes reçoivent le prix d'achat actuel (le seul connu).
 */
return new class extends Migration
{
    private const TABLES = ['sale_items', 'repair_parts', 'product_returns'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('purchase_cost', 12, 2)->nullable();
            });

            DB::table($table)
                ->whereNull('purchase_cost')
                ->update([
                    'purchase_cost' => DB::raw(
                        "(SELECT products.purchase_price FROM products WHERE products.id = {$table}.product_id)"
                    ),
                ]);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('purchase_cost');
            });
        }
    }
};

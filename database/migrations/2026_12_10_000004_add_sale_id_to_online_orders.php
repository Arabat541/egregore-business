<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Une commande en ligne payée devient une vente (sans nouvelle sortie de stock :
 * le stock est sorti à la commande). Elle entre ainsi dans la caisse choisie et
 * dans tous les rapports (CA, marge, bénéfice), comme une vente en boutique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->foreignId('sale_id')->nullable()->after('shop_id')->constrained('sales')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_id');
        });
    }
};

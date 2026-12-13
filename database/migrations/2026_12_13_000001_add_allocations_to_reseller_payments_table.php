<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reseller_payments', function (Blueprint $table) {
            // Répartition du paiement par facture { sale_id: montant } : l'annulation
            // rend exactement ce qui a été payé, facture par facture.
            $table->json('allocations')->nullable()->after('sale_id');
        });
    }

    public function down(): void
    {
        Schema::table('reseller_payments', function (Blueprint $table) {
            $table->dropColumn('allocations');
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Les mouvements de stock générés par une commande en ligne (checkout
     * public, sans opérateur authentifié) n'ont pas d'utilisateur associé.
     * La colonne était NOT NULL à la création de la table ; cette migration
     * corrige les environnements déjà déployés (le fichier de création a
     * été modifié en place, ce qui ne suffit pas pour une base existante).
     */
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};

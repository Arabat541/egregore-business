<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le statut « irréparable » (Repair::STATUS_UNREPAIRABLE) est utilisé par l'application
 * (bouton du technicien, tableaux de bord, notifications) mais n'avait jamais été ajouté
 * à la liste de la colonne : MySQL refusait la valeur et le changement de statut échouait.
 */
return new class extends Migration
{
    private const BEFORE = "'pending_payment','paid_pending_diagnosis','in_diagnosis','waiting_parts','in_repair','repaired','ready_for_pickup','delivered','cancelled'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return; // SQLite (tests) : pas de liste fermée à modifier
        }

        DB::statement('ALTER TABLE repairs MODIFY COLUMN status ENUM(' . self::BEFORE . ",'unrepairable') NOT NULL DEFAULT 'pending_payment'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // La valeur disparaît : les réparations irréparables repassent « réparé » (diagnostic terminé, à rendre).
        DB::table('repairs')->where('status', 'unrepairable')->update(['status' => 'repaired']);
        DB::statement('ALTER TABLE repairs MODIFY COLUMN status ENUM(' . self::BEFORE . ") NOT NULL DEFAULT 'pending_payment'");
    }
};

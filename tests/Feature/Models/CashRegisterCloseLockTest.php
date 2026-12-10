<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Exceptions\CashRegisterClosedException;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Shop;
use App\Models\User;
use Tests\TestCase;

/**
 * Une caisse clôturée ne bouge plus : ni seconde clôture (caissière + admin en même
 * temps), ni écriture arrivée juste après le calcul du solde attendu.
 */
final class CashRegisterCloseLockTest extends TestCase
{
    private function openRegister(): CashRegister
    {
        $shop = Shop::create(['name' => 'Boutique', 'code' => 'B1', 'is_active' => true]);
        $user = User::factory()->create(['shop_id' => $shop->id, 'is_active' => true]);

        return CashRegister::openRegister($user, 10_000);
    }

    public function test_second_close_of_the_same_register_is_refused(): void
    {
        $register = $this->openRegister();
        $stale    = CashRegister::findOrFail($register->id); // deux requêtes ont lu « ouverte »

        $register->close(10_000, 'caissière');

        try {
            $stale->close(7_000, 'admin');
            $this->fail('La seconde clôture aurait dû être refusée.');
        } catch (CashRegisterClosedException) {
        }

        $this->assertSame(10_000.0, (float) $register->fresh()->closing_balance);
    }

    /**
     * Entrée / sortie manuelle : appelées hors transaction. Le verrou de relecture ne
     * tient que dans une transaction (MySQL le relâche sinon tout de suite) :
     * addTransaction doit ouvrir la sienne autour de la relecture et de l'écriture.
     */
    public function test_manual_cash_in_writes_inside_a_transaction(): void
    {
        $register = $this->openRegister();
        $baseline = \Illuminate\Support\Facades\DB::transactionLevel();
        $levelAtInsert = null;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$levelAtInsert): void {
            if (str_starts_with(strtolower($q->sql), 'insert into "cash_transactions"')) {
                $levelAtInsert = \Illuminate\Support\Facades\DB::transactionLevel();
            }
        });

        app(\App\Services\CashRegisterService::class)->cashIn($register, 2_000, 'Appoint', $register->user_id);

        $this->assertNotNull($levelAtInsert);
        $this->assertGreaterThan($baseline, $levelAtInsert);
    }

    public function test_transaction_on_a_register_closed_meanwhile_is_refused(): void
    {
        $register = $this->openRegister();
        $stale    = CashRegister::findOrFail($register->id); // une vente a lu la caisse avant la clôture

        $register->close(10_000);

        try {
            $stale->addTransaction(CashTransaction::TYPE_INCOME, CashTransaction::CATEGORY_SALE, 5_000, 'cash');
            $this->fail("L'écriture sur une caisse clôturée aurait dû être refusée.");
        } catch (CashRegisterClosedException) {
        }

        $this->assertSame(0, CashTransaction::where('cash_register_id', $register->id)->count());
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CashRegister\InsufficientCashException;
use App\Exceptions\CashRegisterClosedException;
use App\Exceptions\Expense\ExpenseNotEditableException;
use App\Exceptions\Expense\ExpenseNotPendingException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ExpenseService
{
    private const REGISTER_METHODS = ['cash', 'mobile_money'];

    public function create(array $validated, User $user, ?string $receiptPath): Expense
    {
        $category = ExpenseCategory::where('shop_id', $user->shop_id)
            ->findOrFail($validated['expense_category_id']);

        $status = $category->requires_approval ? 'pending' : 'approved';

        // Espèces et Mobile Money sont comptés à la clôture de caisse : la dépense doit en sortir.
        $cashRegister = null;
        if (in_array($validated['payment_method'], self::REGISTER_METHODS, true)) {
            $cashRegister = CashRegister::where('shop_id', $user->shop_id)
                ->where('user_id', $user->id)
                ->where('status', 'open')
                ->first();

            if (!$cashRegister) {
                throw new CashRegisterClosedException('Vous devez avoir une caisse ouverte pour les dépenses en espèces ou en Mobile Money.');
            }
        }

        return DB::transaction(function () use ($validated, $user, $receiptPath, $status, $cashRegister): Expense {
            $expense = Expense::create([
                'shop_id'              => $user->shop_id,
                'user_id'              => $user->id,
                'cash_register_id'     => $cashRegister?->id,
                'expense_category_id'  => $validated['expense_category_id'],
                'amount'               => $validated['amount'],
                'description'          => $validated['description'],
                'notes'                => $validated['notes'] ?? null,
                'beneficiary'          => $validated['beneficiary'] ?? null,
                'expense_date'         => $validated['expense_date'],
                'receipt_number'       => $validated['receipt_number'] ?? null,
                'receipt_image'        => $receiptPath,
                'payment_method'       => $validated['payment_method'],
                'status'               => $status,
                'approved_by'          => $status === 'approved' ? $user->id : null,
                'approved_at'          => $status === 'approved' ? now() : null,
            ]);

            if ($status === 'approved' && $cashRegister) {
                $this->takeOutOfRegister($expense, $cashRegister);
            }

            ActivityLog::log('expense', $expense, null, $expense->toArray(), "Dépense enregistrée: {$expense->reference}");

            return $expense;
        });
    }

    public function update(Expense $expense, array $validated, ?string $newReceiptPath): void
    {
        if (!$expense->isPending()) {
            throw new ExpenseNotEditableException();
        }

        $oldData = $expense->toArray();

        if ($newReceiptPath) {
            if ($expense->receipt_image) {
                Storage::disk('public')->delete($expense->receipt_image);
            }
            $validated['receipt_image'] = $newReceiptPath;
        }

        $expense->update($validated);

        ActivityLog::log('expense', $expense, $oldData, $expense->fresh()->toArray(), "Dépense modifiée: {$expense->reference}");
    }

    public function delete(Expense $expense): void
    {
        if (!$expense->isPending()) {
            throw new ExpenseNotEditableException('Cette dépense ne peut pas être supprimée.');
        }

        if ($expense->receipt_image) {
            Storage::disk('public')->delete($expense->receipt_image);
        }

        ActivityLog::log('expense', $expense, $expense->toArray(), null, "Dépense supprimée: {$expense->reference}");

        $expense->delete();
    }

    public function approve(Expense $expense, User $user): void
    {
        if (!$expense->isPending()) {
            throw new ExpenseNotPendingException('Cette dépense ne peut pas être approuvée.');
        }

        DB::transaction(function () use ($expense, $user): void {
            // Verrou + relecture : un double clic n'approuve / ne décaisse pas deux fois.
            Expense::withoutGlobalScopes()->whereKey($expense->id)->lockForUpdate()->first();
            $expense->refresh();
            if (!$expense->isPending()) {
                throw new ExpenseNotPendingException('Cette dépense ne peut pas être approuvée.');
            }

            if (in_array($expense->payment_method, self::REGISTER_METHODS, true)) {
                // L'argent sort quand la dépense est approuvée. Une caisse clôturée ne
                // bouge plus : on prend la caisse ouverte de la caissière qui a fait la demande.
                $cashRegister = CashRegister::withoutGlobalScope('shop')->find($expense->cash_register_id);
                if ($cashRegister?->status !== 'open') {
                    $cashRegister = CashRegister::getOpenRegisterForUser($expense->user_id);
                }
                if (!$cashRegister) {
                    throw new CashRegisterClosedException(
                        "La caisse de {$expense->user?->name} est fermée. Approuvez cette dépense quand elle aura ouvert sa caisse : l'argent doit en sortir."
                    );
                }

                $expense->cash_register_id = $cashRegister->id;
                $this->takeOutOfRegister($expense, $cashRegister);
            }

            $expense->approve($user->id);

            ActivityLog::log('expense', $expense, ['status' => 'pending'], ['status' => 'approved'], "Dépense approuvée: {$expense->reference}");
        });
    }

    public function reject(Expense $expense, User $user): void
    {
        if (!$expense->isPending()) {
            throw new ExpenseNotPendingException('Cette dépense ne peut pas être rejetée.');
        }

        DB::transaction(function () use ($expense, $user): void {
            // Même verrou que approve() : un rejet ne peut pas écraser une approbation déjà décaissée.
            Expense::withoutGlobalScopes()->whereKey($expense->id)->lockForUpdate()->first();
            $expense->refresh();
            if (!$expense->isPending()) {
                throw new ExpenseNotPendingException('Cette dépense ne peut pas être rejetée.');
            }

            $expense->reject($user->id);

            ActivityLog::log('expense', $expense, ['status' => 'pending'], ['status' => 'rejected'], "Dépense rejetée: {$expense->reference}");
        });
    }

    /** On ne sort pas plus d'espèces que le tiroir n'en contient (le solde Mobile Money du compte n'est pas connu). */
    private function takeOutOfRegister(Expense $expense, CashRegister $cashRegister): void
    {
        if ($expense->payment_method === 'cash') {
            $available = $cashRegister->cashOnHand();
            if ((float) $expense->amount > $available + 0.01) {
                throw InsufficientCashException::create((float) $expense->amount, $available);
            }
        }

        $cashRegister->addTransaction(
            CashTransaction::TYPE_EXPENSE,
            CashTransaction::CATEGORY_EXPENSE,
            (float) $expense->amount,
            $expense->payment_method,
            $expense,
            "Dépense: {$expense->description}"
        );
    }
}

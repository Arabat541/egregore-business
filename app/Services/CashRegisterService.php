<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CashRegister\InsufficientCashException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\User;

final class CashRegisterService
{
    public function open(User $user, float $openingBalance, ?string $notes = null): CashRegister
    {
        $cashRegister = CashRegister::openRegister($user, $openingBalance, $notes);

        ActivityLog::log('create', $cashRegister, null, $cashRegister->toArray(), 'Ouverture de caisse');

        return $cashRegister;
    }

    public function close(CashRegister $cashRegister, float $closingBalance, ?string $notes = null): void
    {
        $cashRegister->close($closingBalance, $notes);

        ActivityLog::log('update', $cashRegister, null, $cashRegister->toArray(), 'Clôture de caisse');
    }

    /**
     * @param  int  $performedBy  Utilisateur ayant réellement effectué l'opération
     *                            (un admin peut agir sur la caisse d'une caissière).
     */
    /**
     * Entrée de caisse manuelle (espèces uniquement — ajustement de tiroir).
     */
    public function cashIn(CashRegister $cashRegister, float $amount, ?string $description, int $performedBy): CashTransaction
    {
        $description ??= 'Entrée de caisse';

        $transaction = $cashRegister->addTransaction(
            CashTransaction::TYPE_INCOME,
            CashTransaction::CATEGORY_ADJUSTMENT,
            $amount,
            'cash',
            null,
            $description,
            $performedBy
        );

        ActivityLog::log('create', $transaction, null, $transaction->toArray(), "Entrée de caisse: {$amount} FCFA");

        return $transaction;
    }

    /**
     * Sortie de caisse manuelle (espèces uniquement — ajustement de tiroir).
     */
    public function cashOut(CashRegister $cashRegister, float $amount, string $description, int $performedBy): CashTransaction
    {
        // On ne sort pas plus d'espèces que le tiroir n'en contient (même règle que les dépenses).
        $available = $cashRegister->cashOnHand();
        if (abs($amount) > $available + 0.01) {
            throw InsufficientCashException::create(abs($amount), $available);
        }

        $transaction = $cashRegister->addTransaction(
            CashTransaction::TYPE_EXPENSE,
            CashTransaction::CATEGORY_ADJUSTMENT,
            abs($amount),
            'cash',
            null,
            $description,
            $performedBy
        );

        ActivityLog::log('create', $transaction, null, $transaction->toArray(), "Sortie de caisse: {$amount} FCFA - {$description}");

        return $transaction;
    }
}

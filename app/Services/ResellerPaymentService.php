<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CashRegisterClosedException;
use App\Exceptions\Reseller\DuplicatePaymentException;
use App\Exceptions\Reseller\EmptyPaymentException;
use App\Exceptions\Reseller\MissingPaymentMethodException;
use App\Exceptions\Reseller\PaymentAlreadyCancelledException;
use App\Exceptions\Reseller\PaymentExceedsDebtException;
use App\Exceptions\Reseller\InvoiceNotPayableException;
use App\Exceptions\Reseller\PaymentExceedsInvoiceException;
use App\Exceptions\Reseller\ReturnExceedsPurchasedQuantityException;
use App\Exceptions\Reseller\ReturnValueExceedsInvoiceException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\Reseller;
use App\Models\ResellerPayment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

final class ResellerPaymentService
{
    /**
     * Fixe le prix de chaque retour côté serveur — jamais celui du formulaire.
     * Ligne de vente connue → prix réellement facturé (remise ligne incluse),
     * sinon prix revendeur du produit.
     *
     * @param  array<array{product_id?:int,quantity?:int,unit_price?:float,sale_item_id?:int}>  $returns
     * @return array<array{product_id?:int,quantity?:int,unit_price:float,sale_item_id?:int}>
     */
    public function priceReturns(array $returns): array
    {
        foreach ($returns as $i => $r) {
            if (empty($r['product_id']) || empty($r['quantity'])) {
                continue;
            }

            $saleItem = !empty($r['sale_item_id']) ? SaleItem::find($r['sale_item_id']) : null;

            $sale     = $saleItem ? Sale::withoutGlobalScopes()->find($saleItem->sale_id) : null;

            if ($saleItem && $sale && (int) $saleItem->product_id === (int) $r['product_id'] && $saleItem->quantity > 0) {
                $returns[$i]['unit_price'] = $saleItem->paidUnitPrice($sale);
            } else {
                $product = Product::find($r['product_id']);
                $returns[$i]['unit_price'] = (float) ($product?->reseller_price ?? $product?->normal_price ?? 0);
            }
        }

        return $returns;
    }

    /**
     * Chaque retour rattaché à une ligne de facture : la ligne doit appartenir à une
     * vente non annulée de CE revendeur, pour ce produit, et la quantité ne peut pas
     * dépasser « achetée − déjà retournée ». Les retours d'un paiement annulé sont
     * supprimés à l'annulation : la somme des retours existants est donc nette.
     *
     * @param  array<array{product_id?:int,quantity?:int,sale_item_id?:int}>  $returns
     *
     * @throws ReturnExceedsPurchasedQuantityException
     */
    private function assertReturnsAvailable(Reseller $reseller, array $returns): void
    {
        $requested = [];

        foreach ($returns as $r) {
            if (empty($r['product_id']) || empty($r['quantity']) || empty($r['sale_item_id'])) {
                continue;
            }

            $quantity = (int) $r['quantity'];
            $item     = SaleItem::find($r['sale_item_id']);
            $sale     = $item ? Sale::withoutGlobalScopes()->find($item->sale_id) : null;
            $name     = Product::withoutGlobalScopes()->find($r['product_id'])?->name ?? 'Produit';

            if (
                !$item || !$sale
                || (int) $item->product_id !== (int) $r['product_id']
                || (int) $sale->reseller_id !== (int) $reseller->id
                || $sale->payment_status === 'cancelled'
            ) {
                throw ReturnExceedsPurchasedQuantityException::create($quantity, 0, $name);
            }

            $requested[$item->id] = ($requested[$item->id] ?? 0) + $quantity;
            $alreadyReturned      = (int) ProductReturn::withoutGlobalScopes()->where('sale_item_id', $item->id)->sum('quantity');
            $returnable           = max(0, (int) $item->quantity - $alreadyReturned);

            if ($requested[$item->id] > $returnable) {
                throw ReturnExceedsPurchasedQuantityException::create($requested[$item->id], $returnable, $name);
            }
        }
    }

    /**
     * Vérifie les retours (quantité vs achetée, valeur vs facture), qu'un montant
     * ou retour est bien fourni, que le total ne dépasse pas la dette de LA
     * boutique courante (distincte de la dette globale multi-boutiques vérifiée
     * dans processPayment()), et qu'un mode de paiement est choisi si espèces > 0.
     *
     * @param  array<array{product_id?:int,quantity?:int,unit_price?:float,sale_id?:int,sale_item_id?:int}>  $returns
     *
     * @throws ReturnExceedsPurchasedQuantityException|ReturnValueExceedsInvoiceException
     * @throws EmptyPaymentException|PaymentExceedsDebtException|MissingPaymentMethodException
     */
    public function validatePaymentRequest(
        array $returns,
        float $cashAmount,
        float $returnAmount,
        float $shopDebt,
        ?PaymentMethod $paymentMethod,
    ): void {
        $returnsBySale = [];

        foreach ($returns as $return) {
            if (empty($return['product_id']) || empty($return['quantity'])) {
                continue;
            }

            $quantity = (int) $return['quantity'];

            if (!empty($return['sale_item_id'])) {
                $saleItem = SaleItem::find($return['sale_item_id']);
                if ($saleItem && $quantity > (int) $saleItem->quantity) {
                    $product = Product::find($return['product_id']);
                    throw ReturnExceedsPurchasedQuantityException::create(
                        $quantity,
                        (int) $saleItem->quantity,
                        $product->name ?? 'Produit'
                    );
                }
            }

            $lineValue = (float) $return['unit_price'] * $quantity;
            $saleKey   = $return['sale_id'] ?? 'global';
            $returnsBySale[$saleKey] = ($returnsBySale[$saleKey] ?? 0.0) + $lineValue;
        }

        foreach ($returnsBySale as $saleId => $returnValue) {
            if ($saleId === 'global') {
                continue;
            }
            $sale = Sale::find($saleId);
            // Retourner jusqu'au total_amount est autorisé même si une partie a déjà
            // été payée : l'excédent sera redistribué sur les autres factures ouvertes.
            if ($sale && $returnValue > (float) $sale->total_amount) {
                throw ReturnValueExceedsInvoiceException::create($returnValue, (float) $sale->total_amount);
            }
        }

        $totalPayment = $cashAmount + $returnAmount;

        if ($totalPayment <= 0) {
            throw new EmptyPaymentException();
        }

        if ($totalPayment > $shopDebt) {
            throw PaymentExceedsDebtException::create($totalPayment, $shopDebt);
        }

        if ($cashAmount > 0 && !$paymentMethod) {
            throw new MissingPaymentMethodException();
        }
    }

    /**
     * Paiement global : espèces + retours de produits optionnels.
     *
     * @param  array{
     *   cash_amount?: float,
     *   payment_method_id?: int,
     *   sale_id?: int,
     *   notes?: string,
     *   returns?: array<array{product_id:int,quantity:int,unit_price:float,condition:string,restock?:bool,sale_id?:int,sale_item_id?:int}>
     * } $validated
     */
    public function processPayment(
        Reseller $reseller,
        array $validated,
        ?PaymentMethod $paymentMethod,
        CashRegister $cashRegister,
        int $userId,
        int $shopId,
    ): ResellerPayment {
        $cashAmount   = (float) ($validated['cash_amount'] ?? 0);
        $returns      = $this->priceReturns($validated['returns'] ?? []);
        $returnAmount = 0.0;

        foreach ($returns as $r) {
            if (!empty($r['product_id']) && !empty($r['quantity'])) {
                $returnAmount += (float) $r['unit_price'] * (int) $r['quantity'];
            }
        }

        $totalPayment = $cashAmount + $returnAmount;

        if ($totalPayment > (float) $reseller->current_debt + 0.01) {
            throw PaymentExceedsDebtException::create($totalPayment, (float) $reseller->current_debt);
        }

        return DB::transaction(function () use (
            $reseller, $validated, $paymentMethod, $cashRegister,
            $userId, $shopId, $cashAmount, $returns, $returnAmount, $totalPayment
        ): ResellerPayment {
            // Verrou + relecture : un double envoi attend ici que le premier soit
            // terminé, puis voit la dette déjà réduite.
            $reseller = $this->lockReseller($reseller, $userId, $totalPayment);

            if ($totalPayment > (float) $reseller->current_debt + 0.01) {
                throw PaymentExceedsDebtException::create($totalPayment, (float) $reseller->current_debt);
            }

            // Sous le verrou du revendeur : deux paiements simultanés ne peuvent pas
            // retourner la même ligne de facture.
            $this->assertReturnsAvailable($reseller, $returns);

            $debtBefore = (float) $reseller->current_debt;

            $payment = ResellerPayment::create([
                'reseller_id'       => $reseller->id,
                'user_id'           => $userId,
                'shop_id'           => $shopId,
                // Réparti sur les plus anciennes factures : aucune facture attachée, sinon
                // l'annulation remettrait la dette sur une facture que ce paiement n'a pas payée.
                'sale_id'           => null,
                'amount'            => $totalPayment,
                'cash_amount'       => $cashAmount,
                'return_amount'     => $returnAmount,
                'has_product_return'=> count($returns) > 0,
                'debt_before'       => $debtBefore,
                'debt_after'        => 0,
                'payment_method'    => $paymentMethod?->type ?? 'product_return',
                'notes'             => $validated['notes'] ?? null,
            ]);

            foreach ($returns as $r) {
                if (empty($r['product_id']) || empty($r['quantity'])) {
                    continue;
                }
                $product = Product::find($r['product_id']);
                if (!$product) {
                    continue;
                }
                ProductReturn::create([
                    'reseller_id'          => $reseller->id,
                    'reseller_payment_id'  => $payment->id,
                    'sale_id'              => $r['sale_id'] ?? null,
                    'sale_item_id'         => $r['sale_item_id'] ?? null,
                    'product_id'           => $r['product_id'],
                    'user_id'              => $userId,
                    'shop_id'              => $shopId,
                    'quantity'             => (int) $r['quantity'],
                    'unit_price'           => (float) $r['unit_price'],
                    'total_value'          => (float) $r['unit_price'] * (int) $r['quantity'],
                    'condition'            => $r['condition'],
                    'restock'              => isset($r['restock']) ? (bool) $r['restock'] : ($r['condition'] !== 'damaged'),
                    'reason'               => 'Retour pour paiement créance',
                    'notes'                => null,
                ]);
            }

            $reseller->reduceDebt($totalPayment);
            $allocations = ResellerPayment::distributePaymentToSales($reseller, $totalPayment, $shopId);
            $payment->update([
                'allocations' => $allocations,
                'debt_after'  => $reseller->getShopDebt($shopId),
            ]);

            if ($cashAmount > 0) {
                $description = "Paiement créance {$reseller->company_name}";
                if ($returnAmount > 0) {
                    $description .= ' (+ retour produits: ' . number_format($returnAmount, 0, ',', ' ') . ' FCFA)';
                }
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_INCOME,
                    CashTransaction::CATEGORY_DEBT_PAYMENT,
                    $cashAmount,
                    $paymentMethod->type,
                    $payment,
                    $description
                );
            }

            ActivityLog::log('payment', $payment, null, $payment->toArray(), "Paiement créance: {$reseller->company_name}");

            return $payment;
        });
    }

    /**
     * Annuler un paiement et inverser toutes ses répercussions.
     *
     * Paiement sur une facture : on la rouvre. Paiement global : on rouvre exactement
     * les factures qu'il a payées (allocations). Ancien paiement sans allocations :
     * on remonte les factures de sa boutique antérieures à lui, sans jamais retirer
     * ce qui a été encaissé au comptoir.
     */
    public function cancelPayment(ResellerPayment $payment, string $reason, int $cancelledBy): void
    {
        if ($payment->is_cancelled) {
            throw new PaymentAlreadyCancelledException();
        }

        DB::transaction(function () use ($payment, $reason, $cancelledBy): void {
            // Verrou + relecture : une double annulation ne rembourse qu'une fois.
            $payment = ResellerPayment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->is_cancelled) {
                throw new PaymentAlreadyCancelledException();
            }

            $reseller = $payment->reseller;
            $payment->load('productReturns.product');

            // 1. Marquer comme annulé
            $payment->update([
                'cancelled_at'        => now(),
                'cancelled_by'        => $cancelledBy,
                'cancellation_reason' => $reason,
            ]);

            // 2. Inverser les retours produits (dé-stocker ce qui avait été remis en stock)
            foreach ($payment->productReturns as $ret) {
                if ($ret->restock && $ret->condition !== ProductReturn::CONDITION_DAMAGED) {
                    $product = $ret->product;
                    if ($product) {
                        // Annulation : on ne bloque pas (décrément simple), mais le
                        // mouvement doit porter avant/après (colonnes NOT NULL) et
                        // une quantité négative (sortie), sinon l'insertion échoue.
                        $before = (int) $product->quantity_in_stock;
                        $product->decrement('quantity_in_stock', $ret->quantity);
                        StockMovement::create([
                            'product_id'      => $product->id,
                            'user_id'         => $cancelledBy,
                            'shop_id'         => $payment->shop_id,
                            'type'            => StockMovement::TYPE_EXIT,
                            'quantity'        => -(int) $ret->quantity,
                            'quantity_before' => $before,
                            'quantity_after'  => $before - (int) $ret->quantity,
                            'reason'          => 'Annulation paiement PAY-' . str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT),
                        ]);
                    }
                }
                $ret->delete();
            }

            // 3. Annuler l'effet de CE paiement sur les ventes (sans toucher aux autres)
            $amountToReverse = (float) $payment->amount;

            if ($payment->sale_id) {
                $sale = Sale::withoutGlobalScope('shop')->find($payment->sale_id);
                if ($sale) {
                    $newPaid = max(0.0, (float) $sale->amount_paid - $amountToReverse);
                    $newDue  = min((float) $sale->total_amount, (float) $sale->amount_due + $amountToReverse);
                    $sale->update([
                        'amount_paid'    => $newPaid,
                        'amount_due'     => $newDue,
                        'payment_status' => $newDue > 0 ? 'credit' : 'paid',
                    ]);
                }
            } elseif (is_array($payment->allocations)) {
                foreach ($payment->allocations as $saleId => $paid) {
                    $sale = Sale::withoutGlobalScope('shop')->find($saleId);
                    if (!$sale || $sale->payment_status === 'cancelled') {
                        continue;
                    }
                    $undo    = min((float) $paid, (float) $sale->amount_paid);
                    $newPaid = (float) $sale->amount_paid - $undo;
                    $newDue  = min((float) $sale->total_amount, (float) $sale->amount_due + $undo);
                    $sale->update([
                        'amount_paid'    => max(0.0, $newPaid),
                        'amount_due'     => $newDue,
                        'payment_status' => $newDue > 0 ? 'credit' : 'paid',
                    ]);
                }
            } else {
                // Ancien paiement (avant l'enregistrement des allocations) : FIFO inverse
                // sur les factures de SA boutique antérieures à lui. On ne retire jamais
                // ce qui a été encaissé au comptoir pour la facture (vente payée cash).
                $remaining = $amountToReverse;
                $sales = Sale::withoutGlobalScope('shop')
                    ->where('reseller_id', $reseller->id)
                    ->where('shop_id', $payment->shop_id)
                    ->where('payment_status', '!=', 'cancelled')
                    ->where('amount_paid', '>', 0)
                    ->where('created_at', '<=', $payment->created_at)
                    ->orderBy('created_at', 'desc')
                    ->get();

                foreach ($sales as $sale) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $paidAtCounter = (float) CashTransaction::where('transactionable_type', Sale::class)
                        ->where('transactionable_id', $sale->id)
                        ->where('type', CashTransaction::TYPE_INCOME)
                        ->sum('amount');
                    $canUndo = min($remaining, max(0.0, (float) $sale->amount_paid - $paidAtCounter));
                    if ($canUndo <= 0) {
                        continue;
                    }
                    $newPaid = (float) $sale->amount_paid - $canUndo;
                    $newDue  = (float) $sale->amount_due + $canUndo;
                    $sale->update([
                        'amount_paid'    => max(0.0, $newPaid),
                        'amount_due'     => min((float) $sale->total_amount, $newDue),
                        'payment_status' => $newDue > 0 ? 'credit' : 'paid',
                    ]);
                    $remaining -= $canUndo;
                }
            }

            // 4. Recalculer current_debt
            $newDebt = (float) Sale::withoutGlobalScope('shop')
                ->where('reseller_id', $reseller->id)
                ->where('payment_status', '!=', 'cancelled')
                ->sum('amount_due');
            $reseller->update(['current_debt' => $newDebt]);

            // 5. Annuler la transaction de caisse (entrée créée lors du paiement)
            $cashTx = CashTransaction::where('transactionable_type', ResellerPayment::class)
                ->where('transactionable_id', $payment->id)
                ->first();
            if ($cashTx && (float) $payment->cash_amount > 0) {
                // Caisse d'origine encore ouverte : l'argent y est, on corrige là.
                // Sinon (clôturée) : l'argent sort maintenant, de la caisse ouverte
                // de la personne qui annule — une caisse clôturée ne bouge plus.
                $register = $cashTx->cashRegister?->status === 'open'
                    ? $cashTx->cashRegister
                    : CashRegister::getOpenRegisterForUser($cancelledBy);
                if (!$register) {
                    throw new CashRegisterClosedException(
                        'Ouvrez votre caisse : le montant encaissé doit en sortir pour annuler ce paiement.'
                    );
                }

                $register->addTransaction(
                    CashTransaction::TYPE_EXPENSE,
                    CashTransaction::CATEGORY_ADJUSTMENT,
                    (float) $payment->cash_amount,
                    $payment->payment_method,
                    $payment,
                    'Annulation paiement PAY-' . str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT) . ' — ' . $reason
                );
            }

            // 6. Journaliser
            ActivityLog::log(
                'cancel',
                $payment,
                null,
                ['reason' => $reason, 'amount' => $payment->amount],
                'Annulation paiement créance ' . $reseller->company_name
                    . ' — PAY-' . str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT)
            );
        });
    }

    /**
     * Paiement partiel d'une facture spécifique.
     */
    /**
     * À appeler dans la transaction : verrouille le revendeur (les paiements
     * concurrents passent l'un après l'autre) et refuse le même paiement reçu
     * deux fois en moins de 10 secondes (double clic).
     *
     * @throws DuplicatePaymentException
     */
    private function lockReseller(Reseller $reseller, int $userId, float $amount): Reseller
    {
        $locked = Reseller::lockForUpdate()->findOrFail($reseller->id);

        $duplicate = ResellerPayment::where('reseller_id', $locked->id)
            ->where('user_id', $userId)
            ->where('amount', $amount)
            ->where('created_at', '>=', now()->subSeconds(10))
            ->exists();

        if ($duplicate) {
            throw new DuplicatePaymentException();
        }

        return $locked;
    }

    public function processInvoicePartialPayment(
        Reseller $reseller,
        Sale $sale,
        float $cashAmount,
        PaymentMethod $paymentMethod,
        CashRegister $cashRegister,
        int $userId,
        ?int $shopId = null,
    ): ResellerPayment {
        if ($cashAmount > (float) $sale->amount_due + 0.01) {
            throw PaymentExceedsInvoiceException::create($cashAmount, (float) $sale->amount_due);
        }

        return DB::transaction(function () use (
            $reseller, $sale, $cashAmount, $paymentMethod, $cashRegister, $userId, $shopId
        ): ResellerPayment {
            $reseller = $this->lockReseller($reseller, $userId, $cashAmount);
            $sale     = Sale::withoutGlobalScopes()->lockForUpdate()->findOrFail($sale->id);

            // La facture doit être celle de CE revendeur (sinon sa dette baisse pendant
            // qu'on solde la facture d'un autre), dans cette boutique, et pas annulée.
            if (
                (int) $sale->reseller_id !== (int) $reseller->id
                || $sale->payment_status === 'cancelled'
                || ($shopId !== null && (int) $sale->shop_id !== $shopId)
            ) {
                throw new InvoiceNotPayableException();
            }

            if ($cashAmount > (float) $sale->amount_due + 0.01) {
                throw PaymentExceedsInvoiceException::create($cashAmount, (float) $sale->amount_due);
            }

            $debtBefore    = (float) $reseller->current_debt;
            $newAmountPaid = (float) $sale->amount_paid + $cashAmount;
            $newAmountDue  = (float) $sale->amount_due  - $cashAmount;

            $update = [
                'amount_paid' => $newAmountPaid,
                'amount_due'  => max(0.0, $newAmountDue),
            ];
            if ($newAmountDue <= 0) {
                $update['payment_status'] = 'paid';
            }
            $sale->update($update);

            $reseller->reduceDebt($cashAmount);

            $payment = ResellerPayment::create([
                'reseller_id'       => $reseller->id,
                'user_id'           => $userId,
                'shop_id'           => $shopId,
                'sale_id'           => $sale->id,
                'amount'            => $cashAmount,
                'cash_amount'       => $cashAmount,
                'return_amount'     => 0,
                'has_product_return'=> false,
                'debt_before'       => $debtBefore,
                'debt_after'        => $shopId ? $reseller->getShopDebt($shopId) : $reseller->fresh()->current_debt,
                'payment_method'    => $paymentMethod->type,
                'notes'             => 'Paiement partiel facture ' . $sale->invoice_number,
            ]);

            $cashRegister->addTransaction(
                CashTransaction::TYPE_INCOME,
                CashTransaction::CATEGORY_DEBT_PAYMENT,
                $cashAmount,
                $paymentMethod->type,
                $payment,
                "Paiement créance {$reseller->company_name} - Facture {$sale->invoice_number}"
            );

            ActivityLog::log('payment', $payment, null, $payment->toArray(), "Paiement partiel facture: {$sale->invoice_number}");

            return $payment;
        });
    }
}

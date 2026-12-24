<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CashRegisterClosedException;
use App\Exceptions\InsufficientCreditException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\Sale\GlobalDiscountTooHighException;
use App\Exceptions\Sale\LineDiscountExceedsAmountException;
use App\Exceptions\Sale\MissingResellerPriceException;
use App\Exceptions\Sale\MissingSellingPriceException;
use App\Exceptions\Sale\PriceTamperedException;
use App\Exceptions\Sale\ReceivedAmountBelowTotalException;
use App\Exceptions\Sale\SaleAlreadyCancelledException;
use App\Exceptions\Sale\SaleBelowCostException;
use App\Exceptions\Sale\SaleCannotBeModifiedException;
use App\Exceptions\Sale\SaleHasLaterOperationsException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SaleService
{
    /**
     * Calcule le prix correct selon la quantité et le type de client.
     * Clients comptoir/enregistrés → prix normal uniquement.
     * Revendeurs → grille dégressive (réparateur / demi-gros / gros), jamais le prix normal.
     * Un prix à 0 F compte comme non rempli : palier suivant, ou vente refusée.
     *
     * @throws MissingSellingPriceException|MissingResellerPriceException
     */
    public function calculateCorrectPrice(Product $product, int $quantity, string $clientType): float
    {
        if ($clientType !== 'reseller') {
            return (float) $product->normal_price ?: throw MissingSellingPriceException::forProduct($product->name);
        }

        $resellerPrice = (float) $product->reseller_price ?: throw MissingResellerPriceException::forProduct($product->name);

        $qtyWholesale     = (int) ($product->qty_wholesale_min      ?? 10);
        $qtySemiWholesale = (int) ($product->qty_semi_wholesale_min ?? 3);

        if ($quantity >= $qtyWholesale) {
            return (float) $product->wholesale_price ?: (float) $product->semi_wholesale_price ?: $resellerPrice;
        }

        if ($quantity >= $qtySemiWholesale) {
            return (float) $product->semi_wholesale_price ?: $resellerPrice;
        }

        return $resellerPrice;
    }

    /**
     * Vérifie stock, prix (anti-manipulation), remises ligne/globale, crédit
     * revendeur et règle "particulier paie comptant" — avant toute écriture.
     *
     * @throws InsufficientStockException|MissingSellingPriceException|MissingResellerPriceException|PriceTamperedException
     * @throws LineDiscountExceedsAmountException|GlobalDiscountTooHighException
     * @throws InsufficientCreditException|ReceivedAmountBelowTotalException
     */
    public function validateSaleRequest(array $validated, Collection $products): void
    {
        foreach ($validated['items'] as $item) {
            $product = $products->get($item['product_id']);

            if (!$product->hasStock((int) $item['quantity'])) {
                throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
            }

            $correctPrice = $this->calculateCorrectPrice($product, (int) $item['quantity'], $validated['client_type']);
            if (abs((float) $item['unit_price'] - $correctPrice) > 0.01) {
                throw PriceTamperedException::forProduct($product->name, $correctPrice);
            }

            $lineTotal = (float) $item['unit_price'] * (int) $item['quantity'];
            if ((float) ($item['discount'] ?? 0) > $lineTotal) {
                throw LineDiscountExceedsAmountException::forProduct($product->name, $lineTotal);
            }
        }

        $subtotal = (float) collect($validated['items'])->sum(
            fn(array $i): float => ((float) $i['unit_price'] * (int) $i['quantity']) - (float) ($i['discount'] ?? 0)
        );
        $discountAmount = (float) ($validated['discount_amount'] ?? 0);

        if ($discountAmount >= $subtotal) {
            throw new GlobalDiscountTooHighException();
        }

        $total     = $subtotal - $discountAmount;
        $amountDue = $total - (float) $validated['paid_amount'];

        SaleBelowCostException::assertCovers(
            $total,
            (float) collect($validated['items'])->sum(fn(array $i): float => (float) $i['unit_price'] * (int) $i['quantity']),
            (float) collect($validated['items'])->sum(
                fn(array $i): float => (float) $products->get($i['product_id'])->purchase_price * (int) $i['quantity']
            ),
        );

        if ($validated['client_type'] === 'reseller' && !empty($validated['reseller_id'])) {
            $reseller = Reseller::find($validated['reseller_id']);
            if ($reseller && $amountDue > 0 && !$reseller->canPurchaseOnCredit($amountDue)) {
                throw InsufficientCreditException::forReseller($amountDue, (float) $reseller->available_credit);
            }
        }

        // Un reste dû réparateur doit être voulu : la case « Vente à crédit » le confirme
        // (sinon un montant reçu oublié, 0 par défaut, mettait toute la vente en dette).
        if ($validated['client_type'] === 'reseller' && $amountDue > 0 && empty($validated['is_credit'])) {
            throw new ReceivedAmountBelowTotalException('Montant reçu inférieur au total : cochez « Vente à crédit » pour laisser un reste dû.');
        }

        if (in_array($validated['client_type'], ['customer', 'walk-in'], true) && (float) $validated['paid_amount'] < $total) {
            throw new ReceivedAmountBelowTotalException('Les clients particuliers doivent payer comptant.');
        }
    }

    public function create(array $validated, User $user, CashRegister $cashRegister): Sale
    {
        $paymentMethod  = \App\Models\PaymentMethod::find($validated['payment_method_id']);
        $products       = Product::whereIn('id', array_column($validated['items'], 'product_id'))
            ->get()->keyBy('id');

        $this->validateSaleRequest($validated, $products);

        $subtotal       = (float) collect($validated['items'])->sum(
            fn(array $i): float => ((float) $i['unit_price'] * (int) $i['quantity']) - (float) ($i['discount'] ?? 0)
        );
        $discountAmount = (float) ($validated['discount_amount'] ?? 0);
        $total          = $subtotal - $discountAmount;
        $amountPaid     = (float) $validated['paid_amount'];
        $amountDue      = max(0.0, $total - $amountPaid);
        $actualPaid     = min($amountPaid, $total);
        $paymentStatus  = ($amountDue > 0 && $validated['client_type'] === 'reseller') ? 'credit' : 'paid';

        return DB::transaction(function () use (
            $validated, $user, $cashRegister, $paymentMethod,
            $products, $subtotal, $discountAmount, $total,
            $amountPaid, $amountDue, $actualPaid, $paymentStatus
        ): Sale {
            // Verrou + revérification du crédit : deux ventes à crédit simultanées
            // ont chacune passé validateSaleRequest() ; la seconde attend ici la
            // première et voit sa dette, donc le plafond ne peut pas être dépassé.
            $reseller = null;
            if ($validated['client_type'] === 'reseller' && !empty($validated['reseller_id'])) {
                $reseller = Reseller::whereKey($validated['reseller_id'])->lockForUpdate()->first();
                if ($reseller && $amountDue > 0 && !$reseller->canPurchaseOnCredit($amountDue)) {
                    throw InsufficientCreditException::forReseller($amountDue, (float) $reseller->available_credit);
                }
            }

            $sale = Sale::create([
                'shop_id'         => $user->shop_id,
                'user_id'         => $user->id,
                'customer_id'     => $validated['customer_id'] ?? null,
                'reseller_id'     => $validated['reseller_id'] ?? null,
                'client_type'     => $validated['client_type'] === 'walk-in' ? 'customer' : $validated['client_type'],
                'subtotal'        => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount'      => 0,
                'total_amount'    => $total,
                'amount_paid'     => $actualPaid,
                'amount_given'    => $amountPaid,
                'amount_due'      => $amountDue,
                'payment_status'  => $paymentStatus,
                'payment_method'  => $paymentMethod?->type ?? 'cash',
                'notes'           => $validated['notes'] ?? null,
                'completed_at'    => now(),
            ]);

            foreach ($validated['items'] as $item) {
                $product = $products->get($item['product_id']);

                SaleItem::create([
                    'sale_id'     => $sale->id,
                    'product_id'  => $product->id,
                    'quantity'    => (int) $item['quantity'],
                    'unit_price'  => (float) $item['unit_price'],
                    'discount'    => (float) ($item['discount'] ?? 0),
                    'total_price' => ((float) $item['unit_price'] * (int) $item['quantity']) - (float) ($item['discount'] ?? 0),
                ]);

                StockMovement::recordExit(
                    $product,
                    $user,
                    (int) $item['quantity'],
                    $sale,
                    "Vente #{$sale->invoice_number}"
                );
            }

            if ($reseller) {
                if ($amountDue > 0) {
                    $reseller->addDebt($amountDue);
                }
                $reseller->addPurchase($total);
            }

            if ($actualPaid > 0) {
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_INCOME,
                    CashTransaction::CATEGORY_SALE,
                    $actualPaid,
                    $paymentMethod?->type ?? 'cash',
                    $sale,
                    "Vente #{$sale->invoice_number}"
                );
            }

            ActivityLog::log('sale', $sale, null, $sale->toArray(), "Vente #{$sale->invoice_number}");

            return $sale;
        });
    }

    public function cancel(Sale $sale, string $reason, User $user): void
    {
        if ($sale->payment_status === 'cancelled') {
            throw new SaleAlreadyCancelledException();
        }

        DB::transaction(function () use ($sale, $reason, $user): void {
            // Verrou + relecture : deux clics simultanés ne remettent pas le stock deux fois.
            Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->first();
            $sale->refresh();
            if ($sale->payment_status === 'cancelled') {
                throw new SaleAlreadyCancelledException();
            }

            $this->assertNoLaterOperations($sale);

            $originalStatus = $sale->payment_status;
            $amountPaid     = (float) $sale->amount_paid;
            $amountDue      = (float) $sale->amount_due;

            foreach ($sale->items as $item) {
                if ($item->product) {
                    $stockBefore = (int) $item->product->quantity_in_stock;
                    StockMovement::create([
                        'shop_id'         => $sale->shop_id,
                        'product_id'      => $item->product_id,
                        'user_id'         => $user->id,
                        'type'            => StockMovement::TYPE_SALE_CANCEL,
                        'quantity'        => $item->quantity,
                        'quantity_before' => $stockBefore,
                        'quantity_after'  => $stockBefore + $item->quantity,
                        'unit_cost'       => $item->product->purchase_price,
                        'reason'          => 'sale_cancelled',
                        'reference_type'  => Sale::class,
                        'reference_id'    => $sale->id,
                        'notes'           => "Annulation vente #{$sale->invoice_number}",
                    ]);
                    $item->product->increment('quantity_in_stock', $item->quantity);
                }
            }

            $sale->update([
                'payment_status' => 'cancelled',
                'amount_paid'    => 0,
                'amount_due'     => 0,
                'notes'          => ($sale->notes ? $sale->notes . "\n" : '')
                    . "Annulée le " . now()->format('d/m/Y H:i')
                    . " par {$user->name} — Motif : {$reason}",
            ]);

            if (
                $sale->client_type === 'reseller'
                && $sale->reseller_id
                && in_array($originalStatus, ['credit', 'paid'], true)
            ) {
                $reseller = Reseller::find($sale->reseller_id);
                if ($reseller) {
                    if ($amountDue > 0) {
                        $reseller->removeDebt($amountDue);
                    }
                    $reseller->removePurchase((float) $sale->total_amount);
                }
            }

            if ($amountPaid > 0) {
                $cashRegister = CashRegister::getOpenRegisterForUser($user->id);
                if (!$cashRegister) {
                    throw new CashRegisterClosedException('Aucune caisse ouverte. Impossible d\'annuler une vente encaissée sans caisse active.');
                }
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_EXPENSE,
                    CashTransaction::CATEGORY_ADJUSTMENT,
                    $amountPaid,
                    $sale->payment_method ?? 'cash',
                    $sale,
                    "Annulation vente #{$sale->invoice_number}"
                );
            }

            ActivityLog::log(
                'cancel', $sale, null,
                ['status' => 'cancelled', 'reason' => $reason],
                "Annulation vente #{$sale->invoice_number}"
            );
        });
    }

    /**
     * L'annulation remet tout le stock et rend tout amount_paid. Elle n'est donc juste
     * que si la vente n'a eu ni retour (déjà remis en stock / remboursé), ni règlement
     * après coup : un règlement de créance, un retour de produits ou un bonus fidélité
     * gonflent amount_paid sans que cet argent soit entré en caisse POUR cette vente.
     *
     * @throws SaleHasLaterOperationsException
     */
    private function assertNoLaterOperations(Sale $sale): void
    {
        $this->assertNoReturns($sale, 'l\'annuler');

        // Argent réellement encaissé pour CETTE vente (encaissement à la vente, moins
        // un éventuel trop-perçu rendu lors d'une correction).
        $cashForSale = (float) CashTransaction::where('transactionable_type', Sale::class)
            ->where('transactionable_id', $sale->id)
            ->get()
            ->sum(fn(CashTransaction $t) => $t->type === CashTransaction::TYPE_INCOME ? (float) $t->amount : -(float) $t->amount);

        if ((float) $sale->amount_paid > $cashForSale + 0.01) {
            throw SaleHasLaterOperationsException::paidAfterwards();
        }
    }

    /**
     * Retour déjà fait (SAV ou retour revendeur) : les articles sont revenus en stock
     * et le client a été remboursé. Annuler ou corriger la vente le referait une seconde fois.
     *
     * @throws SaleHasLaterOperationsException
     */
    private function assertNoReturns(Sale $sale, string $action): void
    {
        $itemIds = $sale->items()->pluck('id');

        $hasReturns = (float) ($sale->refund_amount ?? 0) > 0
            || \App\Models\SavTicket::withoutGlobalScopes()->where('sale_id', $sale->id)->where('stock_returned', true)->exists()
            || \App\Models\ProductReturn::withoutGlobalScopes()
                ->where(fn($q) => $q->where('sale_id', $sale->id)->orWhereIn('sale_item_id', $itemIds))
                ->exists();
        if ($hasReturns) {
            throw SaleHasLaterOperationsException::returns($action);
        }
    }

    public function update(Sale $sale, array $items, float $discountAmount, ?string $notes, User $user): Sale
    {
        if ($sale->payment_status === 'cancelled') {
            throw new SaleCannotBeModifiedException();
        }

        return DB::transaction(function () use ($sale, $items, $discountAmount, $notes, $user): Sale {
            // Verrou + relecture : une annulation ou une autre correction en même temps
            // ne doit pas être écrasée.
            Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->first();
            $sale->refresh();
            if ($sale->payment_status === 'cancelled') {
                throw new SaleCannotBeModifiedException();
            }
            $this->assertNoReturns($sale, 'la modifier');

            $oldTotal = (float) $sale->total_amount;
            $sale->load(['items.product']);

            // Prix d'origine par produit : une ligne gardée telle quelle conserve
            // son prix même si le tarif a changé depuis la vente.
            $originalLines = $sale->items->keyBy('product_id');

            // Restaurer le stock des anciens articles
            foreach ($sale->items as $oldItem) {
                if ($oldItem->product) {
                    $stockBefore = (int) $oldItem->product->quantity_in_stock;
                    $oldItem->product->increment('quantity_in_stock', $oldItem->quantity);
                    StockMovement::create([
                        'shop_id'         => $sale->shop_id,
                        'product_id'      => $oldItem->product_id,
                        'user_id'         => $user->id,
                        'type'            => StockMovement::TYPE_SALE_CANCEL,
                        'quantity'        => $oldItem->quantity,
                        'quantity_before' => $stockBefore,
                        'quantity_after'  => $stockBefore + $oldItem->quantity,
                        'unit_cost'      => $oldItem->product->purchase_price,
                        'reason'         => 'sale_edited',
                        'reference_type' => Sale::class,
                        'reference_id'   => $sale->id,
                        'notes'          => "Correction vente #{$sale->invoice_number} — ancienne ligne",
                    ]);
                }
            }

            $sale->items()->delete();

            // Créer les nouveaux articles
            $subtotal = 0.0;
            $gross    = 0.0;
            $cost     = 0.0;
            foreach ($items as $itemData) {
                $product   = Product::findOrFail($itemData['product_id']);
                $qty       = (int) $itemData['quantity'];
                $unitPrice = (float) $itemData['unit_price'];
                $discount  = (float) ($itemData['discount'] ?? 0);
                $lineTotal = ($unitPrice * $qty) - $discount;

                if ($product->quantity_in_stock < $qty) {
                    throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
                }

                // Même grille tarifaire qu'à la création.
                $original  = $originalLines->get($product->id);
                $keptAsIs  = $original
                    && (int) $original->quantity === $qty
                    && abs((float) $original->unit_price - $unitPrice) <= 0.01;
                if (!$keptAsIs) {
                    $correctPrice = $this->calculateCorrectPrice($product, $qty, $sale->client_type);
                    if (abs($unitPrice - $correctPrice) > 0.01) {
                        throw PriceTamperedException::forProduct($product->name, $correctPrice);
                    }
                }

                if ($discount > $unitPrice * $qty) {
                    throw LineDiscountExceedsAmountException::forProduct($product->name, $unitPrice * $qty);
                }

                SaleItem::create([
                    'sale_id'     => $sale->id,
                    'product_id'  => $product->id,
                    'quantity'    => $qty,
                    'unit_price'  => $unitPrice,
                    'discount'    => $discount,
                    'total_price' => $lineTotal,
                ]);

                StockMovement::recordExit($product, $user, $qty, $sale, "Vente #{$sale->invoice_number} (corrigée)");

                $subtotal += $lineTotal;
                $gross    += $unitPrice * $qty;
                $cost     += (float) $product->purchase_price * $qty;
            }

            // Mêmes règles qu'à la création : une remise ne peut pas annuler le total
            // (sinon total négatif → « remboursement » supérieur au montant encaissé).
            if ($discountAmount >= $subtotal) {
                throw new GlobalDiscountTooHighException();
            }

            $newTotal   = $subtotal - $discountAmount;
            $amountPaid = (float) $sale->amount_paid;

            SaleBelowCostException::assertCovers($newTotal, $gross, $cost);

            // Un particulier a payé comptant : augmenter le total laisserait un reste
            // dû jamais encaissé sur une vente marquée « payée ».
            if (
                $sale->client_type !== 'reseller'
                && $sale->payment_status === 'paid'
                && $newTotal > $amountPaid + 0.01
            ) {
                throw new ReceivedAmountBelowTotalException(
                    'Le nouveau total dépasse le montant encaissé. Créez une nouvelle vente pour le complément.'
                );
            }

            // Trop-perçu : si le nouveau total est inférieur au montant déjà
            // encaissé, l'excédent sort de la caisse (sinon il disparaît des livres).
            $overpaid = max(0.0, $amountPaid - $newTotal);
            if ($overpaid > 0) {
                $cashRegister = CashRegister::getOpenRegisterForUser($user->id);
                if (!$cashRegister) {
                    throw new CashRegisterClosedException(
                        'Aucune caisse ouverte. Impossible de modifier la vente : le nouveau total est inférieur au montant encaissé et nécessite un remboursement.'
                    );
                }
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_EXPENSE,
                    CashTransaction::CATEGORY_ADJUSTMENT,
                    $overpaid,
                    $sale->payment_method ?? 'cash',
                    $sale,
                    "Remboursement trop-perçu — correction vente #{$sale->invoice_number}"
                );
                $amountPaid = $newTotal;
            }

            $newAmountDue = max(0.0, $newTotal - $amountPaid);

            $editNote = sprintf(
                "\n[Modifié le %s par %s — Total : %s → %s FCFA]",
                now()->format('d/m/Y H:i'),
                $user->name,
                number_format($oldTotal, 0, ',', ' '),
                number_format($newTotal, 0, ',', ' ')
            );

            $oldAmountPaid = (float) $sale->amount_paid;

            $paymentStatus = $sale->payment_status;
            if ($newAmountDue <= 0 && $paymentStatus === 'credit') {
                $paymentStatus = 'paid';
            } elseif ($newAmountDue > 0 && $paymentStatus === 'paid' && $sale->client_type === 'reseller') {
                $paymentStatus = 'credit';
            }

            $sale->update([
                'subtotal'        => $subtotal,
                'discount_amount' => $discountAmount,
                'total_amount'    => $newTotal,
                'amount_paid'     => $amountPaid,
                'amount_due'      => $newAmountDue,
                'payment_status'  => $paymentStatus,
                'notes'           => ($notes ?? $sale->notes) . $editNote,
            ]);

            // Recalculer la dette et le cumul d'achats du revendeur
            if ($sale->client_type === 'reseller' && $sale->reseller_id) {
                $oldDebtPart = max(0.0, $oldTotal - $oldAmountPaid);
                $newDebtPart = $newAmountDue;
                $delta       = $newDebtPart - $oldDebtPart;

                $reseller = Reseller::whereKey($sale->reseller_id)->lockForUpdate()->first();
                if ($reseller) {
                    if ($delta > 0 && !$reseller->canPurchaseOnCredit($delta)) {
                        throw InsufficientCreditException::forReseller($delta, (float) $reseller->available_credit);
                    }

                    if ($delta > 0) {
                        $reseller->addDebt($delta);
                    } elseif ($delta < 0) {
                        $reseller->removeDebt(abs($delta));
                    }

                    // Le total annuel / points de fidélité doivent suivre le nouveau total
                    $totalDelta = $newTotal - $oldTotal;
                    if ($totalDelta > 0) {
                        $reseller->addPurchase($totalDelta);
                    } elseif ($totalDelta < 0) {
                        $reseller->removePurchase(abs($totalDelta));
                    }
                }
            }

            ActivityLog::log(
                'update', $sale, null,
                ['old_total' => $oldTotal, 'new_total' => $newTotal],
                "Modification vente #{$sale->invoice_number}"
            );

            return $sale->fresh();
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InsufficientCreditException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\Sale\EmptyPendingSaleException;
use App\Exceptions\Sale\LineDiscountExceedsAmountException;
use App\Exceptions\Sale\PendingSaleNotEditableException;
use App\Exceptions\Sale\MissingResellerPriceException;
use App\Exceptions\Sale\ReceivedAmountBelowTotalException;
use App\Exceptions\Sale\SaleBelowCostException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\PaymentMethod;
use App\Models\PendingSale;
use App\Models\PendingSaleItem;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class PendingSaleService
{
    public function __construct(
        private readonly SaleService $sales,
    ) {}

    /**
     * Add (or merge) an item into the reseller's pending sale for today.
     *
     * @param array{reseller_id:int,product_id:int,quantity:int,unit_price:float,discount?:float} $validated
     * @throws \DomainException when merged quantity exceeds available stock
     */
    public function addItem(array $validated, User $user): PendingSaleItem
    {
        $product = Product::findOrFail($validated['product_id']);
        if ((float) $product->reseller_price <= 0) {
            throw MissingResellerPriceException::forProduct($product->name);
        }

        return DB::transaction(function () use ($validated, $user, $product): PendingSaleItem {
            $pendingSale = PendingSale::getOrCreateForResellerToday(
                (int) $validated['reseller_id'],
                $user->id,
                $user->shop_id
            );

            $existingItem = $pendingSale->items()->where('product_id', $validated['product_id'])->first();

            if ($existingItem) {
                $newQuantity = $existingItem->quantity + (int) $validated['quantity'];

                if (!$product->hasStock($newQuantity)) {
                    throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
                }

                // Prix de la grille pour la quantité CUMULÉE (2 + 2 = 4 → demi-gros).
                $unitPrice = $this->gridPrice($product, $newQuantity);
                $lineTotal = $unitPrice * $newQuantity;
                // La remise cumulée ne peut pas rendre la ligne négative
                $discount  = min($lineTotal, (float) ($validated['discount'] ?? 0) + (float) $existingItem->discount);

                $existingItem->update([
                    'quantity'    => $newQuantity,
                    'unit_price'  => $unitPrice,
                    'discount'    => $discount,
                    'total_price' => $lineTotal - $discount,
                ]);

                return $existingItem->fresh();
            }

            // Le stock n'était vérifié que pour la fusion avec une ligne existante :
            // une toute nouvelle ligne n'était jamais contrôlée.
            if (!$product->hasStock((int) $validated['quantity'])) {
                throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
            }

            $unitPrice = $this->gridPrice($product, (int) $validated['quantity']);
            $lineTotal = $unitPrice * (int) $validated['quantity'];
            $discount  = (float) ($validated['discount'] ?? 0);
            if ($discount > $lineTotal) {
                throw LineDiscountExceedsAmountException::forProduct($product->name, $lineTotal);
            }

            return PendingSaleItem::create([
                'pending_sale_id' => $pendingSale->id,
                'product_id'      => $validated['product_id'],
                'quantity'        => (int) $validated['quantity'],
                'unit_price'      => $unitPrice,
                'discount'        => $discount,
                'total_price'     => $lineTotal - $discount,
            ]);
        });
    }

    /**
     * Prix revendeur imposé par la grille (réparateur / demi-gros / gros selon la
     * quantité), comme en vente directe : le prix envoyé par l'écran est ignoré.
     * Avant, tout prix ≥ prix de gros passait, même pour une seule pièce.
     */
    private function gridPrice(Product $product, int $quantity): float
    {
        return $this->sales->calculateCorrectPrice($product, $quantity, 'reseller');
    }

    /**
     * @throws InsufficientStockException|LineDiscountExceedsAmountException
     */
    public function updateItem(PendingSaleItem $item, array $validated): PendingSaleItem
    {
        $this->assertItemEditable($item);
        $product = $item->product;

        if (!$product->hasStock((int) $validated['quantity'])) {
            throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
        }

        // La quantité change : le palier de prix aussi.
        $unitPrice = $this->gridPrice($product, (int) $validated['quantity']);
        $discount  = (float) ($validated['discount'] ?? $item->discount);
        $lineTotal = $unitPrice * (int) $validated['quantity'];
        if ($discount > $lineTotal) {
            throw LineDiscountExceedsAmountException::forProduct($product->name, $lineTotal);
        }

        $item->update([
            'quantity'    => $validated['quantity'],
            'unit_price'  => $unitPrice,
            'discount'    => $discount,
            'total_price' => $lineTotal - $discount,
        ]);

        return $item->fresh();
    }

    /**
     * @throws PendingSaleNotEditableException
     */
    public function removeItem(PendingSaleItem $item): void
    {
        $this->assertItemEditable($item);
        $item->delete();
    }

    /**
     * Une vente en attente validée ou annulée est figée : ses lignes doivent rester
     * celles de la vente réellement créée (historique fidèle).
     *
     * @throws PendingSaleNotEditableException
     */
    private function assertItemEditable(PendingSaleItem $item): void
    {
        if (!$item->pendingSale?->isPending()) {
            throw new PendingSaleNotEditableException();
        }
    }

    /**
     * @throws PendingSaleNotEditableException|EmptyPendingSaleException
     */
    public function assertCanValidate(PendingSale $pendingSale): void
    {
        if (!$pendingSale->isPending()) {
            throw new PendingSaleNotEditableException();
        }

        if ($pendingSale->items->isEmpty()) {
            throw new EmptyPendingSaleException();
        }
    }

    /**
     * @throws PendingSaleNotEditableException
     */
    public function assertCanCancel(PendingSale $pendingSale): void
    {
        if (!$pendingSale->isPending()) {
            throw new PendingSaleNotEditableException();
        }
    }

    /**
     * Convert a pending sale into a real Sale with stock exits and cash transaction.
     *
     * @throws \DomainException on insufficient stock or credit
     */
    public function validate(
        PendingSale $pendingSale,
        PaymentMethod $paymentMethod,
        float $amountGiven,
        ?string $notes,
        CashRegister $cashRegister,
        User $user,
        float $globalDiscount = 0.0,
        bool $isCredit = false,
    ): Sale {
        $this->assertCanValidate($pendingSale);

        return DB::transaction(function () use ($pendingSale, $paymentMethod, $amountGiven, $notes, $cashRegister, $user, $globalDiscount, $isCredit): Sale {
            // Verrou + relecture : un double envoi ne crée pas deux ventes.
            PendingSale::withoutGlobalScopes()->whereKey($pendingSale->id)->lockForUpdate()->first();
            $pendingSale->refresh();
            $this->assertCanValidate($pendingSale);

            // Verrou sur le revendeur : le contrôle de crédit plus bas voit la dette
            // des ventes validées au même moment.
            $reseller = $pendingSale->reseller_id
                ? Reseller::whereKey($pendingSale->reseller_id)->lockForUpdate()->first()
                : null;

            foreach ($pendingSale->items as $item) {
                if (!$item->product->hasStock($item->quantity)) {
                    throw InsufficientStockException::forProduct($item->product->name, $item->product->quantity_in_stock);
                }
            }

            // Même sémantique que SaleService::create() : subtotal net des remises
            // ligne, discount_amount = remise globale uniquement. Sinon les rapports
            // (sum(discount_amount) + sum(items.discount)) doublent les remises ligne.
            $netSubtotal = (float) $pendingSale->items->sum('total_price');
            $totalAmount = max(0.0, $netSubtotal - $globalDiscount);

            SaleBelowCostException::assertCovers(
                $totalAmount,
                (float) $pendingSale->items->sum(fn($item): float => (float) $item->unit_price * (int) $item->quantity),
                (float) $pendingSale->items->sum(fn($item): float => (float) $item->product->purchase_price * (int) $item->quantity),
            );

            $amountPaid    = min($amountGiven, $totalAmount);
            $amountDue     = max(0.0, $totalAmount - $amountGiven);

            if ($reseller === null && $amountDue > 0) {
                throw new ReceivedAmountBelowTotalException();
            }

            // Même règle que « Nouvelle vente » : un reste dû n'est laissé que si
            // la caissière a coché « Vente à crédit ».
            if ($amountDue > 0 && !$isCredit) {
                throw new ReceivedAmountBelowTotalException('Montant reçu inférieur au total : cochez « Vente à crédit » pour laisser un reste dû.');
            }

            $isCredit      = $amountDue > 0;
            $paymentStatus = $isCredit ? 'credit' : 'paid';

            if ($isCredit && !$reseller->canPurchaseOnCredit($amountDue)) {
                throw InsufficientCreditException::forReseller($amountDue, (float) $reseller->available_credit);
            }

            $sale = Sale::create([
                'user_id'         => $user->id,
                'reseller_id'     => $reseller?->id,
                'client_type'     => 'reseller',
                'subtotal'        => $netSubtotal,
                'discount_amount' => $globalDiscount,
                'tax_amount'      => 0,
                'total_amount'    => $totalAmount,
                'amount_paid'     => $amountPaid,
                'amount_given'    => $amountGiven,
                'amount_due'      => $amountDue,
                'payment_status'  => $paymentStatus,
                'payment_method'  => $paymentMethod->type ?? 'cash',
                'notes'           => $notes ?? $pendingSale->notes,
                'completed_at'    => now(),
            ]);

            foreach ($pendingSale->items as $item) {
                SaleItem::create([
                    'sale_id'     => $sale->id,
                    'product_id'  => $item->product_id,
                    'quantity'    => $item->quantity,
                    'unit_price'  => $item->unit_price,
                    'discount'    => $item->discount,
                    'total_price' => $item->total_price,
                ]);

                StockMovement::recordExit(
                    $item->product,
                    $user,
                    $item->quantity,
                    $sale,
                    "Vente #{$sale->invoice_number}"
                );
            }

            if ($isCredit && $amountDue > 0) {
                $reseller->addDebt($amountDue);
            }

            if ($reseller !== null) {
                $reseller->addPurchase($totalAmount);
            }

            if ($amountPaid > 0) {
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_INCOME,
                    CashTransaction::CATEGORY_SALE,
                    $amountPaid,
                    $paymentMethod->type ?? 'cash',
                    $sale,
                    "Vente #{$sale->invoice_number}"
                );
            }

            $pendingSale->update([
                'status'       => 'validated',
                'validated_at' => now(),
                'validated_by' => $user->id,
                'sale_id'      => $sale->id,
            ]);

            ActivityLog::log('sale', $sale, null, $sale->toArray(), "Vente #{$sale->invoice_number} (depuis vente en attente)");

            return $sale;
        });
    }

    /**
     * @throws PendingSaleNotEditableException
     */
    public function cancel(PendingSale $pendingSale): void
    {
        $this->assertCanCancel($pendingSale);

        // Mise à jour conditionnelle : ne peut pas écraser une validation faite entre-temps.
        $updated = PendingSale::withoutGlobalScopes()
            ->whereKey($pendingSale->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled']);

        if ($updated === 0) {
            throw new PendingSaleNotEditableException();
        }

        $pendingSale->status = 'cancelled';
    }
}

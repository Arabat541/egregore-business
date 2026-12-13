<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CashRegisterClosedException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\Sav\CrossShopReferenceException;
use App\Exceptions\Sav\DuplicateActiveTicketException;
use App\Exceptions\Sav\NoStockReturnToCancelException;
use App\Exceptions\Sav\ReturnOnCreditSaleException;
use App\Exceptions\Sav\ReturnQuantityExceedsPurchasedException;
use App\Exceptions\Sav\StockReturnAlreadyProcessedException;
use App\Exceptions\Sav\WarrantyExpiredException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SavReplacedPart;
use App\Models\SavTicket;
use App\Models\SavTicketComment;
use App\Models\Setting;
use App\Models\StockMovement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class SavService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function createTicket(array $validated, int $userId): SavTicket
    {
        $validated['created_by'] = $userId;
        $validated['status']     = 'open';

        // Auto-fill customer_id depuis la vente ou réparation liée
        if (empty($validated['customer_id'])) {
            if (!empty($validated['sale_id'])) {
                $sale = Sale::find($validated['sale_id']);
                if ($sale) {
                    $validated['customer_id'] = $sale->customer_id;
                }
            } elseif (!empty($validated['repair_id'])) {
                $repair = Repair::find($validated['repair_id']);
                if ($repair) {
                    $validated['customer_id'] = $repair->customer_id;
                }
            }
        }

        // Auto-fill champs garantie réparation
        if ($validated['type'] === 'repair_warranty' && !empty($validated['repair_id'])) {
            $repair = Repair::find($validated['repair_id']);
            if ($repair) {
                $validated['customer_id']    ??= $repair->customer_id;
                $validated['product_name']   ??= "{$repair->device_brand} {$repair->device_model}";
                $validated['product_serial'] ??= $repair->device_imei;
                $validated['purchase_date']  ??= $repair->delivered_at?->format('Y-m-d');
            }
        }

        // Numéro + création dans la même transaction : le verrou de
        // generateTicketNumber() tient jusqu'à l'insertion.
        $ticket = DB::transaction(function () use ($validated): SavTicket {
            $validated['ticket_number'] = SavTicket::generateTicketNumber();

            return SavTicket::create($validated);
        });

        ActivityLog::log('create', $ticket, null, $ticket->toArray(), "Création ticket SAV: {$ticket->ticket_number}");

        if ($validated['priority'] === 'urgent') {
            $this->notifications->savUrgent($ticket);
        } else {
            $this->notifications->savCreated($ticket);
        }

        return $ticket;
    }

    /**
     * Vérifie qu'une vente/réparation appartient à la boutique courante, qu'il n'existe
     * pas déjà un ticket SAV actif dessus, et que la garantie n'est pas expirée.
     * Centralise les règles appliquées dans SavController::store() — évite que la
     * validation diverge du calcul de garantie affiché par searchSale()/searchRepair().
     *
     * @throws CrossShopReferenceException|DuplicateActiveTicketException|WarrantyExpiredException
     */
    public function validateTicketCreation(array $validated, int $shopId): void
    {
        $sale = null;
        if (!empty($validated['sale_id'])) {
            $sale = Sale::find($validated['sale_id']);
            if (!$sale || $sale->shop_id !== $shopId) {
                throw CrossShopReferenceException::forSale();
            }
        }

        $repair = null;
        if (!empty($validated['repair_id'])) {
            $repair = Repair::find($validated['repair_id']);
            if (!$repair || $repair->shop_id !== $shopId) {
                throw CrossShopReferenceException::forRepair();
            }
        }

        if ($repair) {
            $existing = SavTicket::where('repair_id', $repair->id)
                ->whereNotIn('status', ['closed', 'rejected'])
                ->first();
            if ($existing) {
                throw DuplicateActiveTicketException::forRepair($existing->ticket_number);
            }
        }

        if ($sale) {
            $existing = SavTicket::where('sale_id', $sale->id)
                ->whereNotIn('status', ['closed', 'rejected'])
                ->first();
            if ($existing) {
                throw DuplicateActiveTicketException::forSale($existing->ticket_number);
            }
        }

        $warrantyTypes = ['return', 'exchange', 'warranty', 'repair_warranty', 'refund'];
        if (!in_array($validated['type'], $warrantyTypes, true)) {
            return;
        }

        if ($sale) {
            $warranty = $this->calculateSaleWarranty($sale);
            if (!$warranty['valid']) {
                throw WarrantyExpiredException::forSale($warranty['expiry'], $warranty['warranty_days']);
            }
        }

        if ($repair && $repair->delivered_at) {
            $warranty = $this->calculateRepairWarranty($repair);
            if (!$warranty['valid']) {
                throw WarrantyExpiredException::forRepair($warranty['expiry'], $warranty['warranty_days']);
            }
        }
    }

    /**
     * @return array{expiry: Carbon, valid: bool, days_remaining: int, warranty_days: int}
     */
    public function calculateSaleWarranty(Sale $sale): array
    {
        $warrantyDays = (int) Setting::get('sale_warranty_days', 7);
        $saleDate     = $sale->completed_at ?? $sale->created_at;
        $expiry       = $saleDate->copy()->addDays($warrantyDays);
        $valid        = now()->lte($expiry);

        return [
            'expiry'         => $expiry,
            'valid'          => $valid,
            'days_remaining' => $valid ? now()->diffInDays($expiry, false) : 0,
            'warranty_days'  => $warrantyDays,
        ];
    }

    /**
     * @return array{expiry: ?Carbon, valid: bool, days_remaining: int, warranty_days: int}
     */
    public function calculateRepairWarranty(Repair $repair): array
    {
        $warrantyDays = (int) Setting::get('repair_warranty_days', 30);
        $startDate    = $repair->delivered_at ?? $repair->repaired_at ?? $repair->updated_at;

        if (!$startDate) {
            return ['expiry' => null, 'valid' => false, 'days_remaining' => 0, 'warranty_days' => $warrantyDays];
        }

        $expiry = $startDate->copy()->addDays($warrantyDays);
        $valid  = now()->lte($expiry);

        return [
            'expiry'         => $expiry,
            'valid'          => $valid,
            'days_remaining' => $valid ? max(0, now()->diffInDays($expiry, false)) : 0,
            'warranty_days'  => $warrantyDays,
        ];
    }

    public function updateTicketStatus(SavTicket $ticket, array $validated, int $userId): void
    {
        $oldStatus     = $ticket->status;
        $oldStatusName = $ticket->status_name;
        $ticket->status = $validated['status'];

        if (in_array($validated['status'], ['resolved', 'closed'], true)) {
            $ticket->resolution_type  = $validated['resolution_type'] ?? null;
            $ticket->resolution_notes = $validated['resolution_notes'] ?? null;
            // refund_amount n'est fixé que par le retour en stock (argent réellement sorti
            // de la caisse) : le bénéfice et l'annulation du retour s'appuient dessus.

            if ($validated['status'] === 'resolved' && !$ticket->resolved_at) {
                $ticket->resolved_at = now();
            }
            if ($validated['status'] === 'closed') {
                $ticket->closed_at = now();
            }
        }

        $ticket->save();

        SavTicketComment::create([
            'sav_ticket_id' => $ticket->id,
            'user_id'       => $userId,
            'comment'       => "Statut changé de « {$oldStatusName} » à « {$ticket->status_name} »",
            'is_internal'   => true,
        ]);

        ActivityLog::log('update', $ticket, ['status' => $oldStatus], ['status' => $ticket->status], "Changement statut SAV: {$ticket->ticket_number}");
    }

    public function assignTicket(SavTicket $ticket, ?int $assignedTo, int $userId): void
    {
        $ticket->update(['assigned_to' => $assignedTo]);
        $ticket->refresh();

        if ($ticket->assigned_to) {
            SavTicketComment::create([
                'sav_ticket_id' => $ticket->id,
                'user_id'       => $userId,
                'comment'       => 'Ticket assigné à ' . ($ticket->assignedUser?->name ?? 'inconnu'),
                'is_internal'   => true,
            ]);
        }
    }

    /**
     * @return array{total_returned: int, total_refund: float, details: string[]}
     */
    public function processStockReturn(SavTicket $ticket, array $validated, int $userId): array
    {
        if ($ticket->stock_returned) {
            throw new StockReturnAlreadyProcessedException();
        }

        return DB::transaction(function () use ($ticket, $validated, $userId): array {
            // Verrou + relecture : un double envoi ne remet pas le stock ni ne rembourse deux fois.
            $this->lockAndRefresh($ticket);
            if ($ticket->stock_returned) {
                throw new StockReturnAlreadyProcessedException();
            }

            // Facture pas encore soldée : le retour doit baisser la dette, ce que seul
            // le paiement revendeur (retour de produits) fait. Ici, le stock remontait
            // et le revendeur payait quand même l'article rendu.
            if ($ticket->sale && (float) $ticket->sale->amount_due > 0) {
                throw ReturnOnCreditSaleException::create((float) $ticket->sale->amount_due);
            }

            $totalReturned    = 0;
            $totalRefund      = 0.0;
            $returnDetails    = [];

            // Seuls les articles du dossier (facture, pièces posées, produit du ticket)
            // peuvent revenir, et pas plus que ce qui n'est pas déjà revenu.
            $returnable = $this->returnableQuantities($ticket);
            $requested  = [];

            foreach ($validated['products'] as $productData) {
                $product   = Product::findOrFail($productData['product_id']);
                $quantity  = (int) $productData['quantity'];
                $condition = $productData['condition'];

                $requested[$product->id] = ($requested[$product->id] ?? 0) + $quantity;
                $max = $returnable[$product->id] ?? 0;
                if ($requested[$product->id] > $max) {
                    throw ReturnQuantityExceedsPurchasedException::create($requested[$product->id], $max, $product->name);
                }

                $refund = $this->calculateRefundAmount($ticket, $product, $quantity);

                if (in_array($condition, ['new', 'good'], true)) {
                    $before = $product->quantity_in_stock;

                    StockMovement::create([
                        'shop_id'         => $ticket->shop_id,
                        'product_id'      => $product->id,
                        'user_id'         => $userId,
                        'type'            => StockMovement::TYPE_RETURN,
                        'quantity'        => $quantity,
                        'quantity_before' => $before,
                        'quantity_after'  => $before + $quantity,
                        'moveable_type'   => SavTicket::class,
                        'moveable_id'     => $ticket->id,
                        'reason'          => "Retour SAV #{$ticket->ticket_number} - État: {$condition}",
                    ]);

                    $product->increment('quantity_in_stock', $quantity);
                    $totalReturned += $quantity;
                    $totalRefund   += $refund;
                    $returnDetails[] = "{$product->name} x{$quantity} ({$condition}) - "
                        . number_format($refund, 0, ',', ' ') . " F";
                } else {
                    if ($validated['refund_damaged'] ?? false) {
                        $totalRefund   += $refund;
                        $returnDetails[] = "{$product->name} x{$quantity} ({$condition}) - Remboursé: "
                            . number_format($refund, 0, ',', ' ') . " F - NON remis en stock";
                    } else {
                        $returnDetails[] = "{$product->name} x{$quantity} ({$condition}) - NON remis en stock, NON remboursé";
                    }
                }
            }

            // Plafonner le remboursement caisse à ce qui a été encaissé et pas encore
            // rendu (les factures non soldées sont refusées plus haut).
            $cashRefund = min($totalRefund, $this->refundableAmount($ticket));

            if ($cashRefund > 0) {
                // Sans caisse ouverte, le remboursement était noté sur le ticket et la
                // vente, mais aucune sortie d'argent n'apparaissait : caisse fausse.
                $cashRegister = CashRegister::getOpenRegisterForUser($userId);
                if (!$cashRegister) {
                    throw new CashRegisterClosedException('Ouvrez votre caisse : le remboursement du client doit en sortir.');
                }
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_EXPENSE,
                    CashTransaction::CATEGORY_SAV_REFUND,
                    $cashRefund,
                    $validated['refund_method'] ?? 'cash',
                    $ticket,
                    "Remboursement SAV #{$ticket->ticket_number} - {$totalReturned} article(s)"
                );

                if ($ticket->sale) {
                    $ticket->sale->update([
                        'refund_amount' => ($ticket->sale->refund_amount ?? 0) + $cashRefund,
                        'notes' => ($ticket->sale->notes ? $ticket->sale->notes . "\n" : '')
                            . "[" . now()->format('d/m/Y H:i') . "] Remboursement SAV: "
                            . number_format($cashRefund, 0, ',', ' ') . " F",
                    ]);
                }
            } elseif ($totalRefund > 0 && $ticket->sale) {
                // Montant payé déjà entièrement rendu par un retour précédent : stock seul
                $ticket->sale->update([
                    'notes' => ($ticket->sale->notes ? $ticket->sale->notes . "\n" : '')
                        . "[" . now()->format('d/m/Y H:i') . "] Retour SAV (montant payé déjà rendu — aucun remboursement espèces).",
                ]);
            }

            // Le retour règle le dossier : le ticket ne reste pas « ouvert » une fois traité.
            $resolve = in_array($ticket->status, ['open', 'in_progress', 'waiting_customer', 'waiting_parts'], true);

            $ticket->update([
                'stock_returned'    => true,
                'stock_returned_at' => now(),
                'stock_returned_by' => $userId,
                'quantity_returned' => $totalReturned,
                'refund_amount'     => $cashRefund,
                'return_notes'      => $validated['return_notes'] ?? implode(', ', $returnDetails),
            ] + ($resolve ? [
                'status'           => 'resolved',
                'resolution_type'  => $cashRefund > 0 ? 'refunded' : 'other',
                'resolution_notes' => $ticket->resolution_notes ?: ($cashRefund > 0
                    ? 'Retour en stock et remboursement de ' . number_format($cashRefund, 0, ',', ' ') . ' F.'
                    : 'Retour en stock sans remboursement.'),
                'resolved_at'      => $ticket->resolved_at ?? now(),
            ] : []));

            $commentText = "🔄 Retour en stock effectué:\n" . implode("\n", $returnDetails);
            if ($cashRefund > 0) {
                $commentText .= "\n\n💰 Montant remboursé: " . number_format($cashRefund, 0, ',', ' ') . " F";
            } elseif ($totalRefund > 0) {
                $commentText .= "\n\n⚠️ Montant payé déjà rendu — aucun remboursement espèces.";
            }

            SavTicketComment::create([
                'sav_ticket_id' => $ticket->id,
                'user_id'       => $userId,
                'comment'       => $commentText,
                'is_internal'   => true,
            ]);

            ActivityLog::log('stock_return', $ticket, null, [
                'products'       => $returnDetails,
                'total_returned' => $totalReturned,
                'refund_amount'  => $totalRefund,
            ], "Retour en stock SAV #{$ticket->ticket_number}");

            return [
                'total_returned' => $totalReturned,
                'total_refund'   => $totalRefund,
                'cash_refund'    => $cashRefund,
                'details'        => $returnDetails,
            ];
        });
    }

    public function cancelStockReturn(SavTicket $ticket, int $userId): void
    {
        if (!$ticket->stock_returned) {
            throw new NoStockReturnToCancelException();
        }

        DB::transaction(function () use ($ticket, $userId): void {
            $this->lockAndRefresh($ticket);
            if (!$ticket->stock_returned) {
                throw new NoStockReturnToCancelException();
            }

            // Ce que ce ticket a réellement remis en stock, en net : ses retours moins
            // les annulations déjà faites (sinon un retour annulé puis refait serait
            // retiré deux fois du stock).
            $netReturned = StockMovement::withoutGlobalScopes()
                ->where('moveable_type', SavTicket::class)
                ->where('moveable_id', $ticket->id)
                ->selectRaw('product_id, SUM(quantity) as qty')
                ->groupBy('product_id')
                ->pluck('qty', 'product_id');

            foreach ($netReturned as $productId => $qty) {
                $qty     = (int) $qty;
                $product = Product::withoutGlobalScopes()->find($productId);
                if ($qty <= 0 || !$product) {
                    continue;
                }

                // Sortie atomique : refusée si l'article a été revendu depuis le retour,
                // au lieu de rendre le stock négatif.
                $product->decrementStock($qty);

                StockMovement::create([
                    'shop_id'         => $ticket->shop_id,
                    'product_id'      => $product->id,
                    'user_id'         => $userId,
                    'type'            => StockMovement::TYPE_EXIT,
                    'quantity'        => -$qty,
                    'quantity_before' => (int) $product->quantity_in_stock + $qty,
                    'quantity_after'  => (int) $product->quantity_in_stock,
                    'moveable_type'   => SavTicket::class,
                    'moveable_id'     => $ticket->id,
                    'reason'          => "Annulation retour SAV #{$ticket->ticket_number}",
                ]);
            }

            $refundAmount = (float) ($ticket->refund_amount ?? 0);

            if ($refundAmount > 0) {
                $refundTransaction = CashTransaction::where('transactionable_type', SavTicket::class)
                    ->where('transactionable_id', $ticket->id)
                    ->where('category', CashTransaction::CATEGORY_SAV_REFUND)
                    ->latest('id')
                    ->first();

                if ($refundTransaction?->cashRegister?->status === 'open') {
                    // Même journée, caisse pas encore comptée : on retire simplement la sortie.
                    $refundTransaction->delete();
                } elseif ($refundTransaction) {
                    // Caisse clôturée : on n'y touche plus. Le client rend l'argent dans
                    // la caisse ouverte de la personne qui annule.
                    $register = CashRegister::getOpenRegisterForUser($userId);
                    if (!$register) {
                        throw new CashRegisterClosedException('Ouvrez votre caisse : le remboursement rendu par le client doit y rentrer.');
                    }
                    $register->addTransaction(
                        CashTransaction::TYPE_INCOME,
                        CashTransaction::CATEGORY_ADJUSTMENT,
                        $refundAmount,
                        $refundTransaction->payment_method ?? 'cash',
                        $ticket,
                        "Annulation remboursement SAV #{$ticket->ticket_number}"
                    );
                }

                if ($ticket->sale) {
                    $ticket->sale->update([
                        'refund_amount' => max(0, ($ticket->sale->refund_amount ?? 0) - $refundAmount),
                        'notes' => ($ticket->sale->notes ? $ticket->sale->notes . "\n" : '')
                            . "[" . now()->format('d/m/Y H:i') . "] Annulation remboursement SAV: "
                            . number_format($refundAmount, 0, ',', ' ') . " F",
                    ]);
                }
            }

            $ticket->update([
                'stock_returned'    => false,
                'stock_returned_at' => null,
                'stock_returned_by' => null,
                'quantity_returned' => 0,
                'refund_amount'     => 0,
                'return_notes'      => null,
            ] + ($ticket->status === 'resolved' ? [
                // Le retour est défait : le dossier redevient à traiter.
                'status'           => 'open',
                'resolution_type'  => null,
                'resolution_notes' => null,
                'resolved_at'      => null,
            ] : []));

            $commentText = "❌ Retour en stock annulé";
            if ($refundAmount > 0) {
                $commentText .= "\n💰 Remboursement annulé: " . number_format($refundAmount, 0, ',', ' ') . " F";
            }

            SavTicketComment::create([
                'sav_ticket_id' => $ticket->id,
                'user_id'       => $userId,
                'comment'       => $commentText,
                'is_internal'   => true,
            ]);

            ActivityLog::log(
                'stock_return_cancelled',
                $ticket,
                null,
                ['refund_cancelled' => $refundAmount],
                "Annulation retour stock SAV #{$ticket->ticket_number}"
                    . ($refundAmount > 0 ? " - Remboursement annulé: " . number_format($refundAmount, 0, ',', ' ') . " F" : "")
            );
        });
    }

    public function processReplacePart(SavTicket $ticket, array $validated, int $userId): SavReplacedPart
    {
        return DB::transaction(function () use ($ticket, $validated, $userId): SavReplacedPart {
            $originalPart       = $ticket->repair->parts()->findOrFail($validated['original_repair_part_id']);
            $replacementProduct = Product::findOrFail($validated['replacement_product_id']);
            $quantity           = (int) $validated['quantity'];

            if ($replacementProduct->quantity_in_stock < $quantity) {
                throw InsufficientStockException::forProduct('la pièce de remplacement');
            }

            $defectivePartCost = (float) $originalPart->unit_cost * $quantity;

            $replacedPart = SavReplacedPart::create([
                'sav_ticket_id'           => $ticket->id,
                'repair_id'               => $ticket->repair_id,
                'original_repair_part_id' => $originalPart->id,
                'defective_product_id'    => $originalPart->product_id,
                'replacement_product_id'  => $replacementProduct->id,
                'technician_id'           => $ticket->repair->technician_id,
                'quantity'                => $quantity,
                'defective_part_cost'     => $defectivePartCost,
                'replacement_part_cost'   => (float) $replacementProduct->normal_price * $quantity,
                'reason'                  => $validated['reason'] ?? null,
                'ca_deducted'             => true,
                'deducted_at'             => now(),
                'deducted_by'             => $userId,
            ]);

            // Sortie atomique : refusée si une vente a pris la pièce entre-temps.
            $replacementProduct->decrementStock($quantity);

            StockMovement::create([
                'shop_id'         => $ticket->shop_id,
                'product_id'      => $replacementProduct->id,
                'type'            => StockMovement::TYPE_EXIT,
                'quantity'        => -$quantity, // sortie : négatif, comme StockMovement::recordExit
                'quantity_before' => $replacementProduct->quantity_in_stock + $quantity,
                'quantity_after'  => $replacementProduct->quantity_in_stock,
                'reason'          => 'sav_replacement',
                'reference_type'  => SavTicket::class,
                'reference_id'    => $ticket->id,
                'user_id'         => $userId,
                'notes'           => "Remplacement SAV #{$ticket->ticket_number}",
            ]);

            SavTicketComment::create([
                'sav_ticket_id' => $ticket->id,
                'user_id'       => $userId,
                'comment'       => "🔧 Pièce remplacée:\n"
                    . "- Pièce défectueuse: {$originalPart->product->name} (x{$quantity})\n"
                    . "- Nouvelle pièce: {$replacementProduct->name} (x{$quantity})\n"
                    . "- Coût déduit du CA technicien: " . number_format($defectivePartCost, 0, ',', ' ') . " F\n"
                    . (!empty($validated['reason']) ? "- Raison: {$validated['reason']}" : ''),
                'is_internal' => true,
            ]);

            ActivityLog::log('sav_part_replaced', $ticket, null, [
                'defective_part'   => $originalPart->product->name,
                'replacement_part' => $replacementProduct->name,
                'quantity'         => $quantity,
                'cost_deducted'    => $defectivePartCost,
                'technician_id'    => $ticket->repair->technician_id,
            ], "SAV #{$ticket->ticket_number} - Pièce remplacée, "
                . number_format($defectivePartCost, 0, ',', ' ') . " F déduits du CA technicien");

            return $replacedPart;
        });
    }

    /**
     * Quantités que ce ticket peut encore remettre en stock, par produit : ce qui a
     * été vendu (vente liée) ou posé (réparation liée), moins ce que les tickets SAV
     * du même dossier ont déjà remis en stock (retours nets de leurs annulations).
     * Un ticket qui ne pointe que vers un produit : une pièce de ce produit.
     *
     * @return array<int,int> product_id => quantité maximale
     */
    public function returnableQuantities(SavTicket $ticket): array
    {
        if ($ticket->sale_id) {
            $supplied  = SaleItem::where('sale_id', $ticket->sale_id)
                ->selectRaw('product_id, SUM(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id');
            $ticketIds = SavTicket::withoutGlobalScopes()->where('sale_id', $ticket->sale_id)->pluck('id');
        } elseif ($ticket->repair_id) {
            $supplied  = RepairPart::where('repair_id', $ticket->repair_id)->whereNotNull('product_id')
                ->selectRaw('product_id, SUM(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id');
            $ticketIds = SavTicket::withoutGlobalScopes()->where('repair_id', $ticket->repair_id)->pluck('id');
        } elseif ($ticket->product_id) {
            $supplied  = collect([$ticket->product_id => 1]);
            $ticketIds = collect([$ticket->id]);
        } else {
            return [];
        }

        $alreadyBack = StockMovement::withoutGlobalScopes()
            ->where('moveable_type', SavTicket::class)
            ->whereIn('moveable_id', $ticketIds)
            ->selectRaw('product_id, SUM(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id');

        $returnable = [];
        foreach ($supplied as $productId => $qty) {
            $returnable[(int) $productId] = max(0, (int) $qty - (int) ($alreadyBack[$productId] ?? 0));
        }

        return $returnable;
    }

    /** Argent encaissé sur le dossier et pas encore rendu par un remboursement SAV. */
    private function refundableAmount(SavTicket $ticket): float
    {
        if ($ticket->sale) {
            return max(0.0, (float) $ticket->sale->amount_paid - (float) ($ticket->sale->refund_amount ?? 0));
        }

        if ($ticket->repair) {
            $alreadyRefunded = (float) SavTicket::withoutGlobalScopes()
                ->where('repair_id', $ticket->repair_id)
                ->where('id', '!=', $ticket->id)
                ->where('stock_returned', true)
                ->sum('refund_amount');

            return max(0.0, (float) $ticket->repair->amount_paid - $alreadyRefunded);
        }

        return 0.0;
    }

    private function calculateRefundAmount(SavTicket $ticket, Product $product, int $quantity): float
    {
        if ($ticket->sale) {
            $sale     = $ticket->sale;
            $saleItem = SaleItem::where('sale_id', $ticket->sale_id)
                ->where('product_id', $product->id)
                ->first();

            if (!$saleItem) {
                return (float) $product->normal_price * $quantity;
            }

            return round($saleItem->paidUnitPrice($sale) * $quantity, 2);
        }

        if ($ticket->repair) {
            return (float) ($product->purchase_price ?? 0) * $quantity;
        }

        return 0.0;
    }

    /**
     * Verrouille le ticket et relit son état dans la transaction (anti double envoi).
     * La vente liée est rechargée sans le scope boutique pour que amount_paid soit
     * toujours juste (une vente à crédit a amount_paid = 0).
     */
    private function lockAndRefresh(SavTicket $ticket): void
    {
        SavTicket::withoutGlobalScopes()->whereKey($ticket->id)->lockForUpdate()->first();
        $ticket->refresh();

        if ($ticket->sale_id) {
            $ticket->setRelation('sale', Sale::withoutGlobalScope('shop')->find($ticket->sale_id));
        }
    }
}

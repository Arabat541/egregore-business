<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\Repair\InvalidDeliveryPaymentException;
use App\Exceptions\CashRegisterClosedException;
use App\Exceptions\Repair\RepairAlreadyPaidException;
use App\Exceptions\Repair\RepairNotCancellableException;
use App\Exceptions\Repair\RepairPartsLockedException;
use App\Exceptions\Repair\RepairPriceBelowPartsException;
use App\Models\ActivityLog;
use App\Models\CashRegister;
use App\Models\CashTransaction;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RepairPart;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RepairService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function create(array $validated, User $user, ?CashRegister $cashRegister): Repair
    {
        $paymentMethod = PaymentMethod::findOrFail($validated['payment_method_id']);

        $repair = DB::transaction(function () use ($validated, $user, $cashRegister, $paymentMethod): Repair {
            // Prix d'une pièce du stock = son prix normal, fixé par le serveur : un
            // prix bas saisi à la main gonflait la main d'œuvre (coût final − pièces),
            // donc la commission du technicien.
            $partProducts = Product::whereIn('id', array_column($validated['parts'] ?? [], 'product_id'))->get()->keyBy('id');
            $partsCost = 0.0;
            foreach ($validated['parts'] ?? [] as $i => $partData) {
                $product = $partProducts->get($partData['product_id']) ?? Product::findOrFail($partData['product_id']);
                $validated['parts'][$i]['unit_price'] = (float) $product->normal_price;
                $partsCost += (float) $product->normal_price * (int) $partData['quantity'];
            }

            $laborCost = (float) ($validated['labor_cost'] ?? 0);
            $finalCost = (!empty($validated['final_cost']) && $validated['final_cost'] > 0)
                ? (float) $validated['final_cost']
                : ($laborCost + $partsCost);
            if ($finalCost < $partsCost) {
                throw RepairPriceBelowPartsException::create($partsCost);
            }

            // Le CA rapporté = labor_cost + parts_cost : la main d'œuvre absorbe
            // tout écart entre le final_cost saisi et la somme labor + pièces,
            // sinon les encaissements ne collent jamais au CA des rapports.
            $laborCost = max(0.0, $finalCost - $partsCost);

            $repair = Repair::create([
                'shop_id'                   => $user->shop_id,
                'customer_id'               => $validated['customer_id'],
                'created_by'                => $user->id,
                'technician_id'             => $validated['technician_id'],
                'device_type'               => $validated['device_type'],
                'device_brand'              => $validated['device_brand'],
                'device_model'              => $validated['device_model'],
                'device_imei'               => $validated['device_imei'] ?? null,
                'device_password'           => $validated['device_password'] ?? null,
                'device_condition'          => $validated['device_condition'] ?? null,
                'accessories_received'      => !empty($validated['accessories_received'])
                    ? (is_array($validated['accessories_received']) ? $validated['accessories_received'] : [$validated['accessories_received']])
                    : null,
                'reported_issue'            => $validated['reported_issue'],
                'diagnosis'                 => $validated['diagnosis'],
                'repair_notes'              => $validated['repair_notes'] ?? null,
                'status'                    => 'in_repair',
                'estimated_cost'            => $finalCost,
                'final_cost'                => $finalCost,
                'labor_cost'                => $laborCost,
                'parts_cost'                => $partsCost,
                'amount_paid'               => $validated['amount_paid'],
                'deposit_amount'            => (float) $validated['amount_paid'],
                'payment_method'            => $paymentMethod->type ?? 'cash',
                'estimated_completion_date' => $validated['estimated_completion_date'],
                'paid_at'                   => $validated['amount_paid'] > 0 ? now() : null,
                'diagnosis_at'              => now(),
                'repaired_at'               => null,
                'delivered_at'              => null,
            ]);

            if (!empty($validated['parts'])) {
                foreach ($validated['parts'] as $partData) {
                    $product = Product::findOrFail($partData['product_id']);

                    if ($product->quantity_in_stock < $partData['quantity']) {
                        throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
                    }

                    RepairPart::create([
                        'repair_id'  => $repair->id,
                        'product_id' => $product->id,
                        'quantity'   => (int) $partData['quantity'],
                        'unit_cost'  => (float) $partData['unit_price'],
                        'total_cost' => (float) $partData['unit_price'] * (int) $partData['quantity'],
                    ]);

                    // Sortie atomique : refusée si une vente a pris la pièce entre-temps.
                    $product->decrementStock((int) $partData['quantity']);

                    StockMovement::create([
                        'shop_id'         => $repair->shop_id,
                        'product_id'      => $product->id,
                        'user_id'         => $user->id,
                        'type'            => 'repair_usage',
                        'quantity'        => -(int) $partData['quantity'],
                        'quantity_before' => $product->quantity_in_stock + (int) $partData['quantity'],
                        'quantity_after'  => $product->quantity_in_stock,
                        'reason'          => "Pièce utilisée pour réparation #{$repair->repair_number}",
                        'moveable_type'   => Repair::class,
                        'moveable_id'     => $repair->id,
                    ]);
                }
            }

            if ($validated['amount_paid'] > 0 && $cashRegister) {
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_INCOME,
                    CashTransaction::CATEGORY_REPAIR,
                    (float) $validated['amount_paid'],
                    $paymentMethod->type ?? 'cash',
                    $repair,
                    "Réparation #{$repair->repair_number} - {$repair->device_brand} {$repair->device_model}"
                );
            }

            ActivityLog::log('create', $repair, null, $repair->toArray(), "Réparation #{$repair->repair_number} - Diagnostic + Paiement");

            return $repair;
        });

        // Après validation : la caisse n'est plus verrouillée pendant l'envoi, et une
        // réparation annulée en cours de route ne laisse pas de notification orpheline.
        $this->notifications->repairCreated($repair);

        return $repair;
    }

    public function recordDeposit(Repair $repair, float $depositAmount, PaymentMethod $paymentMethod, CashRegister $cashRegister): void
    {
        DB::transaction(function () use ($repair, $depositAmount, $paymentMethod, $cashRegister): void {
            // Verrou + revérification : un double clic n'encaisse qu'une fois.
            Repair::withoutGlobalScopes()->whereKey($repair->id)->lockForUpdate()->first();
            $repair->refresh();

            if ($repair->status !== Repair::STATUS_PENDING_PAYMENT) {
                throw new RepairAlreadyPaidException();
            }

            $cost = (float) ($repair->final_cost ?? $repair->estimated_cost ?? 0);
            if ($cost > 0 && $depositAmount > $cost) {
                throw InvalidDeliveryPaymentException::exceedsRemaining($cost);
            }

            $repair->update([
                'status'         => Repair::STATUS_PAID_PENDING_DIAGNOSIS,
                'deposit_amount' => $depositAmount,
                'amount_paid'    => $depositAmount,
                'payment_method' => $paymentMethod->type ?? 'cash',
                'paid_at'        => now(),
            ]);

            if ($depositAmount > 0) {
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_INCOME,
                    CashTransaction::CATEGORY_REPAIR,
                    $depositAmount,
                    $paymentMethod->type ?? 'cash',
                    $repair,
                    "Acompte réparation #{$repair->repair_number}"
                );
            }

            ActivityLog::log('payment', $repair, null, [
                'deposit_amount' => $depositAmount,
                'payment_method' => $paymentMethod->name,
            ], "Acompte réparation #{$repair->repair_number}");
        });
    }

    public function deliver(Repair $repair, float $paidAmount, ?PaymentMethod $paymentMethod, ?CashRegister $cashRegister, ?string $notes = null): void
    {
        DB::transaction(function () use ($repair, $paidAmount, $paymentMethod, $cashRegister, $notes): void {
            // Verrou + relecture : le reste à payer est calculé sur l'état réel, et un
            // double clic ne livre / n'encaisse pas deux fois.
            Repair::withoutGlobalScopes()->whereKey($repair->id)->lockForUpdate()->first();
            $repair->refresh();
            if (!$repair->canBeDelivered()) {
                throw new InvalidDeliveryPaymentException('Cette réparation ne peut pas être livrée.');
            }

            // Réparée : le client solde tout. Non réparable : il peut ne rien payer
            // (ou une partie, ex. le diagnostic), mais jamais plus que le reste.
            $remaining = round($repair->remaining_amount, 2);
            if ($paidAmount < 0 || round($paidAmount, 2) > $remaining) {
                throw InvalidDeliveryPaymentException::exceedsRemaining($remaining);
            }
            if ($repair->status !== Repair::STATUS_UNREPAIRABLE && round($paidAmount, 2) !== $remaining) {
                throw InvalidDeliveryPaymentException::mustPayRemaining($remaining);
            }
            $fullySettled = round($paidAmount, 2) === $remaining;

            if ($paidAmount > 0 && $cashRegister) {
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_INCOME,
                    CashTransaction::CATEGORY_REPAIR,
                    $paidAmount,
                    $paymentMethod?->type ?? 'cash',
                    $repair,
                    "Solde réparation #{$repair->repair_number} - Livraison"
                );
            }

            // Les pièces ne passent en « payé » que si la réparation est réellement soldée.
            $partsSales = !$fullySettled ? collect() : Sale::where('repair_id', $repair->id)
                ->where('is_repair_parts', true)
                ->where('payment_status', 'credit')
                ->get();

            foreach ($partsSales as $partSale) {
                $partSale->update([
                    'amount_paid'    => $partSale->total_amount,
                    'amount_due'     => 0,
                    'payment_status' => 'paid',
                    'payment_method' => $paymentMethod?->type ?? 'cash',
                    'completed_at'   => now(),
                ]);
            }

            $repair->update([
                'amount_paid'  => ($repair->amount_paid ?? 0) + $paidAmount,
                'status'       => Repair::STATUS_DELIVERED,
                'delivered_at' => now(),
                'repair_notes' => filled($notes)
                    ? trim(($repair->repair_notes ? $repair->repair_notes . "\n\n" : '') . '[Livraison ' . now()->format('d/m/Y H:i') . '] ' . trim($notes))
                    : $repair->repair_notes,
            ]);

            ActivityLog::log('update', $repair, null, [
                'status'           => 'delivered',
                'paid_amount'      => $paidAmount,
                'parts_sales_paid' => $partsSales->count(),
            ], "Livraison réparation #{$repair->repair_number}");
        });
    }

    /**
     * @return array{parts_count: int, refund_done: bool, amount_refunded: float}
     */
    public function cancel(Repair $repair, string $reason, User $user): array
    {
        return DB::transaction(function () use ($repair, $reason, $user): array {
            // Verrou + relecture : un double clic ne remet pas les pièces en stock
            // ni ne rembourse l'acompte deux fois.
            Repair::withoutGlobalScopes()->whereKey($repair->id)->lockForUpdate()->first();
            $repair->refresh();
            if (in_array($repair->status, [Repair::STATUS_DELIVERED, Repair::STATUS_CANCELLED], true)) {
                throw new RepairNotCancellableException();
            }

            // L'acompte doit sortir d'une caisse ouverte : sinon le remboursement
            // n'apparaîtrait nulle part et l'acompte resterait compté comme encaissé.
            $amountRefunded = (float) $repair->amount_paid;
            $cashRegister   = CashRegister::getOpenRegisterForUser($user->id);
            if ($amountRefunded > 0 && !$cashRegister) {
                throw new CashRegisterClosedException('Ouvrez votre caisse : l\'acompte du client doit en sortir.');
            }

            $repair->load('parts.product');

            foreach ($repair->parts as $part) {
                if (!$part->product_id) {
                    continue;
                }
                $product = Product::find($part->product_id);
                if (!$product) {
                    continue;
                }
                $before = $product->quantity_in_stock;
                $product->increment('quantity_in_stock', $part->quantity);

                StockMovement::create([
                    'shop_id'         => $repair->shop_id,
                    'product_id'      => $product->id,
                    'user_id'         => $user->id,
                    'type'            => StockMovement::TYPE_REPAIR_CANCEL,
                    'quantity'        => $part->quantity,
                    'quantity_before' => $before,
                    'quantity_after'  => $before + $part->quantity,
                    'reason'          => "Annulation réparation #{$repair->repair_number} : {$reason}",
                    'moveable_type'   => Repair::class,
                    'moveable_id'     => $repair->id,
                ]);

                if ($part->sale_id) {
                    Sale::where('id', $part->sale_id)
                        ->whereIn('payment_status', ['credit', 'partial'])
                        ->update(['payment_status' => 'cancelled']);
                }
            }

            Sale::where('repair_id', $repair->id)
                ->where('is_repair_parts', true)
                ->whereIn('payment_status', ['credit', 'partial'])
                ->update(['payment_status' => 'cancelled']);

            $refundDone = false;

            if ($amountRefunded > 0) {
                $cashRegister->addTransaction(
                    CashTransaction::TYPE_EXPENSE,
                    CashTransaction::CATEGORY_REPAIR_REFUND,
                    $amountRefunded,
                    $repair->payment_method ?? 'cash',
                    $repair,
                    "Remboursement annulation réparation #{$repair->repair_number} - {$repair->device_brand} {$repair->device_model}"
                );
                $refundDone = true;
            }

            $cancelNote = "[ANNULÉE le " . now()->format('d/m/Y H:i') . " par {$user->name}] " . $reason;
            $repair->update([
                'status'       => Repair::STATUS_CANCELLED,
                'repair_notes' => trim(($repair->repair_notes ? $repair->repair_notes . "\n\n" : '') . $cancelNote),
            ]);

            ActivityLog::log('cancel', $repair, null, [
                'status'          => 'cancelled',
                'reason'          => $reason,
                'parts_returned'  => $repair->parts->count(),
                'amount_refunded' => $refundDone ? $amountRefunded : 0,
            ], "Annulation réparation #{$repair->repair_number}");

            return [
                'parts_count'     => $repair->parts->count(),
                'refund_done'     => $refundDone,
                'amount_refunded' => $amountRefunded,
            ];
        });
    }

    public function addPart(Repair $repair, array $validated, int $userId): RepairPart
    {
        // Pièce du stock : prix normal du produit (même règle qu'à la création).
        // Le prix saisi ne vaut que pour une pièce hors stock (description libre).
        if (!empty($validated['product_id'])) {
            $validated['unit_price'] = (float) Product::findOrFail($validated['product_id'])->normal_price;
        }

        return DB::transaction(function () use ($repair, $validated, $userId): RepairPart {
            // Verrou + relecture, comme le retrait : une livraison faite pendant que le
            // technicien avait la fiche ouverte ne reçoit plus de pièce (sa vente resterait à crédit).
            Repair::withoutGlobalScopes()->whereKey($repair->id)->lockForUpdate()->first();
            $repair->refresh();
            if (!$repair->canAddParts()) {
                throw new RepairPartsLockedException();
            }

            $partData = [
                'repair_id'  => $repair->id,
                'quantity'   => (int) $validated['quantity'],
                'unit_cost'  => (float) $validated['unit_price'],
                'total_cost' => (float) $validated['unit_price'] * (int) $validated['quantity'],
            ];

            $product  = null;
            $partName = '';

            if (!empty($validated['product_id'])) {
                $product = Product::findOrFail($validated['product_id']);

                if (!$product->hasStock((int) $validated['quantity'])) {
                    throw InsufficientStockException::forProduct($product->name, $product->quantity_in_stock);
                }

                $partData['product_id']  = $product->id;
                $partData['description'] = $product->name;
                $partName = $product->name;
            } else {
                $partData['description'] = $validated['description'];
                $partName = $validated['description'];
            }

            $repairPart  = RepairPart::create($partData);
            $totalAmount = (float) $validated['unit_price'] * (int) $validated['quantity'];

            $sale = Sale::create([
                'shop_id'         => $repair->shop_id,
                'user_id'         => $userId,
                'customer_id'     => $repair->customer_id,
                'repair_id'       => $repair->id,
                'is_repair_parts' => true,
                'client_type'     => 'customer',
                'subtotal'        => $totalAmount,
                'discount_amount' => 0,
                'tax_amount'      => 0,
                'total_amount'    => $totalAmount,
                'amount_paid'     => 0,
                'amount_due'      => $totalAmount,
                'payment_status'  => 'credit',
                'notes'           => "Pièce pour réparation #{$repair->repair_number}: {$partName}",
            ]);

            if ($product) {
                SaleItem::create([
                    'sale_id'     => $sale->id,
                    'product_id'  => $product->id,
                    'quantity'    => (int) $validated['quantity'],
                    'unit_price'  => (float) $validated['unit_price'],
                    'total_price' => $totalAmount,
                ]);

                // Sortie atomique : refusée si une vente a pris la pièce entre-temps.
                $product->decrementStock((int) $validated['quantity']);

                StockMovement::create([
                    'shop_id'         => $repair->shop_id,
                    'product_id'      => $product->id,
                    'type'            => 'sale',
                    'quantity'        => -(int) $validated['quantity'],
                    'quantity_before' => $product->quantity_in_stock + (int) $validated['quantity'],
                    'quantity_after'  => $product->quantity_in_stock,
                    'unit_cost'       => $product->purchase_price,
                    'reason'          => "Vente pièce réparation #{$repair->repair_number}",
                    'moveable_type'   => Sale::class,
                    'moveable_id'     => $sale->id,
                    'user_id'         => $userId,
                ]);
            }

            $repairPart->update(['sale_id' => $sale->id]);

            // Maintenir parts_cost : c'est la source du CA « pièces » dans tous
            // les rapports (les ventes is_repair_parts en sont exclues).
            // Le client paie la pièce ajoutée : son prix s'ajoute au prix de la réparation
            // (sinon le CA la comptait sans qu'elle soit jamais encaissée).
            $repair->update([
                'parts_cost'     => $repair->fresh()->calculatePartsCost(),
                'final_cost'     => (float) ($repair->final_cost ?? $repair->estimated_cost ?? 0) + $totalAmount,
                'estimated_cost' => (float) ($repair->estimated_cost ?? 0) + $totalAmount,
            ]);

            ActivityLog::log('update', $repair, null, [
                'part_added' => $partName,
                'quantity'   => $validated['quantity'],
                'sale_id'    => $sale->id,
            ], "Ajout pièce réparation #{$repair->repair_number}");

            return $repairPart;
        });
    }

    public function removePart(Repair $repair, RepairPart $part, int $userId): void
    {
        DB::transaction(function () use ($repair, $part, $userId): void {
            // Verrou + relecture : mêmes statuts que pour l'ajout. Sur une réparation
            // livrée, la pièce est dans le téléphone du client et sa vente est payée.
            Repair::withoutGlobalScopes()->whereKey($repair->id)->lockForUpdate()->first();
            $repair->refresh();
            if (!$repair->canAddParts()) {
                throw new RepairPartsLockedException();
            }
            if (!RepairPart::whereKey($part->id)->where('repair_id', $repair->id)->exists()) {
                return; // déjà retirée (double clic)
            }

            // La vente de la pièce est annulée, pas effacée : l'historique reste.
            if ($part->sale_id) {
                Sale::withoutGlobalScopes()
                    ->whereKey($part->sale_id)
                    ->where('payment_status', '!=', 'cancelled')
                    ->update(['payment_status' => 'cancelled', 'amount_due' => 0]);
            }

            $product = $part->product_id ? Product::withoutGlobalScopes()->find($part->product_id) : null;
            if ($product) {
                $product->incrementStock((int) $part->quantity);
                $after = (int) $product->quantity_in_stock;

                StockMovement::create([
                    'shop_id'         => $repair->shop_id,
                    'product_id'      => $product->id,
                    'user_id'         => $userId,
                    'type'            => StockMovement::TYPE_REPAIR_CANCEL,
                    'quantity'        => (int) $part->quantity,
                    'quantity_before' => $after - (int) $part->quantity,
                    'quantity_after'  => $after,
                    'moveable_type'   => Repair::class,
                    'moveable_id'     => $repair->id,
                    'reason'          => "Pièce retirée de la réparation #{$repair->repair_number}",
                ]);
            }

            $productName = $part->description ?? $part->product?->name ?? 'Pièce';
            $part->delete();

            // Symétrique de l'ajout : la pièce retirée sort du prix payé par le client.
            $repair->update([
                'parts_cost'     => $repair->fresh()->calculatePartsCost(),
                'final_cost'     => max(0.0, (float) ($repair->final_cost ?? $repair->estimated_cost ?? 0) - (float) $part->total_cost),
                'estimated_cost' => max(0.0, (float) ($repair->estimated_cost ?? 0) - (float) $part->total_cost),
            ]);

            ActivityLog::log('update', $repair, null, ['part_removed' => $productName], "Retrait pièce réparation #{$repair->repair_number}");
        });
    }
}

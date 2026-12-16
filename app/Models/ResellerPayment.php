<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modèle pour les paiements des revendeurs (remboursement de crédit)
 */
class ResellerPayment extends Model
{
    use HasFactory;

    protected $fillable = [
        'reseller_id',
        'user_id',
        'shop_id',
        'sale_id',
        'amount',
        'cash_amount',
        'return_amount',
        'has_product_return',
        'debt_before',
        'debt_after',
        'payment_method',
        'notes',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'allocations',
    ];

    protected $casts = [
        'allocations'        => 'array',
        'amount'             => 'decimal:2',
        'cash_amount'        => 'decimal:2',
        'return_amount'      => 'decimal:2',
        'has_product_return' => 'boolean',
        'debt_before'        => 'decimal:2',
        'debt_after'         => 'decimal:2',
        'cancelled_at'       => 'datetime',
    ];

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function getIsCancelledAttribute(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function scopeActive($query)
    {
        return $query->whereNull('cancelled_at');
    }

    // Relations
    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Shop::class);
    }

    public function productReturns(): HasMany
    {
        return $this->hasMany(ProductReturn::class, 'reseller_payment_id');
    }

    // Accessors
    public function getPaymentMethodLabelAttribute(): string
    {
        return match($this->payment_method) {
            'cash' => 'Espèces',
            'mobile_money' => 'Mobile Money',
            'card' => 'Carte',
            'product_return' => 'Retour produits',
            'loyalty_bonus' => 'Bonus fidélité',
            default => 'Autre',
        };
    }

    // Scopes
    public function scopeForReseller($query, $resellerId)
    {
        return $query->where('reseller_id', $resellerId);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('created_at', today());
    }

    public function scopeThisMonth($query)
    {
        return $query->whereMonth('created_at', now()->month)
                     ->whereYear('created_at', now()->year);
    }

    /**
     * Distribue le paiement sur les ventes à crédit d'une boutique (FIFO).
     * Si $shopId est null, toutes les boutiques sont ciblées (usage admin).
     *
     * @return array<int, float> montant payé par facture [sale_id => montant]
     */
    public static function distributePaymentToSales(Reseller $reseller, float $amount, ?int $shopId = null): array
    {
        $allocations = [];
        $remainingAmount = $amount;

        $salesWithDebt = Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $reseller->id)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->where('payment_status', 'credit')
            ->where('amount_due', '>', 0)
            ->orderBy('created_at', 'asc')
            ->get();

        foreach ($salesWithDebt as $sale) {
            if ($remainingAmount <= 0) {
                break;
            }

            $debtOnSale = (float) $sale->amount_due;
            $paymentForSale = min($remainingAmount, $debtOnSale);

            // Mettre à jour la vente
            $newAmountPaid = (float) $sale->amount_paid + $paymentForSale;
            $newAmountDue = (float) $sale->amount_due - $paymentForSale;

            $updateData = [
                'amount_paid' => $newAmountPaid,
                'amount_due' => max(0, $newAmountDue),
            ];

            // Si la vente est entièrement payée, changer le statut
            if ($newAmountDue <= 0) {
                $updateData['payment_status'] = 'paid';
            }

            $sale->update($updateData);

            $allocations[$sale->id] = $paymentForSale;
            $remainingAmount -= $paymentForSale;
        }

        return $allocations;
    }
}

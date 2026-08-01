<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Modèle pour les bonus de fidélité des revendeurs
 * Bonus accordé en fin d'année civile basé sur le total des achats
 */
class ResellerLoyaltyBonus extends Model
{
    use HasFactory;

    protected $fillable = [
        'reseller_id',
        'year',
        'yearly_purchases',
        'tier',
        'bonus_rate',
        'bonus_amount',
        'status',
        'payment_method',
        'approved_at',
        'paid_at',
        'paid_by',
        'notes',
    ];

    protected $casts = [
        'yearly_purchases' => 'decimal:2',
        'bonus_rate' => 'decimal:2',
        'bonus_amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    // Relations
    public function reseller()
    {
        return $this->belongsTo(Reseller::class);
    }

    public function paidBy()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    // Accessors
    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'pending' => 'En attente',
            'approved' => 'Approuvé',
            'paid' => 'Payé',
            'cancelled' => 'Annulé',
            default => 'Inconnu',
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'pending' => 'warning',
            'approved' => 'info',
            'paid' => 'success',
            'cancelled' => 'danger',
            default => 'secondary',
        };
    }

    public function getPaymentTypeLabelAttribute(): string
    {
        return match($this->payment_method) {
            'cash' => 'Espèces',
            'credit' => 'Crédit sur compte',
            'discount' => 'Remise sur prochains achats',
            default => 'Autre',
        };
    }

    // Scopes
    public function scopeForYear($query, int $year)
    {
        return $query->where('year', $year);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->whereIn('status', ['approved', 'paid']);
    }

    // Méthodes métier
    public function approve(int $userId): void
    {
        $this->update([
            'status' => 'approved',
            'approved_at' => now(),
        ]);
    }

    public function markAsPaid(string $paymentMethod = 'credit', ?int $userId = null): void
    {
        $userId ??= auth()->id();

        $this->update([
            'status' => 'paid',
            'payment_method' => $paymentMethod,
            'paid_at' => now(),
            'paid_by' => $userId,
        ]);

        // Si payé en crédit : le bonus s'impute sur les factures comme un paiement
        // normal, sinon current_debt divergerait de SUM(amount_due) et serait
        // écrasé au premier recalcul (annulation de paiement, repair:reseller-debt).
        if ($paymentMethod === 'credit') {
            $reseller = $this->reseller;
            $debtBefore = (float) $reseller->current_debt;

            $reseller->reduceDebt((float) $this->bonus_amount);
            ResellerPayment::distributePaymentToSales($reseller, (float) $this->bonus_amount);

            ResellerPayment::create([
                'reseller_id'    => $reseller->id,
                'user_id'        => $userId,
                'amount'         => (float) $this->bonus_amount,
                'cash_amount'    => 0,
                'return_amount'  => 0,
                'debt_before'    => $debtBefore,
                'debt_after'     => (float) $reseller->fresh()->current_debt,
                'payment_method' => 'loyalty_bonus',
                'notes'          => "Bonus fidélité {$this->year}",
            ]);
        }
    }

    public function cancel(): void
    {
        $this->update(['status' => 'cancelled']);
    }
}

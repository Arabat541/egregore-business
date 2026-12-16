<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Modèle pour les transactions de caisse
 */
class CashTransaction extends Model
{
    use HasFactory;

    const TYPE_INCOME = 'income';
    const TYPE_EXPENSE = 'expense';

    const CATEGORY_SALE = 'sale';
    const CATEGORY_REPAIR = 'repair';
    const CATEGORY_DEBT_PAYMENT = 'debt_payment';
    const CATEGORY_EXPENSE = 'expense';
    const CATEGORY_ADJUSTMENT = 'adjustment';
    const CATEGORY_SAV_REFUND = 'sav_refund';
    const CATEGORY_REPAIR_REFUND = 'repair_refund';

    protected $fillable = [
        'cash_register_id',
        'user_id',
        'type',
        'category',
        'amount',
        'payment_method',
        'transactionable_type',
        'transactionable_id',
        'description',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    // Relations
    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactionable(): MorphTo
    {
        return $this->morphTo();
    }

    // Accessors
    public function getCategoryLabelAttribute(): string
    {
        return match($this->category) {
            self::CATEGORY_SALE => 'Vente',
            self::CATEGORY_REPAIR => 'Réparation',
            self::CATEGORY_DEBT_PAYMENT => 'Paiement créance',
            self::CATEGORY_EXPENSE => 'Dépense',
            self::CATEGORY_ADJUSTMENT => 'Ajustement',
            self::CATEGORY_SAV_REFUND => 'Remboursement SAV',
            self::CATEGORY_REPAIR_REFUND => 'Remboursement réparation',
            default => 'Autre',
        };
    }

    public function getTypeLabelAttribute(): string
    {
        return $this->type === self::TYPE_INCOME ? 'Entrée' : 'Sortie';
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        return match($this->payment_method) {
            'cash' => 'Espèces',
            'mobile_money' => 'Mobile Money',
            'wave' => 'Wave', // anciennes ventes (avril-mai 2026)
            'card' => 'Carte',
            default => 'Autre',
        };
    }

    // Scopes
    public function scopeIncome($query)
    {
        return $query->where('type', self::TYPE_INCOME);
    }

    public function scopeExpense($query)
    {
        return $query->where('type', self::TYPE_EXPENSE);
    }

    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('created_at', today());
    }
}

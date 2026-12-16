<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Modèle pour les ventes
 * Particuliers: paiement comptant | Revendeurs: comptant ou crédit
 *
 * 'cancelled' a été ajouté par une migration en SQL brut, que l'analyse statique ne lit pas :
 * @property 'paid'|'partial'|'credit'|'cancelled' $payment_status
 */
class Sale extends Model
{
    use HasFactory, SoftDeletes, BelongsToShop;

    // Le jeton du QR code ne doit pas finir dans les journaux d'activité (toArray()).
    protected $hidden = ['public_token'];

    /**
     * Jeton secret du lien public du reçu (QR code), créé au premier besoin.
     */
    public function publicToken(): string
    {
        if (! $this->public_token) {
            // Pas d'updated_at : imprimer un reçu ne modifie pas la vente.
            $this->timestamps = false;
            $this->forceFill(['public_token' => \Illuminate\Support\Str::random(40)])->saveQuietly();
            $this->timestamps = true;
        }

        return $this->public_token;
    }

    protected $fillable = [
        'shop_id',
        'invoice_number',
        'user_id',
        'customer_id',
        'reseller_id',
        'repair_id',
        'is_repair_parts',
        'client_type',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'total_amount',
        'amount_paid',
        'amount_given',
        'amount_due',
        'refund_amount',
        'payment_status',
        'payment_method',
        'notes',
        'completed_at',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'amount_given' => 'decimal:2',
        'amount_due' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'completed_at' => 'datetime',
        'is_repair_parts' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($sale) {
            if (empty($sale->invoice_number)) {
                $sale->invoice_number = self::generateInvoiceNumber($sale->shop_id);
            }
        });
    }

    // Relations
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function repair(): BelongsTo
    {
        return $this->belongsTo(Repair::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function stockMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'moveable');
    }

    public function cashTransactions(): MorphMany
    {
        return $this->morphMany(CashTransaction::class, 'transactionable');
    }

    // Accessors
    public function getClientAttribute()
    {
        return $this->client_type === 'customer' ? $this->customer : $this->reseller;
    }

    public function getClientNameAttribute(): string
    {
        if ($this->client_type === 'customer') {
            return $this->customer?->full_name ?? 'Client anonyme';
        }
        return $this->reseller?->company_name ?? 'Revendeur inconnu';
    }

    public function getIsPaidAttribute(): bool
    {
        return $this->payment_status === 'paid';
    }

    public function getIsCreditAttribute(): bool
    {
        return $this->payment_status === 'credit';
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        return match ($this->payment_method) {
            'cash'         => 'Espèces',
            'mobile_money' => 'Mobile Money',
            'card'         => 'Carte',
            'mixed'        => 'Mixte',
            null, ''       => '-',
            default        => ucfirst((string) $this->payment_method),
        };
    }

    public function getRemainingAmountAttribute(): float
    {
        return max(0, $this->total_amount - $this->amount_paid);
    }

    public function scopePaid($query)
    {
        return $query->where('payment_status', 'paid');
    }

    public function scopeOnCredit($query)
    {
        return $query->where('payment_status', 'credit');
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

    // Méthodes statiques
    public static function generateInvoiceNumber(?int $shopId = null): string
    {
        $prefix     = 'VTE';
        $date       = now()->format('Ymd');
        $shopPrefix = $shopId ? "S{$shopId}" : '';
        $likePrefix = "{$prefix}{$shopPrefix}-{$date}-%";

        // Verrouillage pessimiste : on lit le MAX de la séquence du jour
        // avec FOR UPDATE pour éviter deux transactions concurrentes
        // d'obtenir le même numéro.
        // withTrashed : un numéro supprimé (soft delete) reste pris dans l'index unique.
        $maxNumber = self::withTrashed()
            ->whereDate('created_at', today())
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->where('invoice_number', 'like', $likePrefix)
            ->lockForUpdate()
            ->max('invoice_number');

        $sequence = 1;
        if ($maxNumber && preg_match('/-(\d{4})$/', $maxNumber, $matches)) {
            $sequence = intval($matches[1]) + 1;
        }

        return sprintf('%s%s-%s-%04d', $prefix, $shopPrefix, $date, $sequence);
    }

    /**
     * Recherche dans l'historique : chaque mot doit se retrouver dans le n° de facture,
     * le client (nom, prénom, téléphone) ou le revendeur (société, contact, téléphone).
     */
    public function scopeSearch($query, string $search)
    {
        foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(function ($q) use ($word) {
                $q->where('invoice_number', 'like', "%{$word}%")
                  ->orWhereHas('customer', fn($c) => $c->withoutGlobalScopes()->search($word))
                  ->orWhereHas('reseller', fn($r) => $r->withoutGlobalScopes()->search($word));
            });
        }

        return $query;
    }

    // Stats
    public function getItemCountAttribute(): int
    {
        return (int) $this->items()->sum('quantity');
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlineOrder extends Model
{
    use HasFactory, BelongsToShop;

    protected $fillable = [
        'order_number',
        'confirmation_token',
        'shop_id',
        'sale_id',
        'customer_name',
        'customer_phone',
        'customer_email',
        'customer_address',
        'customer_city',
        'subtotal',
        'shipping_cost',
        'total_amount',
        'status',
        'payment_method',
        'payment_status',
        'delivery_method',
        'notes',
        'admin_notes',
        'processed_by',
        'confirmed_at',
        'shipped_at',
        'delivered_at',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'confirmed_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    const STATUS_PENDING = 'pending';
    const STATUS_CONFIRMED = 'confirmed';
    const STATUS_PROCESSING = 'processing';
    const STATUS_READY = 'ready';
    const STATUS_SHIPPED = 'shipped';
    const STATUS_DELIVERED = 'delivered';
    const STATUS_CANCELLED = 'cancelled';

    /** Pièces max d'un même produit par commande : un visiteur anonyme ne vide pas le stock du comptoir. */
    const MAX_QTY_PER_PRODUCT = 5;

    /** Une commande encore « en attente » après ce délai est annulée et son stock remis. */
    const PENDING_EXPIRY_HOURS = 48;

    public static function getStatusLabels(): array
    {
        return [
            self::STATUS_PENDING => 'En attente',
            self::STATUS_CONFIRMED => 'Confirmée',
            self::STATUS_PROCESSING => 'En préparation',
            self::STATUS_READY => 'Prête',
            self::STATUS_SHIPPED => 'Expédiée',
            self::STATUS_DELIVERED => 'Livrée',
            self::STATUS_CANCELLED => 'Annulée',
        ];
    }

    public static function getStatusBadgeClass(): array
    {
        return [
            self::STATUS_PENDING => 'warning',
            self::STATUS_CONFIRMED => 'info',
            self::STATUS_PROCESSING => 'primary',
            self::STATUS_READY => 'success',
            self::STATUS_SHIPPED => 'info',
            self::STATUS_DELIVERED => 'success',
            self::STATUS_CANCELLED => 'danger',
        ];
    }

    public static function getPaymentLabels(): array
    {
        return [
            'cash_on_delivery' => 'Paiement à la livraison',
            'mobile_money' => 'Mobile Money',
            'bank_transfer' => 'Virement bancaire',
        ];
    }

    public static function getDeliveryLabels(): array
    {
        return [
            'pickup' => 'Retrait en boutique',
            'delivery' => 'Livraison',
        ];
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($order) {
            if (empty($order->order_number)) {
                $order->order_number = self::generateOrderNumber();
            }
            if (empty($order->confirmation_token)) {
                $order->confirmation_token = Str::random(64);
            }
        });
    }

    public static function generateOrderNumber(): string
    {
        $prefix = 'WEB';
        $date = now()->format('Ymd');
        // Verrou (comme Sale::generateInvoiceNumber) : appelé dans la transaction
        // de CheckoutService::placeOrder, deux commandes simultanées ne lisent plus
        // le même dernier numéro. Sans scope boutique : le numéro est unique partout.
        $maxNumber = self::withoutGlobalScope('shop')
            ->where('order_number', 'like', "{$prefix}-{$date}-%")
            ->lockForUpdate()
            ->max('order_number');

        $sequence = 1;
        if ($maxNumber && preg_match('/-(\d+)$/', $maxNumber, $matches)) {
            $sequence = (int) $matches[1] + 1;
        }

        return sprintf('%s-%s-%04d', $prefix, $date, $sequence);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::getStatusLabels()[$this->status] ?? $this->status;
    }

    public function getStatusBadgeAttribute(): string
    {
        return self::getStatusBadgeClass()[$this->status] ?? 'secondary';
    }

    public function getPaymentLabelAttribute(): string
    {
        return self::getPaymentLabels()[$this->payment_method] ?? $this->payment_method;
    }

    public function getDeliveryLabelAttribute(): string
    {
        return self::getDeliveryLabels()[$this->delivery_method] ?? $this->delivery_method;
    }

    // Relations
    public function items(): HasMany
    {
        return $this->hasMany(OnlineOrderItem::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** Vente créée quand la commande est marquée payée. */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScope('shop');
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    // Scopes
    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeActive($query)
    {
        return $query->whereNotIn('status', [self::STATUS_DELIVERED, self::STATUS_CANCELLED]);
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historique des prix fournisseurs pour analyse des tendances
 */
class SupplierPriceHistory extends Model
{
    protected $table = 'supplier_price_history';

    protected $fillable = [
        'supplier_id',
        'product_id',
        'unit_price',
        'currency',
        'supplier_order_id',
        'recorded_by',
        'notes',
        'recorded_at',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'recorded_at' => 'datetime',
    ];

    // Relations
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SupplierOrder::class, 'supplier_order_id');
    }

    // Scopes
    public function scopeForProduct($query, $productId)
    {
        return $query->where('product_id', $productId);
    }

    public function scopeRecent($query, $days = 90)
    {
        return $query->where('recorded_at', '>=', now()->subDays($days));
    }

}

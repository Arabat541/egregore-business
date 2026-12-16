<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modèle pour les pièces utilisées dans les réparations
 */
class RepairPart extends Model
{
    use HasFactory;

    protected $fillable = [
        'repair_id',
        'product_id',
        'sale_id',
        'description',
        'quantity',
        'unit_cost',
        'total_cost',
        'purchase_cost',
    ];

    protected $casts = [
        'unit_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'purchase_cost' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($part) {
            if (empty($part->total_cost)) {
                $part->total_cost = $part->unit_cost * $part->quantity;
            }
            // unit_cost = prix facturé au client ; purchase_cost = coût d'achat figé.
            $part->purchase_cost ??= Product::withoutGlobalScopes()->whereKey($part->product_id)->value('purchase_price');
        });
    }

    // Relations
    public function repair(): BelongsTo
    {
        return $this->belongsTo(Repair::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Vente associée à cette pièce (pour comptabilité CA)
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}

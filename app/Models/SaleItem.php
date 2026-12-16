<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modèle pour les lignes de vente
 */
class SaleItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sale_id',
        'product_id',
        'quantity',
        'unit_price',
        'discount',
        'total_price',
        'purchase_cost',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'total_price' => 'decimal:2',
        'purchase_cost' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($item) {
            if (empty($item->total_price)) {
                $item->total_price = ($item->unit_price * $item->quantity) - $item->discount;
            }
            // Coût d'achat figé au jour de la vente : la marge ne bouge plus
            // quand le prix d'achat du produit change ensuite.
            $item->purchase_cost ??= Product::withoutGlobalScopes()->whereKey($item->product_id)->value('purchase_price');
        });
    }

    // Relations
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Prix unitaire réellement payé : net de la remise de ligne (total_price / quantité)
     * puis de la part de remise globale de la facture (total_amount / subtotal).
     * C'est ce qu'un retour doit créditer.
     */
    public function paidUnitPrice(Sale $sale): float
    {
        if ((int) $this->quantity <= 0) {
            return 0.0;
        }

        $ratio = (float) $sale->subtotal > 0 ? (float) $sale->total_amount / (float) $sale->subtotal : 1.0;

        return round((float) $this->total_price / (int) $this->quantity * $ratio, 2);
    }

    // Accessors
    public function getSubtotalAttribute(): float
    {
        return $this->unit_price * $this->quantity;
    }

}

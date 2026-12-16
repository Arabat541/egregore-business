<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modèle pour les articles d'inventaire
 */
class InventoryItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'inventory_id',
        'product_id',
        'theoretical_quantity',
        'physical_quantity',
        'difference',
        'difference_value',
        'notes',
        'counted',
    ];

    protected $casts = [
        'theoretical_quantity' => 'integer',
        'physical_quantity' => 'integer',
        'difference' => 'integer',
        'difference_value' => 'decimal:2',
        'counted' => 'boolean',
    ];

    // Relations
    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** Écart chiffré au prix d'achat actuel (ce que la boutique a payé). */
    public function getCostValueAttribute(): float
    {
        return (int) $this->difference * (float) ($this->product?->purchase_price ?? 0);
    }

    /** Écart chiffré au prix de vente (manque à gagner). */
    public function getSaleValueAttribute(): float
    {
        return (int) $this->difference * (float) ($this->product?->normal_price ?? 0);
    }

    // Scopes
    public function scopeCounted($query)
    {
        return $query->where('counted', true);
    }

    // Méthodes
    public function updateCount($physicalQuantity, $notes = null)
    {
        // Écart mesuré par rapport au stock AU MOMENT du comptage : une vente faite
        // entre la création de l'inventaire et le comptage n'est pas un manque.
        $this->theoretical_quantity = (int) Product::withoutGlobalScopes()->whereKey($this->product_id)->value('quantity_in_stock');
        $this->physical_quantity = $physicalQuantity;
        $this->difference = $physicalQuantity - $this->theoretical_quantity;
        $this->difference_value = $this->difference * (float) $this->product->purchase_price;
        $this->counted = true;
        
        if ($notes) {
            $this->notes = $notes;
        }
        
        $this->save();
    }

    // Accesseurs
    public function getDifferenceStatusAttribute()
    {
        if (!$this->counted) {
            return 'pending';
        }
        
        if ($this->difference === 0) {
            return 'ok';
        } elseif ($this->difference > 0) {
            return 'surplus';
        } else {
            return 'shortage';
        }
    }

    public function getDifferenceColorAttribute()
    {
        return match($this->difference_status) {
            'pending' => 'secondary',
            'ok' => 'success',
            'surplus' => 'info',
            'shortage' => 'danger',
            default => 'secondary',
        };
    }

    public function getDifferenceLabelAttribute()
    {
        return match($this->difference_status) {
            'pending' => 'Non compté',
            'ok' => 'Conforme',
            'surplus' => 'Surplus (+' . $this->difference . ')',
            'shortage' => 'Manque (' . $this->difference . ')',
            default => '-',
        };
    }
}

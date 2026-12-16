<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\Inventory\InventoryStateException;
use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modèle pour les inventaires
 */
class Inventory extends Model
{
    use HasFactory, BelongsToShop;

    protected $fillable = [
        'shop_id',
        'user_id',
        'reference',
        'status',
        'started_at',
        'completed_at',
        'validated_at',
        'validated_by',
        'total_products',
        'products_with_difference',
        'total_difference_value',
        'notes',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'validated_at' => 'datetime',
        'total_difference_value' => 'decimal:2',
    ];

    // Constantes de statut
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED = 'completed';
    const STATUS_VALIDATED = 'validated';
    const STATUS_CANCELLED = 'cancelled';

    // Relations
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    // Scopes
    public function scopeForShop($query, $shopId)
    {
        return $query->where('shop_id', $shopId);
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', self::STATUS_IN_PROGRESS);
    }

    /** Ajoute cost_difference_value : écarts comptés chiffrés au prix d'achat actuel. */
    public function scopeWithCostDifferenceValue($query)
    {
        return $query->addSelect(['cost_difference_value' => InventoryItem::query()
            ->join('products', 'products.id', '=', 'inventory_items.product_id')
            ->whereColumn('inventory_items.inventory_id', 'inventories.id')
            ->where('inventory_items.counted', true)
            ->selectRaw('COALESCE(SUM(inventory_items.difference * products.purchase_price), 0)')]);
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    public function scopeValidated($query)
    {
        return $query->where('status', self::STATUS_VALIDATED);
    }

    // Méthodes
    public static function generateReference()
    {
        $year = date('Y');
        $lastInventory = self::whereYear('created_at', $year)
            ->orderBy('id', 'desc')
            ->first();
        
        $number = $lastInventory ? (intval(substr($lastInventory->reference, -4)) + 1) : 1;
        
        return sprintf('INV-%s-%04d', $year, $number);
    }

    /**
     * Compléter l'inventaire et calculer les statistiques
     */
    public function complete()
    {
        DB::transaction(function () {
            // Les produits non comptés sont laissés de côté : leur stock ne sera pas
            // touché à la validation (avant, ils passaient à 0).
            foreach ($this->items()->where('counted', true)->with('product')->get() as $item) {
                $item->difference = $item->physical_quantity - $item->theoretical_quantity;
                $item->difference_value = $item->difference * (float) $item->product->purchase_price;
                $item->save();
            }

            // Statistiques
            $this->total_products = $this->items()->count();
            $this->products_with_difference = $this->items()->where('counted', true)->where('difference', '!=', 0)->count();
            $this->total_difference_value = $this->items()->where('counted', true)->sum('difference_value');
            $this->status = self::STATUS_COMPLETED;
            $this->completed_at = now();
            $this->save();
        });
    }

    /**
     * Valider l'inventaire et corriger le stock
     */
    public function validate($userId)
    {
        if ($this->status !== self::STATUS_COMPLETED) {
            throw new \Exception('L\'inventaire doit être complété avant validation.');
        }

        DB::transaction(function () use ($userId): void {
            // Verrou + relecture : un double clic ne corrige pas le stock deux fois.
            self::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();
            if ($this->status !== self::STATUS_COMPLETED) {
                throw new \App\Exceptions\Inventory\InventoryNotValidatableException();
            }

            foreach ($this->items()->where('counted', true)->where('difference', '!=', 0)->get() as $item) {
                // On applique l'ÉCART au stock actuel (relu sous verrou) : les ventes
                // faites depuis le comptage restent déduites.
                $product = Product::withoutGlobalScopes()->whereKey($item->product_id)->lockForUpdate()->first();
                if (!$product) {
                    continue;
                }
                $oldStock = (int) $product->quantity_in_stock;
                $newStock = max(0, $oldStock + (int) $item->difference);

                $product->quantity_in_stock = $newStock;
                $product->save();

                StockMovement::create([
                    'shop_id' => $this->shop_id,
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'type' => StockMovement::TYPE_INVENTORY,
                    'quantity' => $newStock - $oldStock,
                    'quantity_before' => $oldStock,
                    'quantity_after' => $newStock,
                    'reference' => $this->reference,
                    'reason' => "Correction inventaire #{$this->reference}",
                ]);
            }

            $this->status = self::STATUS_VALIDATED;
            $this->validated_at = now();
            $this->validated_by = $userId;
            $this->save();
        });
    }

    /**
     * Annuler l'inventaire
     */
    /**
     * Reprendre le comptage d'un inventaire terminé (pas encore validé).
     */
    public function resume(): void
    {
        if ($this->status !== self::STATUS_COMPLETED) {
            throw new InventoryStateException('Seul un inventaire terminé et non validé peut être repris.');
        }

        $this->status = self::STATUS_IN_PROGRESS;
        $this->completed_at = null;
        $this->save();
    }

    public function cancel()
    {
        if ($this->status === self::STATUS_VALIDATED) {
            throw new InventoryStateException('Impossible d\'annuler un inventaire validé.');
        }

        $this->status = self::STATUS_CANCELLED;
        $this->save();
    }

    // Accesseurs
    public function getStatusLabelAttribute()
    {
        return match($this->status) {
            self::STATUS_IN_PROGRESS => 'En cours',
            self::STATUS_COMPLETED => 'Terminé',
            self::STATUS_VALIDATED => 'Validé',
            self::STATUS_CANCELLED => 'Annulé',
            default => $this->status,
        };
    }

    public function getStatusColorAttribute()
    {
        return match($this->status) {
            self::STATUS_IN_PROGRESS => 'warning',
            self::STATUS_COMPLETED => 'info',
            self::STATUS_VALIDATED => 'success',
            self::STATUS_CANCELLED => 'danger',
            default => 'secondary',
        };
    }

    public function getProgressAttribute()
    {
        $total = $this->items()->count();
        if ($total === 0) return 0;
        
        $counted = $this->items()->where('counted', true)->count();
        return round(($counted / $total) * 100);
    }
}

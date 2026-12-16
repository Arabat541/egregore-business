<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Modèle pour les produits (téléphones, accessoires, pièces détachées)
 */
class Product extends Model
{
    use HasFactory, SoftDeletes, BelongsToShop;

    /**
     * Origine et référence du prochain changement de prix d'achat (voir PurchasePriceHistory),
     * posées par le service appelant. Propriétés PHP : jamais enregistrées en base.
     */
    public ?string $priceChangeSource = null;
    public ?string $priceChangeReference = null;

    protected $fillable = [
        'shop_id',
        'name',
        'sku',
        'category_id',
        'description',
        'purchase_price',
        'normal_price',
        'reseller_price',
        'semi_wholesale_price',
        'wholesale_price',
        'qty_semi_wholesale_min', // Seuil qté pour prix demi-gros (défaut 3)
        'qty_wholesale_min',      // Seuil qté pour prix de gros (défaut 10)
        'quantity_in_stock',
        'stock_alert_threshold',
        'brand',
        'model',
        'type',
        'image',
        'characteristics',
        'is_active',
    ];

    protected $casts = [
        'purchase_price'       => 'decimal:2',
        'normal_price'         => 'decimal:2',
        'semi_wholesale_price' => 'decimal:2',
        'wholesale_price'      => 'decimal:2',
        'reseller_price'       => 'decimal:2',
        'is_active'            => 'boolean',
        'characteristics'      => 'array',
    ];

    // Relations
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function purchasePriceHistories(): HasMany
    {
        return $this->hasMany(PurchasePriceHistory::class)->orderBy('changed_at')->orderBy('id');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function repairParts(): HasMany
    {
        return $this->hasMany(RepairPart::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * Prix de ce produit chez les fournisseurs
     */
    public function supplierPrices(): HasMany
    {
        return $this->hasMany(SupplierProductPrice::class);
    }

    /**
     * Fournisseurs de ce produit
     */
    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class, 'supplier_product_prices')
            ->withPivot('unit_price', 'last_price', 'min_order_quantity', 'lead_time_days', 'price_updated_at')
            ->withTimestamps();
    }

    /**
     * Historique des prix fournisseurs
     */
    public function priceHistory(): HasMany
    {
        return $this->hasMany(SupplierPriceHistory::class);
    }

    /**
     * Boutique associée (via trait BelongsToShop)
     * Note: La relation shop() est définie dans le trait BelongsToShop
     */

    /**
     * Prix minimum acceptable pour ce produit (prix de gros en priorité).
     * Le paramètre $shopId est réservé pour une future logique par boutique.
     */
    public function getMinimumPriceForShop(?int $shopId = null): ?float
    {
        $price = $this->wholesale_price ?? $this->semi_wholesale_price ?? $this->normal_price;
        return $price !== null ? (float) $price : null;
    }

    /**
     * Obtenir le fournisseur le moins cher
     */
    public function getCheapestSupplierAttribute()
    {
        // Prix déjà chargés (liste de produits) : pas une requête par affichage.
        if ($this->relationLoaded('supplierPrices')) {
            return $this->supplierPrices->sortBy('unit_price')->first();
        }

        return $this->supplierPrices()
            ->with('supplier:id,company_name,phone,whatsapp')
            ->orderBy('unit_price', 'asc')
            ->first();
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeInStock($query)
    {
        return $query->where('quantity_in_stock', '>', 0);
    }

    public function scopeLowStock($query)
    {
        return $query->whereColumn('quantity_in_stock', '<=', 'stock_alert_threshold');
    }

    public function scopeOutOfStock($query)
    {
        return $query->where('quantity_in_stock', '<=', 0);
    }

    public function scopeByType($query, $type)
    {
        return $query->where('type', $type);
    }

    public function scopePhones($query)
    {
        return $query->where('type', 'phone');
    }

    public function scopeAccessories($query)
    {
        return $query->where('type', 'accessory');
    }

    public function scopeSpareParts($query)
    {
        return $query->where('type', 'spare_part');
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('name', 'like', "%{$search}%")
              ->orWhere('sku', 'like', "%{$search}%")
              ->orWhere('brand', 'like', "%{$search}%")
              ->orWhere('model', 'like', "%{$search}%");
        });
    }

    // Accessors
    public function getIsLowStockAttribute(): bool
    {
        return $this->quantity_in_stock <= $this->stock_alert_threshold;
    }

    public function getProfitMarginAttribute(): float
    {
        if ($this->purchase_price <= 0) {
            return 0;
        }
        return (($this->normal_price - $this->purchase_price) / $this->purchase_price) * 100;
    }

    public function getResellerPriceOrDefaultAttribute(): float
    {
        return (float) ($this->reseller_price ?? $this->normal_price);
    }

    public function hasStock(int $quantity = 1): bool
    {
        return $this->quantity_in_stock >= $quantity;
    }

    /**
     * Sortie de stock atomique : la base ne décrémente que s'il en reste assez.
     * Deux caisses qui vendent le dernier article en même temps : la seconde
     * échoue (et sa transaction est annulée) au lieu de passer le stock à -1.
     *
     * @throws \App\Exceptions\InsufficientStockException
     */
    public function decrementStock(int $quantity): void
    {
        $updated = static::withoutGlobalScopes()
            ->whereKey($this->getKey())
            ->where('quantity_in_stock', '>=', $quantity)
            ->decrement('quantity_in_stock', $quantity);

        $current = (int) static::withoutGlobalScopes()->whereKey($this->getKey())->value('quantity_in_stock');
        $this->setAttribute('quantity_in_stock', $current);

        if ($updated === 0) {
            $this->syncOriginalAttribute('quantity_in_stock');
            throw \App\Exceptions\InsufficientStockException::forProduct($this->name, $current);
        }

        // Comme l'ancien $this->decrement() : ProductObserver::updated envoie l'alerte stock bas.
        $this->fireModelEvent('updated', false);
        $this->syncOriginalAttribute('quantity_in_stock');
    }

    public function incrementStock(int $quantity): void
    {
        $this->increment('quantity_in_stock', $quantity);
    }

    public function getTotalRevenueAttribute(): float
    {
        return $this->saleItems()->sum('total_price');
    }
}

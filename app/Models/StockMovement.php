<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Modèle pour l'historique des mouvements de stock
 */
class StockMovement extends Model
{
    use HasFactory, BelongsToShop;

    const TYPE_ENTRY = 'entry';
    const TYPE_EXIT = 'exit';
    const TYPE_ADJUSTMENT = 'adjustment';
    const TYPE_REPAIR_USAGE = 'repair_usage';
    const TYPE_INVENTORY = 'inventory';
    const TYPE_TRANSFER_IN = 'transfer_in';
    const TYPE_TRANSFER_OUT = 'transfer_out';
    const TYPE_PURCHASE = 'purchase';
    const TYPE_SALE = 'sale';
    const TYPE_SALE_CANCEL = 'sale_cancel';
    const TYPE_REPAIR_CANCEL = 'repair_cancel';
    const TYPE_RETURN = 'return';
    const TYPE_LOSS = 'loss';

    protected $fillable = [
        'shop_id',
        'product_id',
        'user_id',
        'type',
        'quantity',
        'quantity_before',
        'quantity_after',
        'reference',
        'moveable_type',
        'moveable_id',
        'reason',
        'unit_cost',
        'notes',
        'reference_type',
        'reference_id',
    ];

    protected $casts = [
        'unit_cost' => 'decimal:2',
    ];

    // Relations
    protected static function booted(): void
    {
        // Prix d'achat du moment sur chaque mouvement, sauf s'il est fourni
        // (prix payé à la réception, prix de la pièce en réparation…).
        static::creating(function (self $movement): void {
            if ($movement->unit_cost === null && $movement->product_id) {
                $movement->unit_cost = Product::withoutGlobalScopes()->withTrashed()
                    ->whereKey($movement->product_id)->value('purchase_price');
            }
        });
    }

    public function product()
    {
        // Un produit supprimé garde son historique : on le lit quand même
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function moveable(): MorphTo
    {
        return $this->morphTo();
    }

    // Accessors
    /** Types proposés dans le filtre du journal (libellés communs à la liste, au CSV et au PDF). */
    public const FILTER_LABELS = [
        self::TYPE_PURCHASE => 'Achat fournisseur', self::TYPE_SALE => 'Vente', self::TYPE_SALE_CANCEL => 'Annulation vente',
        self::TYPE_RETURN => 'Retour client', self::TYPE_ADJUSTMENT => 'Ajustement', self::TYPE_INVENTORY => 'Ajustement inventaire',
        self::TYPE_TRANSFER_IN => 'Transfert entrant', self::TYPE_TRANSFER_OUT => 'Transfert sortant',
        self::TYPE_ENTRY => 'Entrée', self::TYPE_EXIT => 'Sortie (hors vente)', self::TYPE_REPAIR_USAGE => 'Utilisation réparation',
        self::TYPE_REPAIR_CANCEL => 'Annulation réparation', self::TYPE_LOSS => 'Perte/Casse',
    ];

    public function getTypeLabelAttribute(): string
    {
        // Les ventes sont enregistrées en « sortie » rattachée à la vente
        if ($this->type === self::TYPE_EXIT && $this->moveable_type === Sale::class) {
            return 'Vente';
        }

        return match($this->type) {
            self::TYPE_ENTRY => 'Entrée',
            self::TYPE_EXIT => 'Sortie',
            self::TYPE_ADJUSTMENT => 'Ajustement',
            self::TYPE_REPAIR_USAGE => 'Utilisation réparation',
            self::TYPE_INVENTORY => 'Ajustement inventaire',
            self::TYPE_TRANSFER_IN => 'Transfert entrant',
            self::TYPE_TRANSFER_OUT => 'Transfert sortant',
            self::TYPE_PURCHASE => 'Achat fournisseur',
            self::TYPE_SALE => 'Vente',
            self::TYPE_SALE_CANCEL => 'Annulation vente',
            self::TYPE_REPAIR_CANCEL => 'Annulation réparation',
            self::TYPE_RETURN => 'Retour client',
            self::TYPE_LOSS => 'Perte/Casse',
            default => 'Inconnu',
        };
    }

    /** Motif lisible : les codes écrits par l'application sont traduits, le texte saisi reste tel quel. */
    public function getReasonLabelAttribute(): string
    {
        return match ($this->reason) {
            'sale_cancelled'  => 'Annulation de vente',
            'sale_edited'     => 'Modification de vente',
            'sav_replacement' => 'Remplacement S.A.V',
            default           => (string) $this->reason,
        };
    }

    public function getTypeColorAttribute(): string
    {
        return match($this->type) {
            self::TYPE_ENTRY => 'success',
            self::TYPE_EXIT => 'danger',
            self::TYPE_ADJUSTMENT => 'warning',
            self::TYPE_REPAIR_USAGE => 'info',
            self::TYPE_INVENTORY => 'purple',
            self::TYPE_TRANSFER_IN => 'success',
            self::TYPE_TRANSFER_OUT => 'warning',
            self::TYPE_PURCHASE => 'primary',
            self::TYPE_SALE => 'danger',
            self::TYPE_SALE_CANCEL => 'secondary',
            self::TYPE_REPAIR_CANCEL => 'warning',
            self::TYPE_RETURN => 'info',
            self::TYPE_LOSS => 'dark',
            default => 'secondary',
        };
    }

    // Scopes
    public function scopeEntries($query)
    {
        return $query->where('type', self::TYPE_ENTRY);
    }

    public function scopeExits($query)
    {
        return $query->where('type', self::TYPE_EXIT);
    }

    public function scopeForProduct($query, $productId)
    {
        return $query->where('product_id', $productId);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('created_at', today());
    }

    // Méthodes statiques
    public static function recordEntry(Product $product, User $user, int $quantity, ?string $reason = null): self
    {
        $shopId = $product->shop_id ?? auth()->user()?->shop_id;
        if ($shopId === null) {
            throw new \RuntimeException("shop_id introuvable pour StockMovement::recordEntry (product #{$product->id})");
        }

        $quantityBefore = $product->quantity_in_stock;
        $product->incrementStock($quantity);

        return self::create([
            'shop_id'         => $shopId,
            'product_id'      => $product->id,
            'user_id'         => $user->id,
            'type'            => self::TYPE_ENTRY,
            'quantity'        => $quantity,
            'quantity_before' => $quantityBefore,
            'quantity_after'  => $product->quantity_in_stock,
            'reason'          => $reason,
        ]);
    }

    public static function recordExit(Product $product, ?User $user, int $quantity, $moveable = null, ?string $reason = null): self
    {
        $shopId = $product->shop_id ?? auth()->user()?->shop_id;
        if ($shopId === null) {
            throw new \RuntimeException("shop_id introuvable pour StockMovement::recordExit (product #{$product->id})");
        }

        $product->decrementStock($quantity);

        return self::create([
            'shop_id'         => $shopId,
            'product_id'      => $product->id,
            'user_id'         => $user?->id ?? auth()->id(),
            'type'            => self::TYPE_EXIT,
            'quantity'        => -$quantity,
            'quantity_before' => $product->quantity_in_stock + $quantity, // valeur réelle, relue après la sortie atomique
            'quantity_after'  => $product->quantity_in_stock,
            'unit_cost'       => $product->purchase_price,
            'moveable_type'   => $moveable ? get_class($moveable) : null,
            'moveable_id'     => $moveable?->id,
            'reason'          => $reason,
        ]);
    }

}

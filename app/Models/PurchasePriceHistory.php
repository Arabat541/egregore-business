<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un changement du prix d'achat d'un produit : ancien prix, nouveau prix, quand, qui, pourquoi.
 * Rempli par ProductObserver ; l'origine est posée par le service appelant.
 */
class PurchasePriceHistory extends Model
{
    public const SOURCE_CREATION       = 'creation';
    public const SOURCE_SUPPLIER_ORDER = 'supplier_order';
    public const SOURCE_STOCK_ENTRY    = 'stock_entry';
    public const SOURCE_PRODUCT_EDIT   = 'product_edit';
    public const SOURCE_BACKFILL       = 'backfill';

    protected $fillable = [
        'product_id', 'shop_id', 'old_price', 'new_price', 'source', 'reference', 'user_id', 'changed_at',
    ];

    protected $casts = [
        'old_price'  => 'decimal:2',
        'new_price'  => 'decimal:2',
        'changed_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

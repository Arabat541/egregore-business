<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\PurchasePriceHistory;
use App\Models\StockMovement;
use App\Models\SupplierOrder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reprise de l'historique du prix d'achat d'avant sa mise en place :
 * 1. une ligne par réception de commande fournisseur (prix payé, à la date de réception) ;
 * 2. le prix payé recopié sur les mouvements d'achat qui ne l'ont pas ;
 * 3. pour un produit réceptionné, le prix actuel en dernière ligne s'il diffère du dernier prix payé ;
 * 4. un prix de départ (prix actuel, à la création du produit) pour les produits sans historique.
 * Peut être relancée : rien n'est créé deux fois.
 */
class BackfillPurchasePriceHistoryCommand extends Command
{
    protected $signature = 'stock:backfill-price-history';
    protected $description = "Reprend l'historique du prix d'achat depuis les réceptions de commandes fournisseurs";

    public function handle(): int
    {
        [$receptions, $movements, $starts] = DB::transaction(function (): array {
            $receptions = 0;
            $movements  = 0;

            $items = DB::table('supplier_order_items as i')
                ->join('supplier_orders as o', 'o.id', '=', 'i.supplier_order_id')
                ->where('o.status', SupplierOrder::STATUS_RECEIVED)
                ->where('i.quantity_received', '>', 0)
                ->whereNotNull('i.product_id')
                ->whereNotNull('i.unit_price')
                ->orderBy('i.id')
                ->get(['i.product_id', 'i.unit_price', 'o.id as order_id', 'o.shop_id', 'o.reference', 'o.received_date', 'o.updated_at', 'o.user_id']);

            foreach ($items as $item) {
                $movement = StockMovement::withoutGlobalScopes()
                    ->where('type', StockMovement::TYPE_PURCHASE)
                    ->where('product_id', $item->product_id)
                    ->where('moveable_type', SupplierOrder::class)
                    ->where('moveable_id', $item->order_id)
                    ->first();

                if ($movement && $movement->unit_cost === null) {
                    StockMovement::withoutGlobalScopes()->whereKey($movement->id)->update(['unit_cost' => $item->unit_price]);
                    $movements++;
                }

                $changedAt = $movement?->created_at ?? $item->received_date ?? $item->updated_at;
                // Déjà repris, ou réception faite après la mise en place (ligne « commande fournisseur »).
                $exists = PurchasePriceHistory::where('product_id', $item->product_id)
                    ->whereIn('source', [PurchasePriceHistory::SOURCE_BACKFILL, PurchasePriceHistory::SOURCE_SUPPLIER_ORDER])
                    ->where('reference', $item->reference)
                    ->exists();
                if ($exists) {
                    continue;
                }

                PurchasePriceHistory::create([
                    'product_id' => $item->product_id,
                    'shop_id'    => $item->shop_id,
                    'new_price'  => $item->unit_price,
                    'source'     => PurchasePriceHistory::SOURCE_BACKFILL,
                    'reference'  => $item->reference,
                    'user_id'    => $item->user_id,
                    'changed_at' => $changedAt,
                ]);
                $receptions++;
            }

            // Le prix actuel (coût moyen) termine l'historique s'il diffère du dernier prix payé :
            // c'est le prix en vigueur depuis, pour valoriser le stock.
            foreach ($items->pluck('product_id')->unique() as $productId) {
                $current = Product::withoutGlobalScopes()->withTrashed()->find($productId);
                $last    = PurchasePriceHistory::where('product_id', $productId)->orderByDesc('changed_at')->orderByDesc('id')->first();
                if ($current && $last && (float) $last->new_price !== (float) $current->purchase_price) {
                    PurchasePriceHistory::create([
                        'product_id' => $productId,
                        'shop_id'    => $current->shop_id,
                        'old_price'  => $last->new_price,
                        'new_price'  => (float) $current->purchase_price,
                        'source'     => PurchasePriceHistory::SOURCE_BACKFILL,
                        'changed_at' => now(),
                    ]);
                    $receptions++;
                }
            }

            $starts = 0;
            Product::withoutGlobalScopes()->withTrashed()
                ->whereNotIn('id', PurchasePriceHistory::select('product_id'))
                ->orderBy('id')
                ->each(function (Product $product) use (&$starts): void {
                    PurchasePriceHistory::create([
                        'product_id' => $product->id,
                        'shop_id'    => $product->shop_id,
                        'new_price'  => (float) ($product->purchase_price ?? 0),
                        'source'     => PurchasePriceHistory::SOURCE_BACKFILL,
                        'changed_at' => $product->created_at ?? now(),
                    ]);
                    $starts++;
                });

            return [$receptions, $movements, $starts];
        });

        $this->info("Réceptions reprises : {$receptions}");
        $this->info("Mouvements d'achat complétés : {$movements}");
        $this->info("Prix de départ créés : {$starts}");

        return self::SUCCESS;
    }
}

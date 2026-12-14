<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Product\ProductHasStockException;
use App\Exceptions\Product\ProductInUseException;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\SupplierPriceHistory;
use App\Models\SupplierProductPrice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ProductService
{
    /**
     * @param  array<string,mixed>  $validated  Champs validés du formulaire produit
     *                                          (hors image/char_keys/char_values/supplier_*)
     */
    public function create(array $validated, ?UploadedFile $image, User $user): Product
    {
        $productData = collect($validated)
            ->except(['supplier_id', 'supplier_price', 'supplier_lead_time', 'image', 'char_keys', 'char_values'])
            ->toArray();

        if ($image) {
            $productData['image'] = $image->store('products', 'public');
        }

        if (!empty($validated['char_keys'])) {
            $productData['characteristics'] = $this->buildCharacteristics($validated['char_keys'], $validated['char_values'] ?? []);
        }

        $product = Product::create($productData);

        if ($product->quantity_in_stock > 0) {
            StockMovement::create([
                'shop_id'         => $product->shop_id,
                'product_id'      => $product->id,
                'user_id'         => $user->id,
                'type'            => StockMovement::TYPE_ENTRY,
                'quantity'        => $product->quantity_in_stock,
                'quantity_before' => 0,
                'quantity_after'  => $product->quantity_in_stock,
                'reason'          => 'Stock initial',
            ]);
        }

        if (!empty($validated['supplier_id'])) {
            $supplierPrice = $validated['supplier_price'] ?: $product->purchase_price;

            SupplierProductPrice::create([
                'supplier_id'      => $validated['supplier_id'],
                'product_id'       => $product->id,
                'unit_price'       => $supplierPrice,
                'lead_time_days'   => $validated['supplier_lead_time'] ?? null,
                'price_updated_at' => now(),
            ]);

            SupplierPriceHistory::create([
                'supplier_id'  => $validated['supplier_id'],
                'product_id'   => $product->id,
                'unit_price'   => $supplierPrice,
                'recorded_by'  => $user->id,
                'notes'        => 'Prix initial à la création du produit',
                'recorded_at'  => now(),
            ]);
        }

        ActivityLog::log('create', $product, null, $product->toArray(), "Création produit: {$product->name}");

        return $product;
    }

    /**
     * @param  array<string,mixed>  $validated
     */
    public function update(Product $product, array $validated, ?UploadedFile $image): Product
    {
        $updateData = collect($validated)->except(['image', 'char_keys', 'char_values'])->toArray();

        if ($image) {
            if ($product->image) {
                Storage::disk('public')->delete($product->image);
            }
            $updateData['image'] = $image->store('products', 'public');
        }

        if (array_key_exists('char_keys', $validated)) {
            $updateData['characteristics'] = $this->buildCharacteristics($validated['char_keys'] ?? [], $validated['char_values'] ?? []);
        }

        $oldValues = $product->toArray();
        $product->update($updateData);

        ActivityLog::log('update', $product, $oldValues, $product->toArray(), "Modification produit: {$product->name}");

        return $product;
    }

    /**
     * @throws ProductInUseException si le produit a des ventes ou réparations liées
     * @throws ProductHasStockException si le produit a encore du stock
     */
    public function delete(Product $product): void
    {
        if ($product->saleItems()->exists() || $product->repairParts()->exists()) {
            throw new ProductInUseException();
        }

        if ((int) $product->quantity_in_stock > 0) {
            throw ProductHasStockException::forQuantity((int) $product->quantity_in_stock);
        }

        ActivityLog::log('delete', $product, $product->toArray(), null, "Suppression produit: {$product->name}");

        // Libérer le SKU pour permettre sa réutilisation par un futur produit.
        if ($product->sku) {
            $product->sku = $product->sku . '_DEL_' . $product->id . '_' . time();
            $product->saveQuietly();
        }

        $product->delete();
    }

    /**
     * @param  array{quantity:int, unit_price?:?float, supplier_id?:?int, reference?:?string, notes?:?string}  $validated
     */
    public function addStockEntry(Product $product, array $validated, User $user): void
    {
        $reason = $validated['notes'] ?? 'Réapprovisionnement';
        if (!empty($validated['reference'])) {
            $reason = "Réf: {$validated['reference']} - " . $reason;
        }

        $unitPrice = (float) ($validated['unit_price'] ?? $product->purchase_price);
        if (isset($validated['unit_price']) && $validated['unit_price'] != $product->purchase_price) {
            $product->priceChangeSource    = \App\Models\PurchasePriceHistory::SOURCE_STOCK_ENTRY;
            $product->priceChangeReference = $validated['reference'] ?? null;
            $product->update(['purchase_price' => $validated['unit_price']]);
        }

        StockMovement::recordEntry($product, $user, (int) $validated['quantity'], $reason);

        if (!empty($validated['supplier_id'])) {
            $existingPrice = SupplierProductPrice::where('supplier_id', $validated['supplier_id'])
                ->where('product_id', $product->id)
                ->first();

            if ($existingPrice) {
                if ($existingPrice->unit_price != $unitPrice) {
                    $existingPrice->updatePrice($unitPrice, null, $user->id, $reason);
                }
            } else {
                SupplierProductPrice::create([
                    'supplier_id'      => $validated['supplier_id'],
                    'product_id'       => $product->id,
                    'unit_price'       => $unitPrice,
                    'price_updated_at' => now(),
                ]);

                SupplierPriceHistory::create([
                    'supplier_id' => $validated['supplier_id'],
                    'product_id'  => $product->id,
                    'unit_price'  => $unitPrice,
                    'recorded_by' => $user->id,
                    'notes'       => $reason,
                    'recorded_at' => now(),
                ]);
            }
        }

        ActivityLog::log('stock_entry', $product, null, [
            'quantity'    => $validated['quantity'],
            'new_stock'   => $product->fresh()->quantity_in_stock,
            'supplier_id' => $validated['supplier_id'] ?? null,
        ], "Entrée stock: {$validated['quantity']} x {$product->name}");
    }

    /**
     * Correction manuelle de stock (add/remove/set) avec traçabilité complète.
     * $adjustmentType est déjà validé en amont (Request::validate 'in:add,remove,set').
     */
    public function adjustStock(Product $product, int $shopId, string $adjustmentType, int $quantity, string $reason, User $user): StockMovement
    {
        if (!in_array($adjustmentType, ['add', 'remove', 'set'], true)) {
            throw new \InvalidArgumentException("Type d'ajustement invalide : {$adjustmentType}");
        }

        return DB::transaction(function () use ($product, $shopId, $adjustmentType, $quantity, $reason, $user): StockMovement {
            // Verrou + relecture : une vente passée entre l'affichage du formulaire
            // et l'enregistrement ne doit pas être effacée du stock.
            Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->first();
            $product->refresh();
            $currentStock = (int) $product->quantity_in_stock;

            $newStock = match ($adjustmentType) {
                'add'    => $currentStock + $quantity,
                'remove' => max(0, $currentStock - $quantity),
                'set'    => $quantity,
            };
            $movementQuantity = $newStock - $currentStock; // retrait plafonné : le mouvement trace ce qui a vraiment bougé

            $movement = StockMovement::create([
                'shop_id'         => $shopId,
                'product_id'      => $product->id,
                'user_id'         => $user->id,
                'type'            => StockMovement::TYPE_ADJUSTMENT,
                'quantity'        => $movementQuantity,
                'quantity_before' => $currentStock,
                'quantity_after'  => $newStock,
                'reference'       => 'ADJ-' . strtoupper(uniqid()),
                'reason'          => $reason,
            ]);

            $product->update(['quantity_in_stock' => $newStock]);

            return $movement;
        });
    }

    /**
     * @param  string[]  $keys
     * @param  string[]  $values
     * @return array<string,string>|null
     */
    private function buildCharacteristics(array $keys, array $values): ?array
    {
        // (string) cast : ConvertEmptyStringsToNull transforme les champs vides
        // en null avant validation — une ligne caractéristique laissée vide dans
        // le formulaire (clé ou valeur) ne doit pas faire planter trim().
        $characteristics = [];
        foreach ($keys as $i => $key) {
            $key   = trim((string) $key);
            $value = trim((string) ($values[$i] ?? ''));
            if ($key !== '' && $value !== '') {
                $characteristics[$key] = $value;
            }
        }

        return !empty($characteristics) ? $characteristics : null;
    }
}

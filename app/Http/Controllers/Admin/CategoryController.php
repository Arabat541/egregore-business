<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gestion des catégories - Admin uniquement
 * Les catégories peuvent être globales ou spécifiques à une boutique
 */
class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $shopId = $request->get('shop_id');
        $shops = Shop::active()->orderBy('name')->get();

        $query = Category::with('parent', 'shop')
            ->withCount('children')
            // Produits supprimés compris : ils empêchent la suppression (voir destroy)
            ->withCount(['products as all_products_count' => fn($q) => $q->withTrashed()])
            ->ordered();

        if ($shopId === 'global') {
            $query->global();
        } elseif ($shopId) {
            // Les produits d'une boutique utilisent aussi des catégories d'autres boutiques :
            // on montre celles de la boutique, les globales et toutes celles que ses produits utilisent.
            $query->where(fn($q) => $q->forShop($shopId)
                ->orWhereIn('id', Product::where('shop_id', $shopId)->select('category_id')));
        }

        $categories = $query->paginate(20)->withQueryString();

        // Nombre de produits (non supprimés) par catégorie et par boutique
        $countsByShop = DB::table('products')
            ->whereNull('deleted_at')
            ->whereIn('category_id', $categories->pluck('id'))
            ->selectRaw('category_id, shop_id, count(*) as n')
            ->groupBy('category_id', 'shop_id')
            ->get()
            ->groupBy('category_id');
        $shopCodes = Shop::pluck('code', 'id');

        return view('admin.categories.index', compact('categories', 'shops', 'shopId', 'countsByShop', 'shopCodes'));
    }

    /** Règles communes ; le nom est unique dans toute l'application, accents et majuscules ignorés. */
    private function validated(Request $request, ?Category $category = null): array
    {
        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                // Toutes boutiques confondues : les fiches produit proposent toutes les catégories,
                // deux « ÉCRAN » / « ECRAN » y apparaîtraient côte à côte.
                function (string $attribute, mixed $value, \Closure $fail) use ($category): void {
                    $twin = Category::with('shop')
                        ->where('slug', Str::slug((string) $value))
                        ->when($category, fn($q) => $q->whereKeyNot($category->id))
                        ->first();
                    if ($twin) {
                        $where = $twin->shop_id ? $twin->shop?->name : 'toutes les boutiques';
                        $fail("Une catégorie « {$twin->name} » existe déjà ({$where}).");
                    }
                },
            ],
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:categories,id',
            'sort_order' => 'integer|min:0',
            'shop_id' => 'nullable|exists:shops,id',
            'is_global' => 'boolean',
        ]);

        // Case décochée = absente de la requête : la catégorie est inactive
        $validated['is_active'] = $request->boolean('is_active');
        $validated['slug'] = Str::slug($validated['name']);

        // Si pas de shop_id, c'est une catégorie globale
        if (empty($validated['shop_id'])) {
            $validated['is_global'] = true;
            $validated['shop_id'] = null;
        } else {
            $validated['is_global'] = $request->boolean('is_global');
        }

        return $validated;
    }

    public function store(Request $request)
    {
        $category = Category::create($this->validated($request));

        ActivityLog::log('create', $category, null, $category->toArray(), "Création catégorie: {$category->name}");

        return redirect()->route('admin.categories.index')
            ->with('success', 'Catégorie créée avec succès.');
    }

    public function update(Request $request, Category $category)
    {
        $validated = $this->validated($request, $category);

        // Empêcher de se mettre soi-même comme parent
        if (($validated['parent_id'] ?? null) == $category->id) {
            return back()->with('error', 'Une catégorie ne peut pas être son propre parent.');
        }

        $oldValues = $category->toArray();
        $category->update($validated);

        ActivityLog::log('update', $category, $oldValues, $category->toArray(), "Modification catégorie: {$category->name}");

        return redirect()->route('admin.categories.index')
            ->with('success', 'Catégorie mise à jour avec succès.');
    }

    public function destroy(Category $category)
    {
        // Produits supprimés compris : la base efface en cascade les produits d'une catégorie
        // supprimée, avec leurs lignes de vente et leurs mouvements de stock.
        if ($category->products()->withTrashed()->exists()) {
            return back()->with('error', 'Impossible de supprimer cette catégorie : elle contient des produits (y compris des produits supprimés, dont l\'historique des ventes serait effacé). Désactivez-la plutôt.');
        }

        if ($category->children()->exists()) {
            return back()->with('error', 'Impossible de supprimer cette catégorie car elle a des sous-catégories.');
        }

        ActivityLog::log('delete', $category, $category->toArray(), null, "Suppression catégorie: {$category->name}");

        $category->delete();

        return redirect()->route('admin.categories.index')
            ->with('success', 'Catégorie supprimée avec succès.');
    }
}

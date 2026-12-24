<?php

use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ResellerController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SecurityController;
use App\Http\Controllers\Admin\CashRegisterController as AdminCashRegisterController;
use App\Http\Controllers\Admin\MaintenanceController;
use App\Http\Controllers\Admin\ShopController;
use App\Http\Controllers\Cashier\DashboardController as CashierDashboardController;
use App\Http\Controllers\Cashier\CashRegisterController;
use App\Http\Controllers\Cashier\SaleController;
use App\Http\Controllers\Cashier\RepairController as CashierRepairController;
use App\Http\Controllers\Cashier\CustomerController;
use App\Http\Controllers\Cashier\ResellerPaymentController;
use App\Http\Controllers\Cashier\PendingSaleController;
use App\Http\Controllers\Technician\DashboardController as TechnicianDashboardController;
use App\Http\Controllers\Technician\RepairController as TechnicianRepairController;
use App\Http\Controllers\SavController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes - EGREGORE BUSINESS CRM
|--------------------------------------------------------------------------
*/

// Page d'accueil - Storefront (boutique en ligne)
Route::get('/', [\App\Http\Controllers\Storefront\StorefrontController::class, 'home'])->name('storefront.home');

// ==================== AUTHENTICATION ====================
Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/connexion', [LoginController::class, 'login']);
});

Route::post('/logout', [LoginController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

// Redirection dashboard selon rôle
Route::get('/dashboard', function () {
    /** @var \App\Models\User $user */
    $user = Auth::user();
    if ($user->hasRole('admin')) {
        return redirect()->route('admin.dashboard');
    } elseif ($user->hasRole('caissiere')) {
        return redirect()->route('cashier.dashboard');
    } elseif ($user->hasRole('technicien')) {
        return redirect()->route('technician.dashboard');
    }
    return redirect('/');
})->middleware('auth')->name('dashboard');

// ==================== PORTAIL RÉPARATEUR (Accès public par téléphone) ====================
Route::prefix('mon-espace')->name('reseller-portal.')->group(function () {
    Route::get('/',         [App\Http\Controllers\ResellerPortalController::class, 'index'])->name('index');
    Route::get('/acces/{token}', [App\Http\Controllers\ResellerPortalController::class, 'access'])
        ->middleware('throttle:10,1')
        ->name('access');
    Route::get('/tableau-de-bord', [App\Http\Controllers\ResellerPortalController::class, 'dashboard'])->name('dashboard');
    Route::post('/deconnexion', [App\Http\Controllers\ResellerPortalController::class, 'logout'])->name('logout');
});

// ==================== ROUTES PUBLIQUES (Accessibles par QR Code) ====================
// Limitées en débit : les numéros se suivent, on freine leur énumération.
Route::middleware('throttle:30,1')->group(function () {
    Route::prefix('track')->name('track.')->group(function () {
        // Suivi de réparation par numéro (saisi par le client) : statut seulement
        Route::get('/repair/{ticket}', [App\Http\Controllers\PublicTrackingController::class, 'repair'])
            ->name('repair');

        // Suivi de réparation complet (QR code avec jeton secret)
        Route::get('/reparation/{token}', [App\Http\Controllers\PublicTrackingController::class, 'repairByToken'])
            ->name('repair-token');

        // Reçu de vente complet (QR code avec jeton secret)
        Route::get('/recu/{token}', [App\Http\Controllers\PublicTrackingController::class, 'receipt'])
            ->name('receipt');

        // Reçu par numéro (anciens QR codes) : identité masquée
        Route::get('/sale/{invoice}', [App\Http\Controllers\PublicTrackingController::class, 'sale'])
            ->name('sale');
    });

    // Alias pour compatibilité
    Route::get('/repair/track/{ticket}', [App\Http\Controllers\PublicTrackingController::class, 'repair'])
        ->name('repair.track');
    Route::get('/sale/receipt/{invoice}', [App\Http\Controllers\PublicTrackingController::class, 'sale'])
        ->name('sale.receipt');
});

// ==================== BOUTIQUE EN LIGNE (Storefront) ====================
Route::name('storefront.')->group(function () {
    // Home déjà défini comme route '/' ci-dessus
    Route::get('/catalogue', [\App\Http\Controllers\Storefront\StorefrontController::class, 'catalog'])->name('catalog');
    Route::get('/produit/{id}', [\App\Http\Controllers\Storefront\StorefrontController::class, 'product'])->name('product');

    // Panier
    Route::get('/panier', [\App\Http\Controllers\Storefront\CartController::class, 'index'])->name('cart');
    Route::post('/panier/ajouter', [\App\Http\Controllers\Storefront\CartController::class, 'add'])->name('cart.add');
    Route::patch('/panier/modifier', [\App\Http\Controllers\Storefront\CartController::class, 'update'])->name('cart.update');
    Route::delete('/panier/supprimer', [\App\Http\Controllers\Storefront\CartController::class, 'remove'])->name('cart.remove');
    Route::delete('/panier/vider', [\App\Http\Controllers\Storefront\CartController::class, 'clear'])->name('cart.clear');

    // Commande
    Route::get('/commande', [\App\Http\Controllers\Storefront\CheckoutController::class, 'index'])->name('checkout');
    // Une commande retire le stock tout de suite, sans paiement : 5 par minute et par IP,
    // sinon un script peut vider le stock et bloquer les ventes en boutique.
    Route::post('/commande', [\App\Http\Controllers\Storefront\CheckoutController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('checkout.store');
    Route::get('/commande/confirmation/{token}', [\App\Http\Controllers\Storefront\CheckoutController::class, 'confirmation'])->name('order.confirmation');

    // Suivi commande
    Route::get('/suivi', [\App\Http\Controllers\Storefront\CheckoutController::class, 'track'])->name('track');
    Route::post('/suivi', [\App\Http\Controllers\Storefront\CheckoutController::class, 'trackOrder'])
        ->middleware('throttle:order-tracking') // voir AppServiceProvider : par commande et par IP
        ->name('track.search');
});

// ==================== 2FA Google Authenticator (accessible sans être connecté) ==
Route::prefix('2fa')->name('2fa.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Auth\TwoFactorController::class, 'show'])->name('show');
    // Rate limiting : 5 tentatives par minute par IP
    Route::post('/', [\App\Http\Controllers\Auth\TwoFactorController::class, 'verify'])
        ->middleware('throttle:5,1')
        ->name('verify');
});

// ==================== RECHERCHE GLOBALE (Ctrl+K) ====================
Route::get('/search', [\App\Http\Controllers\GlobalSearchController::class, '__invoke'])
    ->middleware('auth')
    ->name('global.search');

// ==================== PROFILE (Tous les utilisateurs connectés) ====================
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    // 2FA Google Authenticator : configuration et désactivation
    Route::get('/profile/2fa/setup', [ProfileController::class, 'setup2fa'])->name('profile.2fa.setup');
    Route::post('/profile/2fa/confirm', [ProfileController::class, 'confirm2fa'])->name('profile.2fa.confirm');
    Route::post('/profile/2fa/disable', [ProfileController::class, 'disable2fa'])->name('profile.2fa.disable');
});

// ==================== NOTIFICATIONS (Tous les utilisateurs connectés) ====================
Route::prefix('notifications')
    ->name('notifications.')
    ->middleware('auth')
    ->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::get('/latest', [NotificationController::class, 'latest'])->name('latest');
        Route::get('/check', [NotificationController::class, 'check'])->name('check');
        Route::post('/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('mark-all-read');
        Route::post('/clear-read', [NotificationController::class, 'clearRead'])->name('clear-read');
        Route::post('/{notification}/read', [NotificationController::class, 'markAsRead'])->name('mark-read');
        Route::delete('/{notification}', [NotificationController::class, 'destroy'])->name('destroy');
    });

// ==================== S.A.V ROUTES (Admin et Caissière) ====================
Route::prefix('sav')
    ->name('sav.')
    ->middleware(['auth', 'role:admin|caissiere'])
    ->group(function () {
        // Consultation (pas besoin de caisse ouverte)
        Route::get('/', [SavController::class, 'index'])->name('index');
        Route::get('/dashboard', [SavController::class, 'dashboard'])->name('dashboard');
        Route::get('/pdf', [SavController::class, 'listPdf'])->name('pdf');
        Route::get('/search-sale', [SavController::class, 'searchSale'])->name('search-sale');
        Route::get('/search-repair', [SavController::class, 'searchRepair'])->name('search-repair');
        
        // Opérations SAV (nécessitent une caisse ouverte pour la caissière)
        Route::middleware(['cash.open'])->group(function () {
            Route::get('/create', [SavController::class, 'create'])->name('create');
            Route::post('/', [SavController::class, 'store'])->name('store');
            Route::put('/{sav}/status', [SavController::class, 'updateStatus'])->name('update-status');
            Route::put('/{sav}/assign', [SavController::class, 'assign'])->name('assign');
            Route::post('/{sav}/comment', [SavController::class, 'addComment'])->name('add-comment');
            // Retour en stock
            Route::get('/{ticket}/stock-return', [SavController::class, 'stockReturnForm'])->name('stock-return');
            Route::post('/{ticket}/stock-return', [SavController::class, 'processStockReturn'])->name('process-stock-return');
            Route::delete('/{ticket}/cancel-stock-return', [SavController::class, 'cancelStockReturn'])->name('cancel-stock-return');
            // Remplacement de pièce (SAV réparation)
            Route::get('/{ticket}/replace-part', [SavController::class, 'replacePartForm'])->name('replace-part');
            Route::post('/{ticket}/replace-part', [SavController::class, 'processReplacePart'])->name('process-replace-part');
        });
        
        // Route show en dernier (wildcard)
        Route::get('/{sav}', [SavController::class, 'show'])->name('show');
    });

// ==================== ADMIN ROUTES ====================
Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', 'role:admin'])
    ->group(function () {

        // Dashboard
        Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

        // Gestion des boutiques (Multi-tenant)
        Route::get('/shops/dashboard', [ShopController::class, 'dashboard'])->name('shops.dashboard');
        Route::resource('shops', ShopController::class);
        Route::post('/shops/{shop}/assign-user', [ShopController::class, 'assignUser'])->name('shops.assign-user');
        Route::post('/shops/{shop}/toggle-status', [ShopController::class, 'toggleStatus'])->name('shops.toggle-status');

        // Commandes en ligne
        Route::get('/online-orders', [\App\Http\Controllers\Admin\OnlineOrderController::class, 'index'])->name('online-orders.index');
        Route::get('/online-orders/{onlineOrder}', [\App\Http\Controllers\Admin\OnlineOrderController::class, 'show'])->name('online-orders.show');
        Route::patch('/online-orders/{onlineOrder}/status', [\App\Http\Controllers\Admin\OnlineOrderController::class, 'updateStatus'])->name('online-orders.update-status');
        Route::patch('/online-orders/{onlineOrder}/payment', [\App\Http\Controllers\Admin\OnlineOrderController::class, 'updatePayment'])->name('online-orders.update-payment');
        Route::patch('/online-orders/{onlineOrder}/note', [\App\Http\Controllers\Admin\OnlineOrderController::class, 'addNote'])->name('online-orders.add-note');

        // Gestion des dépenses
        Route::get('/expenses', [\App\Http\Controllers\Admin\ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/expenses/dashboard', [\App\Http\Controllers\Admin\ExpenseController::class, 'dashboard'])->name('expenses.dashboard');
        Route::get('/expenses/categories', [\App\Http\Controllers\Admin\ExpenseController::class, 'categories'])->name('expenses.categories');
        Route::put('/expenses/categories/{category}', [\App\Http\Controllers\Admin\ExpenseController::class, 'updateCategory'])->name('expenses.categories.update');
        Route::get('/expenses/export', [\App\Http\Controllers\Admin\ExpenseController::class, 'export'])->name('expenses.export');
        // Avant /expenses/{expense}, sinon « pdf » est pris pour un numéro de dépense (404).
        Route::get('/expenses/pdf', [\App\Http\Controllers\Admin\ExpenseController::class, 'exportPdf'])->name('expenses.pdf');
        Route::get('/expenses/{expense}', [\App\Http\Controllers\Admin\ExpenseController::class, 'show'])->name('expenses.show');
        Route::post('/expenses/{expense}/approve', [\App\Http\Controllers\Admin\ExpenseController::class, 'approve'])->name('expenses.approve');
        Route::post('/expenses/{expense}/reject', [\App\Http\Controllers\Admin\ExpenseController::class, 'reject'])->name('expenses.reject');

        // Gestion des utilisateurs
        Route::resource('users', UserController::class)->except(['show']);
        Route::post('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('users.toggle-status');

        // Gestion des catégories
        Route::resource('categories', CategoryController::class)->except(['show', 'create', 'edit']);

        // Gestion des produits
        Route::resource('products', ProductController::class);
        Route::get('/products/{product}/stock-entry', [ProductController::class, 'stockEntry'])->name('products.stock-entry');
        Route::post('/products/{product}/stock-entry', [ProductController::class, 'storeStockEntry'])->name('products.store-stock-entry');
        Route::get('/products-low-stock', [ProductController::class, 'lowStock'])->name('products.low-stock');
        Route::get('/products-low-stock/pdf', [ProductController::class, 'lowStockPdf'])->name('products.low-stock-pdf');
        Route::post('/products/search', [ProductController::class, 'findBySearch'])->name('products.search');
        Route::get('/products-pdf', [ProductController::class, 'cataloguePdf'])->name('products.pdf');
        Route::get('/products-prices-pdf', [ProductController::class, 'exportPricesPdf'])->name('products.prices-pdf');

        // ==================== INVENTAIRE ====================
        Route::prefix('inventory')->name('inventory.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\InventoryController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Admin\InventoryController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Admin\InventoryController::class, 'store'])->name('store');
            Route::get('/{inventory}', [\App\Http\Controllers\Admin\InventoryController::class, 'show'])->name('show');
            Route::post('/{inventory}/complete', [\App\Http\Controllers\Admin\InventoryController::class, 'complete'])->name('complete');
            Route::post('/{inventory}/validate', [\App\Http\Controllers\Admin\InventoryController::class, 'validateInventory'])->name('validate');
            Route::post('/{inventory}/cancel', [\App\Http\Controllers\Admin\InventoryController::class, 'cancel'])->name('cancel');
            Route::post('/{inventory}/resume', [\App\Http\Controllers\Admin\InventoryController::class, 'resume'])->name('resume');
            Route::get('/{inventory}/report', [\App\Http\Controllers\Admin\InventoryController::class, 'report'])->name('report');
            Route::get('/{inventory}/print-list', [\App\Http\Controllers\Admin\InventoryController::class, 'printList'])->name('print-list');
            Route::post('/{inventory}/search', [\App\Http\Controllers\Admin\InventoryController::class, 'searchProduct'])->name('search');
            Route::get('/{inventory}/items/{item}', [\App\Http\Controllers\Admin\InventoryController::class, 'getItem'])->name('get-item')
                ->scopeBindings(); // la ligne doit appartenir à CET inventaire
            Route::put('/{inventory}/items/{item}', [\App\Http\Controllers\Admin\InventoryController::class, 'updateItem'])->name('update-item')
                ->scopeBindings();
        });

        // ==================== MOUVEMENTS DE STOCK ====================
        Route::prefix('stock-movements')->name('stock-movements.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\StockMovementController::class, 'index'])->name('index');
            Route::get('/export', [\App\Http\Controllers\Admin\StockMovementController::class, 'export'])->name('export');
            Route::get('/export-pdf', [\App\Http\Controllers\Admin\StockMovementController::class, 'exportPdf'])->name('export-pdf');
            Route::get('/adjustment', [\App\Http\Controllers\Admin\StockMovementController::class, 'createAdjustment'])->name('adjustment');
            Route::post('/adjustment', [\App\Http\Controllers\Admin\StockMovementController::class, 'storeAdjustment'])->name('adjustment.store');
            Route::get('/product/{product}', [\App\Http\Controllers\Admin\StockMovementController::class, 'productHistory'])->name('product-history');
            Route::get('/{stockMovement}', [\App\Http\Controllers\Admin\StockMovementController::class, 'show'])->name('show');
        });

        // ==================== TRANSFERTS INTER-BOUTIQUES ====================
        // Admin : consulte, envoie directement (stock parti tout de suite) et annule en secours ; les caissières expédient et réceptionnent.
        Route::prefix('stock-transfers')->name('stock-transfers.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\StockTransferController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Admin\StockTransferController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Admin\StockTransferController::class, 'store'])->name('store');
            Route::get('/shop/{shop}/products', [\App\Http\Controllers\Admin\StockTransferController::class, 'getShopProducts'])->name('shop-products');
            Route::get('/pdf', [\App\Http\Controllers\Admin\StockTransferController::class, 'pdf'])->name('pdf');
            Route::get('/{stockTransfer}/bon', [\App\Http\Controllers\Admin\StockTransferController::class, 'slip'])->name('slip');
            Route::get('/{stockTransfer}', [\App\Http\Controllers\Admin\StockTransferController::class, 'show'])->name('show');
            Route::post('/{stockTransfer}/cancel', [\App\Http\Controllers\Admin\StockTransferController::class, 'cancel'])->name('cancel');
        });

        // Gestion des revendeurs (paramétrage crédit)
        Route::resource('resellers', ResellerController::class);
        Route::put('/resellers/{reseller}/credit-limit', [ResellerController::class, 'updateCreditLimit'])->name('resellers.update-credit-limit');
        Route::post('/resellers/{reseller}/portal-link', [ResellerController::class, 'regeneratePortalLink'])->name('resellers.portal-link');
        Route::get('/resellers/{reseller}/statement', [ResellerController::class, 'accountStatement'])->name('resellers.statement');
        Route::get('/resellers/{reseller}/export-statement', [ResellerController::class, 'exportAccountStatement'])->name('resellers.export-statement');
        
        // Fidélité revendeurs
        Route::get('/resellers-debts-pdf', [ResellerController::class, 'debtsPdf'])->name('resellers.debts-pdf');
        Route::get('/resellers-loyalty', [ResellerController::class, 'loyaltyReport'])->name('resellers.loyalty');
        Route::get('/resellers-loyalty/pdf', [ResellerController::class, 'loyaltyPdf'])->name('resellers.loyalty-pdf');
        Route::post('/resellers-loyalty/pay-bonus', [ResellerController::class, 'payBonus'])->name('resellers.pay-bonus');
        Route::post('/resellers-loyalty/pay-all-bonuses', [ResellerController::class, 'payAllBonuses'])->name('resellers.pay-all-bonuses');
        Route::get('/resellers-merge', [ResellerController::class, 'mergePage'])->name('resellers.merge');
        Route::post('/resellers-merge', [ResellerController::class, 'merge'])->name('resellers.merge.process');

        // Gestion des fournisseurs et commandes
        Route::resource('suppliers', \App\Http\Controllers\Admin\SupplierController::class);
        Route::get('/suppliers-low-stock', [\App\Http\Controllers\Admin\SupplierController::class, 'lowStockProducts'])->name('suppliers.low-stock');
        Route::get('/suppliers-price-comparison', [\App\Http\Controllers\Admin\SupplierController::class, 'priceComparison'])->name('suppliers.price-comparison');
        Route::post('/suppliers-generate-order', [\App\Http\Controllers\Admin\SupplierController::class, 'generateOrderPdf'])->name('suppliers.generate-order');
        Route::post('/suppliers-store-price', [\App\Http\Controllers\Admin\SupplierController::class, 'storePrice'])->name('suppliers.store-price');
        Route::get('/products/{product}/supplier-prices', [\App\Http\Controllers\Admin\SupplierController::class, 'productPrices'])->name('products.supplier-prices');
        Route::get('/supplier-orders', [\App\Http\Controllers\Admin\SupplierController::class, 'orders'])->name('suppliers.orders');
        Route::get('/supplier-orders/create', [\App\Http\Controllers\Admin\SupplierController::class, 'createOrder'])->name('suppliers.orders.create');
        Route::get('/supplier-orders/list-pdf', [\App\Http\Controllers\Admin\SupplierController::class, 'ordersPdf'])->name('suppliers.orders.list-pdf');
        Route::post('/supplier-orders', [\App\Http\Controllers\Admin\SupplierController::class, 'storeOrder'])->name('suppliers.orders.store');
        Route::get('/supplier-orders/{order}', [\App\Http\Controllers\Admin\SupplierController::class, 'showOrder'])->name('suppliers.orders.show');
        Route::post('/supplier-orders/{order}/mark-sent', [\App\Http\Controllers\Admin\SupplierController::class, 'markOrderSent'])->name('suppliers.orders.mark-sent');
        Route::post('/supplier-orders/{order}/receive', [\App\Http\Controllers\Admin\SupplierController::class, 'receiveOrder'])->name('suppliers.orders.receive');        Route::delete('/supplier-orders/{order}', [\App\Http\Controllers\Admin\SupplierController::class, 'destroyOrder'])->name('suppliers.orders.destroy');
        Route::get('/supplier-orders/{order}/pdf', [\App\Http\Controllers\Admin\SupplierController::class, 'orderPdf'])->name('suppliers.orders.pdf');
        Route::get('/supplier-orders/{order}/purchase-pdf', [\App\Http\Controllers\Admin\SupplierController::class, 'purchaseOrderPdf'])->name('suppliers.orders.purchase-pdf');
        Route::post('/supplier-orders/quick-product', [\App\Http\Controllers\Admin\SupplierController::class, 'quickStoreProduct'])->name('suppliers.orders.quick-product');

        // Paramètres système
        Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
        Route::delete('/settings/shop/{shopId}/reset', [SettingController::class, 'resetToGlobal'])->name('settings.reset-to-global');
        Route::post('/settings/backup', [SettingController::class, 'backup'])->name('settings.backup');
        Route::post('/settings/labor-shares', [SettingController::class, 'updateLaborShares'])->name('settings.labor-shares');
        
        // Modes de paiement
        Route::post('/payment-methods', [SettingController::class, 'storePaymentMethod'])->name('payment-methods.store');
        Route::post('/payment-methods/{paymentMethod}/toggle', [SettingController::class, 'togglePaymentMethod'])->name('payment-methods.toggle');

        // Détail d'une vente (lecture seule)
        Route::get('/sales/{sale}', [\App\Http\Controllers\Admin\SaleController::class, 'show'])->whereNumber('sale')->name('sales.show');

        // Rapports et Analyses
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/sales', [ReportController::class, 'sales'])->name('reports.sales');
        Route::get('/reports/repairs', [ReportController::class, 'repairs'])->name('reports.repairs');
        Route::get('/reports/stock', [ReportController::class, 'stock'])->name('reports.stock');
        Route::get('/reports/stock-evolution', [\App\Http\Controllers\Admin\StockEvolutionController::class, 'index'])->name('reports.stock-evolution');
        Route::get('/reports/stock-evolution/pdf', [\App\Http\Controllers\Admin\StockEvolutionController::class, 'pdf'])->name('reports.stock-evolution.pdf');
        Route::get('/reports/stock-evolution/products/{product}', [\App\Http\Controllers\Admin\StockEvolutionController::class, 'product'])
            ->whereNumber('product')->name('reports.stock-evolution.product');
        Route::get('/reports/financial', [ReportController::class, 'financial'])->name('reports.financial');
        Route::get('/reports/customers', [ReportController::class, 'customers'])->name('reports.customers');
        Route::get('/reports/sav', [ReportController::class, 'sav'])->name('reports.sav');
        Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
        Route::get('/reports/sales/products-pdf', [ReportController::class, 'salesProductsPdf'])->name('reports.sales.products-pdf');
        // PDF exports
        Route::get('/reports/sales/pdf', [ReportController::class, 'salesPdf'])->name('reports.sales.pdf');
        Route::get('/reports/repairs/pdf', [ReportController::class, 'repairsPdf'])->name('reports.repairs.pdf');
        Route::get('/reports/stock/pdf', [ReportController::class, 'stockPdf'])->name('reports.stock.pdf');
        Route::get('/reports/financial/pdf', [ReportController::class, 'financialPdf'])->name('reports.financial.pdf');
        Route::get('/reports/customers/pdf', [ReportController::class, 'customersPdf'])->name('reports.customers.pdf');
        Route::get('/reports/sav/pdf', [ReportController::class, 'savPdf'])->name('reports.sav.pdf');
        // Relevé de créance revendeur (rapport global — URL distincte de accountStatement)
        Route::get('/resellers/{reseller}/report-statement', [ReportController::class, 'resellerStatement'])->name('resellers.report-statement');
        Route::get('/resellers/{reseller}/report-statement/pdf', [ReportController::class, 'resellerStatementPdf'])->name('resellers.report-statement.pdf');

        // ==================== SÉCURITÉ ====================
        Route::prefix('security')->name('security.')->group(function () {
            Route::get('/', [SecurityController::class, 'index'])->name('index');
            Route::get('/alerts', [SecurityController::class, 'alerts'])->name('alerts');
            Route::post('/alerts/{alert}/resolve', [SecurityController::class, 'resolveAlert'])->name('resolve-alert');
            Route::get('/sessions', [SecurityController::class, 'sessions'])->name('sessions');
            Route::delete('/sessions/{session}', [SecurityController::class, 'terminateSession'])->name('terminate-session');
            Route::post('/users/{user}/terminate-sessions', [SecurityController::class, 'terminateUserSessions'])->name('terminate-user-sessions');
            Route::get('/login-history', [SecurityController::class, 'loginHistory'])->name('login-history');
            Route::post('/users/{user}/unlock', [SecurityController::class, 'unlockAccount'])->name('unlock-account');
            Route::post('/users/{user}/force-password-change', [SecurityController::class, 'forcePasswordChange'])->name('force-password-change');
            Route::get('/export-alerts', [SecurityController::class, 'exportAlerts'])->name('export-alerts');
            Route::get('/export-login-history', [SecurityController::class, 'exportLoginHistory'])->name('export-login-history');
        });

        // ==================== GESTION DES CAISSES ====================
        Route::prefix('cash-registers')->name('cash-registers.')->group(function () {
            Route::get('/', [AdminCashRegisterController::class, 'index'])->name('index');
            Route::get('/export', [AdminCashRegisterController::class, 'export'])->name('export');
            Route::get('/export-pdf', [AdminCashRegisterController::class, 'exportPdf'])->name('export-pdf');
            Route::get('/{cashRegister}', [AdminCashRegisterController::class, 'show'])->name('show');
            Route::get('/{cashRegister}/pdf', [AdminCashRegisterController::class, 'showPdf'])->name('show-pdf');
            Route::post('/{cashRegister}/reopen', [AdminCashRegisterController::class, 'reopen'])->name('reopen');
            Route::post('/{cashRegister}/force-close', [AdminCashRegisterController::class, 'forceClose'])->name('force-close');
            Route::delete('/{cashRegister}', [AdminCashRegisterController::class, 'destroy'])->name('destroy');
        });

        // ==================== MAINTENANCE SYSTÈME ====================
        Route::prefix('maintenance')->name('maintenance.')->group(function () {
            Route::get('/', [MaintenanceController::class, 'index'])->name('index');
            Route::post('/backup', [MaintenanceController::class, 'backup'])->name('backup');
            Route::post('/cleanup', [MaintenanceController::class, 'cleanup'])->name('cleanup');
            Route::get('/backup/{filename}/download', [MaintenanceController::class, 'downloadBackup'])->name('backup.download');
            Route::delete('/backup/{filename}', [MaintenanceController::class, 'deleteBackup'])->name('backup.delete');
        });
    });

// ==================== CASHIER ROUTES ====================
Route::prefix('caisse')
    ->name('cashier.')
    ->middleware(['auth', 'role:caissiere'])
    ->group(function () {

        // Dashboard
        Route::get('/dashboard', [CashierDashboardController::class, 'index'])->name('dashboard');

        // Export PDF ventes (sans caisse ouverte requise)
        Route::get('/sales/export-pdf', [SaleController::class, 'exportPdf'])->name('sales.export-pdf');
        // Consultation de l'historique et réimpression du ticket (sans caisse ouverte requise)
        Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
        Route::get('/sales/{sale}', [SaleController::class, 'show'])->whereNumber('sale')->name('sales.show');
        Route::get('/sales/{sale}/receipt', [SaleController::class, 'printReceipt'])->name('sales.receipt');
        Route::get('/repairs', [CashierRepairController::class, 'index'])->name('repairs.index');
        Route::get('/repairs/pdf', [CashierRepairController::class, 'listPdf'])->name('repairs.pdf');
        Route::get('/repairs/{repair}', [CashierRepairController::class, 'show'])->whereNumber('repair')->name('repairs.show');
        Route::get('/repairs/{repair}/ticket', [CashierRepairController::class, 'printTicket'])->name('repairs.ticket');
        Route::get('/repairs/{repair}/sticker', [CashierRepairController::class, 'printSticker'])->name('repairs.sticker');
        // Modification d'une vente (sans caisse ouverte requise — correction d'erreur)
        Route::get('/sales/{sale}/edit', [SaleController::class, 'edit'])->name('sales.edit');
        Route::put('/sales/{sale}', [SaleController::class, 'update'])->name('sales.update');

        // Gestion de la caisse (pas besoin d'avoir une caisse ouverte)
        Route::get('/caisse', [CashRegisterController::class, 'index'])->name('cash-register.index');
        Route::get('/caisse/ouvrir', [CashRegisterController::class, 'openForm'])->name('cash-register.open-form');
        Route::post('/caisse/ouvrir', [CashRegisterController::class, 'open'])->name('cash-register.open');
        Route::get('/caisse/fermer', [CashRegisterController::class, 'closeForm'])->name('cash-register.close-form');
        Route::post('/caisse/fermer', [CashRegisterController::class, 'close'])->name('cash-register.close');

        // Routes nécessitant une caisse ouverte
        Route::middleware(['cash.open'])->group(function () {
            
            // Opérations de caisse
            Route::post('/caisse/entree', [CashRegisterController::class, 'cashIn'])->name('cash-register.cash-in');
            Route::post('/caisse/sortie', [CashRegisterController::class, 'cashOut'])->name('cash-register.cash-out');

            // Ventes
            Route::resource('sales', SaleController::class)->only(['create', 'store']);
            Route::post('/sales/find-product', [SaleController::class, 'findProduct'])->name('sales.find-product');
            Route::post('/sales/check-minimum-price', [SaleController::class, 'checkMinimumPrice'])->name('sales.check-minimum-price');
            Route::post('/sales/{sale}/cancel', [SaleController::class, 'cancel'])->name('sales.cancel');

            // Ventes en attente (revendeurs)
            Route::get('/pending-sales', [PendingSaleController::class, 'index'])->name('pending-sales.index');
            Route::get('/pending-sales/create', [PendingSaleController::class, 'create'])->name('pending-sales.create');
            Route::post('/pending-sales/add-item', [PendingSaleController::class, 'addItem'])->name('pending-sales.add-item');
            Route::put('/pending-sales/items/{item}', [PendingSaleController::class, 'updateItem'])->name('pending-sales.update-item');
            Route::delete('/pending-sales/items/{item}', [PendingSaleController::class, 'removeItem'])->name('pending-sales.remove-item');
            Route::get('/pending-sales/{pendingSale}', [PendingSaleController::class, 'show'])->name('pending-sales.show');
            Route::post('/pending-sales/{pendingSale}/validate', [PendingSaleController::class, 'validate'])->name('pending-sales.validate');
            Route::delete('/pending-sales/{pendingSale}', [PendingSaleController::class, 'cancel'])->name('pending-sales.cancel');

            // Réparations (consultation et réimpression : hors caisse, plus haut)
            Route::resource('repairs', CashierRepairController::class)->except(['index', 'show', 'destroy']);
            Route::post('/repairs/{repair}/pay', [CashierRepairController::class, 'pay'])->name('repairs.pay');
            Route::post('/repairs/{repair}/deliver', [CashierRepairController::class, 'deliver'])->name('repairs.deliver');
            Route::post('/repairs/{repair}/cancel', [CashierRepairController::class, 'cancel'])->name('repairs.cancel');


            // Créances revendeurs - Paiements
            Route::get('/creances/{reseller}/paiement', [ResellerPaymentController::class, 'createPayment'])->name('reseller-payments.create');
            Route::post('/creances/{reseller}/paiement', [ResellerPaymentController::class, 'storePayment'])->name('reseller-payments.store');
        });

        // Clients (consultation possible sans caisse ouverte)
        Route::resource('customers', CustomerController::class)->except(['destroy', 'create', 'edit']);
        Route::get('/customers-search', [CustomerController::class, 'search'])->name('customers.search');

        // Créances revendeurs - Consultation (pas besoin de caisse ouverte)
        Route::get('/creances', [ResellerPaymentController::class, 'index'])->name('reseller-payments.index');
        Route::get('/creances/pdf', [ResellerPaymentController::class, 'debtsPdf'])->name('reseller-payments.debts-pdf');
        Route::get('/creances/{reseller}', [ResellerPaymentController::class, 'show'])->name('reseller-payments.show');
        Route::get('/creances/{reseller}/paiement/{payment}/recu', [ResellerPaymentController::class, 'paymentReceipt'])->name('reseller-payments.receipt');
        Route::get('/creances/{reseller}/paiement/{payment}/annuler', [ResellerPaymentController::class, 'cancelForm'])->name('reseller-payments.cancel-form');
        Route::post('/creances/{reseller}/paiement/{payment}/annuler', [ResellerPaymentController::class, 'cancel'])->name('reseller-payments.cancel');

        // Gestion des réparateurs (accès caissière)
        Route::get('/reparateurs', [ResellerController::class, 'index'])->name('resellers.index');
        Route::get('/reparateurs/create', [ResellerController::class, 'create'])->name('resellers.create');
        Route::post('/reparateurs', [ResellerController::class, 'store'])->name('resellers.store');
        Route::get('/reparateurs/{reseller}', [ResellerController::class, 'show'])->name('resellers.show');
        Route::get('/reparateurs/{reseller}/edit', [ResellerController::class, 'edit'])->name('resellers.edit');
        Route::put('/reparateurs/{reseller}', [ResellerController::class, 'update'])->name('resellers.update');
        Route::post('/reparateurs/{reseller}/portal-link', [ResellerController::class, 'regeneratePortalLink'])->name('resellers.portal-link');

        // Transferts de stock : initiation sortante + confirmation réception entrante
        Route::get('/transferts',                      [\App\Http\Controllers\Cashier\StockTransferController::class, 'index'])->name('stock-transfers.index');
        Route::get('/transferts/initier',              [\App\Http\Controllers\Cashier\StockTransferController::class, 'create'])->name('stock-transfers.create');
        Route::post('/transferts',                     [\App\Http\Controllers\Cashier\StockTransferController::class, 'store'])->name('stock-transfers.store');
        Route::get('/transferts/demander',             [\App\Http\Controllers\Cashier\StockTransferController::class, 'requestCreate'])->name('stock-transfers.request');
        Route::post('/transferts/demandes',            [\App\Http\Controllers\Cashier\StockTransferController::class, 'requestStore'])->name('stock-transfers.request.store');
        Route::get('/transferts/boutiques/{shop}/produits', [\App\Http\Controllers\Cashier\StockTransferController::class, 'shopProducts'])->name('stock-transfers.shop-products');
        Route::get('/transferts/mes-produits',         [\App\Http\Controllers\Cashier\StockTransferController::class, 'getMyProducts'])->name('stock-transfers.my-products');
        Route::get('/transferts/pdf',                  [\App\Http\Controllers\Cashier\StockTransferController::class, 'listPdf'])->name('stock-transfers.pdf');
        Route::get('/transferts/{stockTransfer}/bon',  [\App\Http\Controllers\Cashier\StockTransferController::class, 'slip'])->name('stock-transfers.slip');
        Route::get('/transferts/{stockTransfer}',      [\App\Http\Controllers\Cashier\StockTransferController::class, 'show'])->name('stock-transfers.show');
        Route::post('/transferts/{stockTransfer}/recevoir', [\App\Http\Controllers\Cashier\StockTransferController::class, 'confirmReception'])->name('stock-transfers.receive');
        Route::post('/transferts/{stockTransfer}/expedier', [\App\Http\Controllers\Cashier\StockTransferController::class, 'ship'])->name('stock-transfers.ship');
        Route::post('/transferts/{stockTransfer}/refuser', [\App\Http\Controllers\Cashier\StockTransferController::class, 'refuse'])->name('stock-transfers.refuse');
        // Aliases pour compatibilité ascendante (anciens liens /transferts-entrants)
        Route::get('/transferts-entrants',             [\App\Http\Controllers\Cashier\StockTransferController::class, 'index']);
        Route::get('/transferts-entrants/{stockTransfer}', [\App\Http\Controllers\Cashier\StockTransferController::class, 'show']);
        Route::post('/transferts-entrants/{stockTransfer}/recevoir', [\App\Http\Controllers\Cashier\StockTransferController::class, 'confirmReception']);

        // Dépenses - Consultation (pas besoin de caisse ouverte)
        Route::get('/depenses', [App\Http\Controllers\Cashier\ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/depenses/categories', [App\Http\Controllers\Cashier\ExpenseController::class, 'categories'])->name('expenses.categories');
        Route::post('/depenses/categories', [App\Http\Controllers\Cashier\ExpenseController::class, 'storeCategory'])->name('expenses.categories.store');
        Route::put('/depenses/categories/{category}', [App\Http\Controllers\Cashier\ExpenseController::class, 'updateCategory'])->name('expenses.categories.update');
        Route::delete('/depenses/categories/{category}', [App\Http\Controllers\Cashier\ExpenseController::class, 'destroyCategory'])->name('expenses.categories.destroy');
        Route::get('/depenses/create', [App\Http\Controllers\Cashier\ExpenseController::class, 'create'])->name('expenses.create');
        Route::post('/depenses', [App\Http\Controllers\Cashier\ExpenseController::class, 'store'])->name('expenses.store');
        Route::get('/depenses/{expense}', [App\Http\Controllers\Cashier\ExpenseController::class, 'show'])->name('expenses.show');
        Route::get('/depenses/{expense}/edit', [App\Http\Controllers\Cashier\ExpenseController::class, 'edit'])->name('expenses.edit');
        Route::put('/depenses/{expense}', [App\Http\Controllers\Cashier\ExpenseController::class, 'update'])->name('expenses.update');
        Route::delete('/depenses/{expense}', [App\Http\Controllers\Cashier\ExpenseController::class, 'destroy'])->name('expenses.destroy');
    });

// ==================== TECHNICIAN ROUTES ====================
Route::prefix('technicien')
    ->name('technician.')
    ->middleware(['auth', 'role:technicien'])
    ->group(function () {

        // Dashboard
        Route::get('/dashboard', [TechnicianDashboardController::class, 'index'])->name('dashboard');
        
        // Déductions SAV
        Route::get('/sav-deductions', [TechnicianDashboardController::class, 'savDeductions'])->name('sav-deductions');

        // Réparations
        Route::get('/repairs', [TechnicianRepairController::class, 'index'])->name('repairs.index');
        Route::get('/repairs/pdf', [TechnicianRepairController::class, 'listPdf'])->name('repairs.pdf');
        Route::get('/repairs/{repair}', [TechnicianRepairController::class, 'show'])->name('repairs.show');
        Route::put('/repairs/{repair}', [TechnicianRepairController::class, 'update'])->name('repairs.update');
        Route::post('/repairs/{repair}/take-over', [TechnicianRepairController::class, 'takeOver'])->name('repairs.take-over');
        Route::put('/repairs/{repair}/status', [TechnicianRepairController::class, 'updateStatus'])->name('repairs.update-status');
        Route::post('/repairs/{repair}/parts', [TechnicianRepairController::class, 'addPart'])->name('repairs.add-part');
        Route::delete('/repairs/{repair}/parts/{part}', [TechnicianRepairController::class, 'removePart'])->name('repairs.remove-part');
    });

# Historique du prix d'achat (étape 1) — plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Enregistrer chaque changement du prix d'achat d'un produit et le prix d'achat du moment sur chaque mouvement de stock, puis reprendre le passé depuis les réceptions de commandes fournisseurs.

**Architecture:** Une table `purchase_price_histories` alimentée par `ProductObserver` (created/updated sur `purchase_price`), l'origine étant posée par le service appelant via deux propriétés PHP non persistées du modèle `Product`. `StockMovement::booted()` remplit `unit_cost` à la création s'il est vide. Une commande artisan idempotente fait la reprise.

**Tech Stack:** Laravel 11, PHP 8.3, PHPUnit 10 (SQLite en test, MySQL en production).

**Spec:** `docs/superpowers/specs/2026-12-14-evolution-stock-design.md`

## Global Constraints

- Origines autorisées, exactement : `creation`, `supplier_order`, `stock_entry`, `product_edit`, `backfill`.
- Aucun chemin qui change `purchase_price` ne doit échapper à l'enregistrement ; à défaut d'origine posée : `product_edit`.
- Mouvement de réception fournisseur : `unit_cost` = prix payé (pas le coût moyen recalculé).
- Textes visibles en français. L'utilisateur commite lui-même ; on donne les commandes git.
- Écriture en production seulement après sauvegarde et accord de l'admin (accord donné le 14/12/2026 pour la reprise).

## Review Focus

- Prix inchangé lors d'une modification de fiche (même valeur, ex. `1500` vs `1500.00`) → aucune ligne d'historique. Test en tâche 1.
- Réception où le coût moyen arrondi ne change pas le prix → pas de ligne, mais `unit_cost` du mouvement = prix payé. Test en tâche 2.
- Commande de reprise lancée deux fois → aucune ligne en double. Test en tâche 3.
- Produit supprimé (soft delete) qui a un mouvement → `unit_cost` rempli quand même. Test en tâche 1.
- Mouvement créé avec un `unit_cost` explicite (vente, réparation) → non écrasé. Test en tâche 1.

---

### Task 1: Table d'historique, enregistrement automatique, `unit_cost` des mouvements

**Files:**
- Create: `database/migrations/2026_12_14_000001_create_purchase_price_histories_table.php`
- Create: `app/Models/PurchasePriceHistory.php`
- Modify: `app/Models/Product.php` (2 propriétés publiques + relation `purchasePriceHistories()`)
- Modify: `app/Observers/ProductObserver.php` (`created`, `updated`)
- Modify: `app/Models/StockMovement.php` (`booted()` → `creating`)
- Test: `tests/Feature/Models/PurchasePriceHistoryTest.php`

**Interfaces:**
- Produces:
  - table `purchase_price_histories` : `id`, `product_id` (fk, index), `shop_id` (nullable, index), `old_price` decimal(12,2) nullable, `new_price` decimal(12,2), `source` string(20), `reference` string nullable, `user_id` nullable, `changed_at` datetime (index), timestamps. Index composé `(product_id, changed_at)`.
  - `PurchasePriceHistory` : constantes `SOURCE_CREATION|SUPPLIER_ORDER|STOCK_ENTRY|PRODUCT_EDIT|BACKFILL`, sans scope boutique, cast `changed_at` datetime.
  - `Product::$priceChangeSource : ?string`, `Product::$priceChangeReference : ?string` (propriétés PHP déclarées, donc non persistées) ; l'observer les remet à `null` après usage.
  - `Product::purchasePriceHistories(): HasMany` triée par `changed_at`.

- [ ] **Step 1: Write the failing tests**

```php
test_creating_a_product_records_its_initial_purchase_price()      // 1 ligne : old null, new 1000, source creation, user = auth
test_changing_purchase_price_records_old_and_new_price()           // update 1000→1200 : old 1000, new 1200, source product_edit
test_same_price_written_again_records_nothing()                    // update purchase_price '1000.00' sur 1000 → toujours 1 ligne
test_other_field_changes_record_nothing()                          // update normal_price → toujours 1 ligne
test_source_and_reference_set_by_the_caller_are_used_then_reset()  // priceChangeSource='stock_entry', reference='BL-7' → ligne stock_entry/BL-7 ; update suivant → product_edit
test_movement_without_unit_cost_gets_current_purchase_price()      // StockMovement::create sans unit_cost → unit_cost 1000
test_movement_with_explicit_unit_cost_keeps_it()                   // unit_cost 750 fourni → 750
test_movement_of_soft_deleted_product_gets_purchase_price()        // produit supprimé → unit_cost rempli
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Feature/Models/PurchasePriceHistoryTest.php` — attendu : échec (table absente).
- [ ] **Step 3: Implement** la migration, le modèle, les propriétés et la relation de `Product`, `ProductObserver::created/updated` (comparer `(float) getOriginal` et `(float)` nouveau ; `wasChanged('purchase_price')`), `StockMovement::booted()` (`creating` : si `unit_cost === null`, lire `purchase_price` via `Product::withoutGlobalScopes()->withTrashed()`).
- [ ] **Step 4: Run** le fichier de test puis toute la suite — attendu : tout passe.

### Task 2: Origine posée par les services

**Files:**
- Modify: `app/Services/SupplierOrderService.php:109-140` (`receiveOrder`)
- Modify: `app/Services/ProductService.php:139-146` (`addStockEntry`)
- Test: `tests/Feature/Services/SupplierOrderServiceTest.php`, `tests/Feature/Http/Admin/ProductControllerTest.php`

**Interfaces:**
- Consumes: `Product::$priceChangeSource`, `Product::$priceChangeReference` (tâche 1).

- [ ] **Step 1: Write the failing tests**

```php
// SupplierOrderServiceTest
test_reception_records_average_cost_change_with_order_reference() // stock 10 à 1000, reçu 10 à 2000 → ligne old 1000 / new 1500, source supplier_order, reference = $order->reference
test_reception_movement_keeps_price_paid_not_average_cost()       // mouvement purchase : unit_cost 2000
test_reception_without_price_change_still_stores_price_paid()     // reçu au même prix → aucune nouvelle ligne, unit_cost = prix payé
// ProductControllerTest
test_stock_entry_with_new_price_records_stock_entry_source()      // entrée 5 à 1300 → ligne source stock_entry ; mouvement entry unit_cost 1300
test_product_edit_records_product_edit_source()                   // PUT fiche purchase_price 900 → ligne product_edit
```

- [ ] **Step 2: Run** les deux fichiers — attendu : échec sur les origines et `unit_cost` de réception.
- [ ] **Step 3: Implement** : dans `receiveOrder`, poser `priceChangeSource = supplier_order`, `priceChangeReference = $order->reference` avant `$product->update(...)` et ajouter `'unit_cost' => $unitPrice` au `StockMovement::create` ; dans `addStockEntry`, poser `stock_entry` (référence = `$validated['reference'] ?? null`) avant l'update du prix.
- [ ] **Step 4: Run** toute la suite — attendu : tout passe.

### Task 3: Commande de reprise

**Files:**
- Create: `app/Console/Commands/BackfillPurchasePriceHistoryCommand.php` (signature `stock:backfill-price-history`)
- Test: `tests/Feature/Console/BackfillPurchasePriceHistoryTest.php`

**Interfaces:**
- Consumes: `PurchasePriceHistory` (tâche 1).

Règles de la reprise (dans une transaction) :
1. Pour chaque ligne de commande fournisseur reçue (`quantity_received > 0`, commande `received`) : une ligne `backfill`, `new_price` = `unit_price`, `old_price` null, `changed_at` = `received_date` de la commande, `reference` = référence de commande, `shop_id` de la commande — sauf si une ligne `backfill` existe déjà pour ce produit, cette date et cette référence.
2. Remplir `unit_cost` des mouvements `purchase` vides depuis la ligne de commande correspondante (`moveable_id` = commande, même `product_id`).
3. Pour chaque produit (y compris supprimé) sans aucune ligne d'historique : une ligne `backfill` au prix actuel, `changed_at` = `created_at` du produit.
4. Afficher : lignes créées (réceptions, départs), mouvements complétés.

- [ ] **Step 1: Write the failing tests**

```php
test_backfill_creates_one_line_per_received_item_and_a_start_line_for_others() // 2 réceptions + 1 produit sans réception → 2 lignes réception (dates, prix), 1 ligne départ
test_backfill_fills_purchase_movement_unit_cost_from_order_item()               // mouvement purchase unit_cost null → prix de la ligne de commande
test_backfill_run_twice_creates_nothing_more()                                  // 2e exécution : même nombre de lignes
test_backfill_ignores_unreceived_orders()                                       // commande pending → aucune ligne
```

- [ ] **Step 2: Run** — attendu : échec (commande inconnue).
- [ ] **Step 3: Implement** la commande selon les règles ci-dessus.
- [ ] **Step 4: Run** toute la suite — attendu : tout passe. Donner les commandes git à l'utilisateur.

### Task 4: Mise en ligne et reprise en production

- [ ] **Step 1:** Après « commit fait, lance la mise à jour » : déploiement (le script sauvegarde la base et lance la migration).
- [ ] **Step 2:** Lancer `php artisan stock:backfill-price-history` sur le serveur ; attendu ≈ 659 lignes de réception, mouvements `purchase` complétés ≈ 659.
- [ ] **Step 3:** Sonde en lecture : nombre de lignes par origine, aucun mouvement `purchase` sans `unit_cost`, aucune nouvelle `production.ERROR`.

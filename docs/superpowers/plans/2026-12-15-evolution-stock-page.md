# Page « Évolution du stock » (étape 2) — plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Une page de Rapports montrant, mois par mois, le stock (pièces, valeur) et ses flux (vue A), un tableau par produit avec ventes moyennes et couverture (vue B), et une page détail produit avec le stock mensuel, le prix payé par mois et l'historique du prix d'achat.

**Architecture:** Un service `StockEvolutionService` reconstruit le stock fin de mois depuis `stock_movements` (dernier `quantity_after` ≤ fin de mois) et le valorise avec `purchase_price_histories` (prix en vigueur à la date). Calcul en PHP sur les mouvements des produits filtrés, chargés en une requête. Un contrôleur dédié, deux vues, Chart.js déjà utilisé par le rapport de stock.

**Tech Stack:** Laravel 11, Blade/Bootstrap 5, Chart.js (CDN), PHPUnit 10.

**Spec:** `docs/superpowers/specs/2026-12-14-evolution-stock-design.md` (étape 2) ; étape 1 livrée (commit 4bfe74d, reprise faite le 14/12/2026 : historique complet pour 773 produits).

## Global Constraints

- Filtres : boutique, catégorie, mois de début, mois de fin (`<input type="month">`, `YYYY-MM`). Défaut : les 12 derniers mois, mois en cours inclus. Valeur invalide → défaut ; début > fin → inversés.
- Le mois en cours s'arrête à aujourd'hui (« fin de mois » = maintenant).
- Familles de mouvements (quantités signées, somme par mois) :
  - **Achats** : `purchase`, `entry`
  - **Ventes nettes** : `exit` dont `moveable_type` est `App\Models\Sale` ou `App\Models\OnlineOrder`, `sale`, `sale_cancel`, `return`
  - **Réparations** : `repair_usage`, `repair_cancel`
  - **Transferts** : `transfer_in`, `transfer_out`
  - **Pertes, ajustements, inventaires** : `adjustment`, `inventory`, `loss`, et tout autre `exit` (SAV, sans origine)
- Stock d'un produit à la date D : `quantity_after` du dernier mouvement ≤ D (ordre `created_at`, `id`) ; sinon, s'il a des mouvements après D, `quantity_before` du premier (0 si le produit est créé après D) ; sinon le stock actuel si créé ≤ D, sinon 0.
- Prix à la date D : `new_price` de la dernière ligne d'historique ≤ D ; sinon prix de la première ligne, et le mois est marqué **estimé**. Tout mois qui finit avant le 15/12/2026 est aussi marqué estimé (historique repris, pas enregistré en direct).
- Couverture (mois) = stock actuel / ventes nettes moyennes par mois sur la période (positives) ; ventes nulles → « — » (pas de vente).
- Prix payé du mois = Σ(quantité × `unit_cost`) / Σ quantité des mouvements `purchase`/`entry` du mois ayant un `unit_cost`.
- Produits supprimés inclus s'ils ont des mouvements dans la période. Textes en français. Montants `number_format(…, 0, ',', ' ')` + « F ».

## Review Focus

- Produit créé au milieu de la période : 0 avant sa création, pas le stock actuel. Test en tâche 1.
- Produit sans aucun mouvement : stock constant égal au stock actuel depuis sa création. Test en tâche 1.
- Vente annulée le mois suivant : ventes nettes du mois suivant diminuées, pas de ventes négatives cachées. Test en tâche 1.
- Filtre boutique : un mouvement d'une autre boutique n'entre ni dans le stock ni dans les flux. Test en tâche 2.
- Période d'un seul mois, et paramètre `start=2026-13` : page 200 avec défaut. Test en tâche 2.

---

### Task 1: `StockEvolutionService`

**Files:**
- Create: `app/Services/Reports/StockEvolutionService.php`
- Test: `tests/Unit/Services/Reports/StockEvolutionServiceTest.php`

**Interfaces:**
- Produces:
  - `months(Carbon $from, Carbon $to): array<int, array{key:string,label:string,end:Carbon}>` — `key` `Y-m`, `label` ex. « déc. 2026 » (locale fr), `end` = fin du mois ou maintenant pour le mois en cours.
  - `monthly(?int $shopId, ?int $categoryId, Carbon $from, Carbon $to): array<int, array{key:string,label:string,stock_qty:int,stock_value:float,estimated:bool,purchases_qty:int,purchases_amount:float,sales_qty:int,repairs_qty:int,transfers_qty:int,losses_qty:int}>` — `sales_qty`, `repairs_qty` positifs pour une sortie (signe inversé), les autres signés comme stockés ; `purchases_amount` = Σ quantité × unit_cost.
  - `products(?int $shopId, ?int $categoryId, Carbon $from, Carbon $to): Collection<int, object{id,name,sku,category,stock_start:int,stock_end:int,current_stock:int,avg_monthly_sales:float,coverage_months:?float,last_paid_price:?float,price_change_pct:?float}>` triée par couverture croissante (null en dernier). `price_change_pct` = variation du prix en vigueur entre le début et la fin de période.
  - `product(int $productId, Carbon $from, Carbon $to): array{months: array<int, array{key,label,stock_qty,sales_qty,purchases_qty,paid_price:?float,price:float}>, history: Collection<PurchasePriceHistory>}`

- [ ] **Step 1: Write the failing tests** (produits/mouvements créés avec dates forcées via `update(['created_at'=>…])`, période mars–mai 2026, `Carbon::setTestNow('2026-06-10')`):

```php
test_month_end_stock_is_last_quantity_after_of_the_month()          // mvts 10→15 (5 mars), 15→12 (20 avril) : mars 15, avril 12, mai 12
test_stock_before_first_movement_uses_its_quantity_before()          // premier mvt 15 avril 8→6, produit créé en janvier : mars 8
test_product_created_mid_period_counts_zero_before_creation()        // créé 10 avril, stock initial 5 : mars 0, avril 5
test_product_without_movement_keeps_current_stock_since_creation()   // créé février, stock 7, aucun mvt : 7 chaque mois
test_flows_are_grouped_by_family()                                   // purchase +10, exit Sale −3, sale_cancel +1, repair_usage −2, transfer_out −4, inventory −1, exit SavTicket −1 : achats 10, ventes 2, réparations 2, transferts −4, pertes −2
test_stock_value_uses_price_in_force_at_month_end()                 // historique 1 000 (mars), 1 400 (15 avril) ; stock 10 : mars 10 000, avril 14 000
test_months_before_go_live_are_estimated()                          // période nov.–déc. 2026, now 20/12 : nov estimated true, déc false (historique enregistré en direct)
test_products_coverage_and_average_sales()                           // ventes 6 sur 3 mois, stock actuel 4 : moyenne 2, couverture 2 ; produit sans vente : couverture null, en dernier
test_purchases_amount_and_paid_price_use_unit_cost()                 // 2 achats du mois 10×1 000 et 10×1 200 : amount 22 000, prix payé 1 100
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Services/Reports/StockEvolutionServiceTest.php` — attendu : échec (classe absente).
- [ ] **Step 3: Implement** : une requête des produits filtrés (`withoutGlobalScopes()->withTrashed()`, boutique, catégorie ; produits supprimés gardés seulement s'ils ont un mouvement dans la période), une requête de leurs mouvements jusqu'à la fin de période ordonnés `product_id, created_at, id`, une requête de leurs lignes d'historique ; calcul en mémoire selon les règles des Global Constraints.
- [ ] **Step 4: Run** le fichier puis toute la suite — attendu : tout passe.

### Task 2: Page, détail produit, liens

**Files:**
- Create: `app/Http/Controllers/Admin/StockEvolutionController.php` (`index(Request)`, `product(Request, int $product)`)
- Create: `resources/views/admin/reports/stock-evolution.blade.php`, `resources/views/admin/reports/stock-evolution-product.blade.php`
- Modify: `routes/web.php:338` (après `reports.stock`) : `GET /reports/stock-evolution` → `reports.stock-evolution`, `GET /reports/stock-evolution/products/{product}` → `reports.stock-evolution.product`
- Modify: `resources/views/admin/reports/index.blade.php` (carte « Évolution du stock ») et `resources/views/admin/reports/stock.blade.php` (bouton vers la page)
- Test: `tests/Feature/Http/Admin/StockEvolutionPageTest.php`

**Interfaces:**
- Consumes: `StockEvolutionService::months|monthly|products|product` (tâche 1).

Contenu : filtres (boutique, catégorie, `start`, `end`) ; vue A = graphique (ligne valeur du stock, barres achats et ventes nettes) + tableau mensuel avec badge « estimé » ; vue B = tableau produits (nom lien vers le détail, stock début/fin, ventes moyennes/mois, couverture en mois, dernier prix payé, variation du prix en %) ; note sous le titre : « Valeurs estimées avant le 15/12/2026 : prix d'achat repris des réceptions fournisseurs ». Détail produit : tableau mensuel + historique des prix (date, ancien, nouveau, origine en français, référence, par).

- [ ] **Step 1: Write the failing tests**

```php
test_admin_sees_monthly_and_product_views_with_default_last_12_months() // 200, inputs start = now()->subMonths(11) Y-m, end = now Y-m ; « Évolution du stock », un libellé de mois, le nom d'un produit
test_shop_filter_excludes_other_shop_movements()                        // achat de 50 dans l'autre boutique absent ; achat de 7 de la boutique présent
test_invalid_or_single_month_period_still_renders()                      // start=2026-13 → 200 et défaut ; start=end=2026-11 → 200, un seul mois
test_product_detail_shows_monthly_stock_and_price_history()              // 200, « Modification fiche » / « Réception commande » et la référence
test_cashier_cannot_open_stock_evolution()                               // caissière → 403
test_reports_index_and_stock_report_link_to_the_page()                   // route('admin.reports.stock-evolution') présente sur les deux pages
```

- [ ] **Step 2: Run** — attendu : échec (route inconnue).
- [ ] **Step 3: Implement** contrôleur, routes, vues, liens.
- [ ] **Step 4: Run** toute la suite — attendu : tout passe. Donner les commandes git.

### Task 3: Mise en ligne

- [ ] **Step 1:** Après « commit fait, lance la mise à jour » : déploiement.
- [ ] **Step 2:** Sonde HTTP en lecture : page par défaut, boutique 2, détail d'un produit → 200 ; temps de réponse noté ; stock fin du mois en cours = Σ stock actuel des produits filtrés ; aucune nouvelle `production.ERROR`.

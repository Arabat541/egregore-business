# Évolution du stock et historique du prix d'achat — conception

Date : 14/12/2026 · Validé par l'admin le 14/12/2026

## Pourquoi

L'admin veut planifier à long terme : quel budget d'achat prévoir, quoi commander et quand,
et voir si les prix d'achat montent. Le rapport de stock actuel ne montre que l'état
d'aujourd'hui ; la base ne garde pas le prix d'achat passé d'un produit.

## Ce qui existe (production, 14/12/2026)

- ~10 000 mouvements de stock depuis le 26/04/2026 ; pour les 690 produits qui en ont, le
  dernier `quantity_after` égale le stock actuel → le stock à une date passée se reconstruit.
- `products.purchase_price` est écrasé : réception de commande fournisseur (coût moyen
  pondéré, `SupplierOrderService`), entrée de stock (`ProductService::addStockEntry`),
  modification de la fiche, création.
- `stock_movements.unit_cost` n'est rempli que sur les sorties de vente et les annulations.
- 659 lignes de commandes fournisseurs reçues (211 produits) gardent le prix payé.

## Objectifs

1. Enregistrer chaque changement du prix d'achat d'un produit, quel que soit le chemin.
2. Garder le prix d'achat du moment sur chaque mouvement de stock.
3. Page « Évolution du stock » : vue mensuelle (A) et vue par produit (B).

Hors périmètre : prix d'achat avant le 26/04/2026 (inconnu), prévisions automatiques.
Anti-objectif : afficher une valeur passée comme exacte alors qu'elle est estimée.

## Approches envisagées

- **Retenue : historique au niveau du modèle Product** (événement Eloquent sur
  `purchase_price`) + `unit_cost` rempli à la création de tout mouvement. Aucun chemin
  n'échappe à l'enregistrement.
- Écarté : enregistrer dans chaque service qui change le prix — un chemin oublié
  (import, édition) perd des données.
- Écarté : reconstruire seulement depuis les commandes fournisseurs — ne couvre ni les
  entrées de stock, ni les modifications de fiche, ni le coût moyen.

## Étape 1 — enregistrement du prix (livrée seule d'abord)

- Table `purchase_price_histories` : product_id, shop_id, old_price (null à la création),
  new_price, source (`creation`, `supplier_order`, `stock_entry`, `product_edit`,
  `backfill`), reference (ex. référence de commande), user_id, changed_at.
- Origine fixée par le service appelant ; à défaut, `product_edit`.
- `stock_movements.unit_cost` = prix d'achat du produit au moment du mouvement si le
  service ne l'a pas fourni ; pour une réception, le prix payé.
- Reprise (commande artisan, après sauvegarde, approuvée par l'admin) : une ligne
  `backfill` par ligne de commande reçue (date de réception, prix payé), puis pour chaque
  produit sans historique une ligne de départ au prix actuel.

## Étape 2 — page « Évolution du stock » (Rapports)

- Filtres : boutique, catégorie, période (12 derniers mois par défaut), par mois.
- A : par mois, stock fin de mois (pièces, valeur), achats, ventes nettes des annulations,
  réparations, transferts, pertes/ajustements/inventaires ; graphique.
- B : par produit, stock fin de chaque mois, ventes moyennes par mois, mois de couverture
  du stock actuel, prix d'achat moyen payé par mois.
- Valeur passée : prix en vigueur à la date si connu, sinon prix actuel, signalé.

## Laissé au développeur

Noms exacts, mise en page, pagination de la vue produit.

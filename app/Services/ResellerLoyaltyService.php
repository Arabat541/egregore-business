<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Reseller\LoyaltyBonusAlreadyPaidException;
use App\Exceptions\Reseller\LoyaltyBonusExceedsDebtException;
use App\Models\Reseller;
use App\Models\ResellerLoyaltyBonus;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ResellerLoyaltyService
{
    /**
     * Verse le bonus annuel d'un revendeur, une seule fois.
     *
     * Le revendeur est verrouillé et « déjà versé » revérifié dans la transaction :
     * avant, deux clics passaient tous les deux le contrôle et, en mode « crédit »,
     * la dette baissait deux fois.
     */
    public function payBonus(Reseller $reseller, int $year, string $paymentMethod, ?string $notes, User $user): ResellerLoyaltyBonus
    {
        return DB::transaction(function () use ($reseller, $year, $paymentMethod, $notes, $user): ResellerLoyaltyBonus {
            Reseller::whereKey($reseller->id)->lockForUpdate()->first();
            $reseller->refresh();

            $data = $this->getLoyaltyData($reseller, $year);
            if ($data['is_paid']) {
                throw new LoyaltyBonusAlreadyPaidException();
            }

            // Imputé sur la dette, un bonus plus grand que la dette perdrait l'excédent
            if ($paymentMethod === 'credit' && $data['bonus'] > (float) $reseller->current_debt) {
                throw LoyaltyBonusExceedsDebtException::create((float) $data['bonus'], (float) $reseller->current_debt);
            }

            $bonus = ResellerLoyaltyBonus::updateOrCreate(
                ['reseller_id' => $reseller->id, 'year' => $year],
                [
                    'yearly_purchases' => $data['total_paid'],
                    'tier'             => $data['tier'],
                    'bonus_rate'       => $data['rate'],
                    'bonus_amount'     => $data['bonus'],
                    'status'           => 'approved',
                    'notes'            => $notes,
                ]
            );

            // Impute le bonus (réduction de dette + imputation sur factures si 'credit')
            $bonus->markAsPaid($paymentMethod, $user->id);

            return $bonus;
        });
    }

    // ──────────────────────────────────────────────────────────────
    //  Tier de fidélité
    // ──────────────────────────────────────────────────────────────

    /**
     * Détermine le palier et le taux de bonus selon le montant payé.
     *
     * @return array{tier:string,rate:int}
     */
    public function resolveTier(float $totalPaid): array
    {
        return match (true) {
            $totalPaid >= 5_000_000 => ['tier' => 'diamond',  'rate' => 5],
            $totalPaid >= 2_500_000 => ['tier' => 'platinum', 'rate' => 4],
            $totalPaid >= 1_000_000 => ['tier' => 'gold',     'rate' => 3],
            $totalPaid >= 500_000   => ['tier' => 'silver',   'rate' => 2],
            default                 => ['tier' => 'bronze',   'rate' => 0],
        };
    }

    /**
     * Calcule le bonus de fidélité d'un revendeur pour une année.
     *
     * @return array{
     *   total_purchases:float,
     *   total_paid:float,
     *   tier:string,
     *   rate:int,
     *   bonus:float,
     *   is_paid:bool,
     * }
     */
    public function getLoyaltyData(Reseller $reseller, int $year): array
    {
        return $this->getLoyaltyDataForMany(collect([$reseller]), $year)[$reseller->id];
    }

    /**
     * Fidélité de l'année pour plusieurs réparateurs en 2 requêtes (page Fidélité).
     * Avant : 3 requêtes par réparateur.
     *
     * @param  Collection<int, Reseller>  $resellers
     * @return array<int, array{total_purchases:float,total_paid:float,tier:string,rate:int,bonus:float,is_paid:bool}>
     */
    public function getLoyaltyDataForMany(Collection $resellers, int $year): array
    {
        $ids = $resellers->pluck('id')->all();

        $totals = Sale::withoutGlobalScope('shop')
            ->whereIn('reseller_id', $ids)
            ->where('payment_status', '!=', 'cancelled')
            ->whereBetween('created_at', ["$year-01-01", "$year-12-31 23:59:59"])
            ->groupBy('reseller_id')
            ->selectRaw('reseller_id, SUM(total_amount) AS purchases, SUM(amount_paid) AS paid')
            ->get()
            ->keyBy('reseller_id');

        $paidIds = ResellerLoyaltyBonus::whereIn('reseller_id', $ids)
            ->where('year', $year)
            ->where('status', 'paid')
            ->pluck('reseller_id')
            ->flip();

        $data = [];
        foreach ($ids as $id) {
            $totalPurchases = (float) ($totals[$id]->purchases ?? 0);
            $totalPaid      = (float) ($totals[$id]->paid ?? 0);

            ['tier' => $tier, 'rate' => $rate] = $this->resolveTier($totalPaid);

            $data[$id] = [
                'total_purchases' => $totalPurchases,
                'total_paid'      => $totalPaid,
                'tier'            => $tier,
                'rate'            => $rate,
                'bonus'           => round($totalPaid * $rate / 100),
                'is_paid'         => $paidIds->has($id),
            ];
        }

        return $data;
    }

    /**
     * Fidélité de l'année en cours, calculée sur les ventes (mêmes chiffres que la page
     * Fidélité), avec le libellé et la couleur du palier pour l'affichage.
     *
     * @return array{total_purchases:float,total_paid:float,tier:string,rate:int,bonus:float,is_paid:bool,label:string,color:string}
     */
    public function currentLoyalty(Reseller $reseller): array
    {
        $data = $this->getLoyaltyData($reseller, (int) now()->year);

        [$label, $color] = $data['total_paid'] <= 0 ? ['Nouveau', 'light'] : match ($data['tier']) {
            'diamond'  => ['Diamant', 'danger'],
            'platinum' => ['Platine', 'primary'],
            'gold'     => ['Or', 'warning'],
            'silver'   => ['Argent', 'secondary'],
            default    => ['Bronze', 'dark'],
        };

        return $data + ['label' => $label, 'color' => $color];
    }

    // ──────────────────────────────────────────────────────────────
    //  Relevé de compte
    // ──────────────────────────────────────────────────────────────

    /**
     * Construit les données complètes du relevé de compte.
     *
     * @return array{
     *   openingBalance:float,
     *   movements:Collection,
     *   sales:Collection,
     *   payments:Collection,
     *   summary:array<string,float>,
     * }
     */
    public function buildStatement(Reseller $reseller, string $start, string $end, ?int $shopId = null): array
    {
        $openingBalance = $this->computeOpeningBalance($reseller, $start, $shopId);

        $sales = Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $reseller->id)
            ->where('payment_status', '!=', 'cancelled')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->with(['items.product', 'shop'])
            ->orderBy('created_at')
            ->get();

        $payments = $reseller->payments()
            ->whereBetween('created_at', [$start, $end . ' 23:59:59'])
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->with(['productReturns.product', 'sale', 'cancelledBy', 'shop'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Chaque crédit à SA date : l'acompte à la date de la vente, chaque règlement
        // (espèces, retour de produits, bonus fidélité) à la date où il a été fait.
        // Avant, amount_paid (qui cumule les règlements ultérieurs) était daté de la
        // vente : un paiement de mars sur une facture de janvier apparaissait en janvier.
        $activePayments = $payments->reject(fn($p) => $p->is_cancelled);
        $movements      = $this->buildMovements($sales, $activePayments, $openingBalance);

        $totalPurchases = (float) $sales->sum('total_amount');
        $totalPayments  = (float) $sales->sum(fn(Sale $s) => $this->depositAtSale($s))
                        + (float) $activePayments->sum('amount');

        $summary = [
            'total_purchases' => $totalPurchases,
            'total_payments'  => $totalPayments,
            'total_discount'  => (float) $sales->sum(fn($s) => $s->discount_amount ?? 0),
            // Solde de fin de période : ouverture + achats − règlements.
            'balance'         => max(0.0, $openingBalance + $totalPurchases - $totalPayments),
        ];

        return compact('openingBalance', 'movements', 'sales', 'payments', 'summary');
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers internes
    // ──────────────────────────────────────────────────────────────

    private function computeOpeningBalance(Reseller $reseller, string $start, ?int $shopId = null): float
    {
        $base = Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $reseller->id)
            ->where('payment_status', '!=', 'cancelled')
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->where('created_at', '<', $start);

        $salesBefore    = (float) (clone $base)->sum('total_amount');
        $depositsBefore = (float) (clone $base)->get(['id', 'amount_given', 'amount_paid', 'total_amount'])
            ->sum(fn(Sale $s) => $this->depositAtSale($s));
        $paymentsBefore = (float) $reseller->payments()
            ->whereNull('cancelled_at')
            ->where('created_at', '<', $start)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->sum('amount');

        return max(0.0, $salesBefore - $depositsBefore - $paymentsBefore);
    }

    /**
     * Argent versé AU MOMENT de la vente. amount_given n'est jamais modifié par les
     * règlements ultérieurs (contrairement à amount_paid) ; plafonné au total pour
     * la monnaie rendue. Anciennes ventes sans amount_given : amount_paid.
     */
    private function depositAtSale(Sale $sale): float
    {
        $given = $sale->amount_given ?? $sale->amount_paid;

        return max(0.0, min((float) $given, (float) $sale->total_amount));
    }

    private function buildMovements(Collection $sales, Collection $payments, float $openingBalance = 0.0): Collection
    {
        $movements = collect();

        foreach ($sales as $sale) {
            $products  = $sale->items->map(fn($item) => [
                'name'       => $item->product->name ?? 'Produit supprimé',
                'quantity'   => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount'   => (float) ($item->discount ?? 0),
                'total'      => (float) $item->total_price,
            ])->toArray();

            $shopLabel = $sale->shop?->name ?? '—';

            $movements->push([
                'date'          => $sale->created_at,
                'sort_priority' => 0, // sale toujours avant son ACP à même timestamp
                'sort_group'    => $sale->id, // l'ACP suit SA vente, même si d'autres ventes ont le même timestamp
                'type'          => 'sale',
                'reference'     => $sale->invoice_number ?? ('VTE-' . $sale->id),
                'sale_id'       => $sale->id,
                'description'   => count($sale->items) . ' article(s)',
                'products'      => $products,
                'shop'          => $shopLabel,
                'debit'         => (float) $sale->total_amount,
                'credit'        => 0.0,
            ]);

            $deposit = $this->depositAtSale($sale);
            if ($deposit > 0) {
                $movements->push([
                    'date'          => $sale->created_at,
                    'sort_priority' => 1, // ACP après la vente à même timestamp
                    'sort_group'    => $sale->id,
                    'type'          => 'payment',
                    'reference'     => 'ACP-' . $sale->id,
                    'description'   => 'Acompte versé à la vente ' . ($sale->invoice_number ?? ('VTE-' . $sale->id)),
                    'shop'          => $shopLabel,
                    'debit'         => 0.0,
                    'credit'        => $deposit,
                ]);
            }
        }

        // Règlements de créance, chacun à sa date (ils ne sont plus comptés via
        // amount_paid ci-dessus : aucun double comptage).
        foreach ($payments as $payment) {
            $movements->push([
                'date'          => $payment->created_at,
                'sort_priority' => 2,
                'sort_group'    => PHP_INT_MAX, // après les ventes du même instant
                'type'          => 'payment',
                'reference'     => 'PAY-' . str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT),
                'description'   => 'Règlement — ' . $payment->payment_method_label,
                'shop'          => $payment->shop?->name ?? '—',
                'debit'         => 0.0,
                'credit'        => (float) $payment->amount,
            ]);
        }

        // Tri ascendant stable : date, puis vente (sort_group), puis sort_priority (sale=0 avant son ACP=1) :
        // chaque vente est immédiatement suivie de son acompte, même quand plusieurs ventes partagent le même created_at.
        $balance = $openingBalance;
        $withBalance = $movements->sortBy([['date', 'asc'], ['sort_group', 'asc'], ['sort_priority', 'asc']])->values()->map(function ($m) use (&$balance) {
            if ($m['type'] === 'sale') {
                $balance += $m['debit'];
            } else {
                $balance = max(0.0, $balance - $m['credit']);
            }
            $m['running_balance'] = $balance;
            return $m;
        });

        return $withBalance->sortByDesc('date')->values();
    }
}

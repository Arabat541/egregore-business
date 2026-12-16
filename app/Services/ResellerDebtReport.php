<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** État des créances : une ligne par revendeur, de la plus grosse dette à la plus petite. */
final class ResellerDebtReport
{
    /**
     * @param Builder<\App\Models\Reseller> $resellers revendeurs déjà filtrés
     * @param int|null $shopId boutique choisie : dette et paiements de cette boutique seulement
     * @return Collection company_name, contact_name, phone, credit_limit, debt, over_limit, oldest_due_at, last_payment_at
     */
    public function rows(Builder $resellers, ?int $shopId): Collection
    {
        $dueSales = fn ($q) => $q->withoutGlobalScope('shop')
            ->where('amount_due', '>', 0)
            ->where('payment_status', '!=', 'cancelled')
            ->when($shopId, fn ($s) => $s->where('shop_id', $shopId));

        return $resellers
            ->withSum(['sales as shop_debt' => $dueSales], 'amount_due')
            ->withMin(['sales as oldest_due_at' => $dueSales], 'created_at')
            ->withMax(['payments as last_payment_at' => fn ($q) => $q->whereNull('cancelled_at')
                ->when($shopId, fn ($p) => $p->where('shop_id', $shopId))], 'created_at')
            ->get()
            ->map(function ($r) use ($shopId) {
                // Sans boutique : la dette officielle du revendeur (toutes boutiques).
                $debt = $shopId ? (float) $r->getAttribute('shop_debt') : (float) $r->current_debt;

                return (object) [
                    'company_name'    => $r->company_name,
                    'contact_name'    => $r->contact_name,
                    'phone'           => $r->phone,
                    'credit_limit'    => (float) $r->credit_limit,
                    'debt'            => $debt,
                    'over_limit'      => (float) $r->credit_limit > 0 && (float) $r->current_debt > (float) $r->credit_limit,
                    'oldest_due_at'   => $r->getAttribute('oldest_due_at') ? Carbon::parse($r->getAttribute('oldest_due_at')) : null,
                    'last_payment_at' => $r->getAttribute('last_payment_at') ? Carbon::parse($r->getAttribute('last_payment_at')) : null,
                ];
            })
            ->sortByDesc('debt')
            ->values();
    }
}

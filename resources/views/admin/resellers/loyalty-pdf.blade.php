@extends('layouts.pdf', [
    'title' => 'Rapport de fidélité ' . $year,
    'subtitle' => 'Programme de fidélité réparateurs — ' . $rows->count() . ' réparateur(s) actif(s)',
    'pdfShop' => \App\Models\Shop::find(request()->integer('shop_id')),
    'meta' => $filterLabels,
])

@section('content')
@php
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $methods = ['cash' => 'Espèces', 'mobile_money' => 'Mobile Money', 'bank_transfer' => 'Virement', 'credit' => 'Déduit de la dette'];
    $tiers = ['bronze' => 'Bronze', 'silver' => 'Argent', 'gold' => 'Or', 'platinum' => 'Platine', 'diamond' => 'Diamant'];
@endphp
<div class="kpi-bar">
        <div class="kpi"><div class="kpi-value">{{ $stats['active_resellers'] }}</div><div class="kpi-label">Réparateurs actifs</div></div>
        <div class="kpi kpi-accent"><div class="kpi-value">{{ $f($stats['total_revenue']) }} F</div><div class="kpi-label">CA de l'année</div></div>
        <div class="kpi kpi-warn"><div class="kpi-value">{{ $f($stats['total_bonus']) }} F</div><div class="kpi-label">Bonus calculés</div></div>
        <div class="kpi kpi-pos"><div class="kpi-value">{{ $f($stats['paid_bonus']) }} F</div><div class="kpi-label">Bonus déjà versés</div></div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Réparateur</th>
                <th class="num" style="width:15%">CA annuel</th>
                <th class="num" style="width:15%">CA payé</th>
                <th style="width:10%">Niveau</th>
                <th class="num" style="width:7%">Taux</th>
                <th class="num" style="width:12%">Bonus</th>
                <th style="width:11%">Statut</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td><strong>{{ $r['company_name'] }}</strong>@if($r['contact_name'])<br><span class="muted">{{ $r['contact_name'] }}</span>@endif</td>
                    <td class="num">{{ $f($r['total_purchases']) }} F</td>
                    <td class="num">{{ $f($r['total_paid']) }} F</td>
                    <td>{{ $r['tier_label'] }}</td>
                    <td class="num">{{ $r['rate'] }}%</td>
                    <td class="num"><strong>{{ $f($r['bonus']) }} F</strong></td>
                    <td>
                        @if($r['is_paid'])<span class="pos bold">Versé</span>
                        @elseif($r['bonus'] > 0) À verser
                        @else — @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">Aucun réparateur actif.</td></tr>
            @endforelse
        </tbody>
        @if($rows->isNotEmpty())
        <tfoot>
            <tr>
                <td>TOTAL</td>
                <td class="num">{{ $f($stats['total_revenue']) }} F</td>
                <td class="num">{{ $f($stats['total_paid_revenue']) }} F</td>
                <td colspan="2"></td>
                <td class="num">{{ $f($stats['total_bonus']) }} F</td>
                <td></td>
            </tr>
        </tfoot>
        @endif
    </table>
    <div class="note">
        Le niveau et le bonus portent sur le CA payé de l'année.
        @if($shopFiltered) Filtre boutique : seuls les réparateurs ayant acheté dans cette boutique sont listés, mais leurs achats, montants payés et bonus sont comptés toutes boutiques confondues. @endif
    </div>

    @if($bonusHistory->isNotEmpty())
        <div class="section-title">Bonus versés en {{ $year }}</div>
        <table>
            <thead>
                <tr>
                    <th style="width:11%">Date</th>
                    <th>Réparateur</th>
                    <th class="num" style="width:14%">CA annuel</th>
                    <th style="width:9%">Niveau</th>
                    <th class="num" style="width:7%">Taux</th>
                    <th class="num" style="width:12%">Montant</th>
                    <th style="width:14%">Versé en</th>
                    <th style="width:13%">Par</th>
                </tr>
            </thead>
            <tbody>
                @foreach($bonusHistory as $b)
                    <tr>
                        <td class="nowrap">{{ $b->paid_at?->format('d/m/Y') ?? '—' }}</td>
                        <td>{{ $b->reseller->company_name ?? '—' }}</td>
                        <td class="num">{{ $f($b->yearly_purchases) }} F</td>
                        <td>{{ $tiers[$b->tier] ?? 'Bronze' }}</td>
                        <td class="num">{{ str_replace('.', ',', (string) ((float) $b->bonus_rate)) }}%</td>
                        <td class="num"><strong>{{ $f($b->bonus_amount) }} F</strong></td>
                        <td>{{ $methods[$b->payment_method] ?? ($b->payment_method ?: '—') }}</td>
                        <td>{{ $b->paidBy->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection

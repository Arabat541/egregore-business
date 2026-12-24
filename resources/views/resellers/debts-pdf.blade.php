@extends('layouts.pdf', [
    'title' => 'État des créances revendeurs',
    'subtitle' => $rows->count() . ' revendeur(s)',
    'pdfShop' => \App\Models\Shop::find($shopId),
    'meta' => $filterLabels,
])

@section('content')
<div class="kpi-bar">
        <div class="kpi kpi-neg">
            <div class="kpi-value">{{ number_format($rows->sum('debt'), 0, ',', ' ') }} F</div>
            <div class="kpi-label">Total dû{{ $shopId ? ' à la boutique' : '' }}</div>
        </div>
        <div class="kpi">
            <div class="kpi-value">{{ $rows->where('debt', '>', 0)->count() }}</div>
            <div class="kpi-label">Revendeurs avec dette</div>
        </div>
        <div class="kpi kpi-warn">
            <div class="kpi-value">{{ $rows->where('over_limit', true)->count() }}</div>
            <div class="kpi-label">Au-dessus de leur plafond</div>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Revendeur</th>
                <th style="width:14%">Contact</th>
                <th style="width:12%">Téléphone</th>
                <th class="num" style="width:11%">Plafond</th>
                <th class="num" style="width:12%">Dette{{ $shopId ? ' (boutique)' : '' }}</th>
                <th style="width:14%">Plus ancienne facture due</th>
                <th style="width:11%">Dernier paiement</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td><strong>{{ $r->company_name }}</strong>@if($r->over_limit) <span class="neg bold">— plafond dépassé</span>@endif</td>
                    <td>{{ $r->contact_name }}</td>
                    <td class="nowrap">{{ $r->phone }}</td>
                    <td class="num">{{ $r->credit_limit > 0 ? number_format($r->credit_limit, 0, ',', ' ') . ' F' : '—' }}</td>
                    <td class="num {{ $r->debt > 0 ? 'neg bold' : '' }}">{{ number_format($r->debt, 0, ',', ' ') }} F</td>
                    <td>
                        @if($r->oldest_due_at)
                            {{ $r->oldest_due_at->format('d/m/Y') }}
                            <span class="muted">({{ (int) $r->oldest_due_at->startOfDay()->diffInDays(now()->startOfDay()) }} j)</span>
                        @else — @endif
                    </td>
                    <td>{{ $r->last_payment_at?->format('d/m/Y') ?? 'Jamais' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">Aucun revendeur avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($rows->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="4">TOTAL</td>
                <td class="num">{{ number_format($rows->sum('debt'), 0, ',', ' ') }} F</td>
                <td colspan="2"></td>
            </tr>
        </tfoot>
        @endif
    </table>
    <p class="note">
        @if($shopId)
            Dette = factures non soldées dans cette boutique. « Plafond dépassé » compare la dette totale du revendeur (toutes boutiques) à son plafond.
        @else
            Dette = dette totale du revendeur, toutes boutiques.
        @endif
    </p>
@endsection

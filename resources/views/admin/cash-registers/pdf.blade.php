@extends('layouts.pdf', [
    'title' => 'Rapport des caisses',
    'subtitle' => 'Ouvertures et fermetures · Soldes · Écarts',
    'pdfShop' => $shop,
    'meta' => [
        ($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : 'Toutes les dates',
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
        request()->boolean('with_gap') ? 'Caisses avec écart seulement' : null,
        $cashRegisters->count() . ' caisse(s)',
    ],
])

@push('pdf-styles')
tbody tr.row-open td { background: #eaf6ef; }
@endpush

@section('content')
{{-- KPIs --}}
<div class="kpi-bar">
    <div class="kpi">
        <div class="kpi-value">{{ $cashRegisters->count() }}</div>
        <div class="kpi-label">Caisses</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totalIncome, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Total entrées</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalExpense, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Total sorties</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($totalPositive, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Excédents cumulés</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format(abs($totalNegative), 0, ',', ' ') }} F</div>
        <div class="kpi-label">Déficits cumulés</div>
    </div>
    <div class="kpi {{ $totalDiff >= 0 ? 'kpi-pos' : 'kpi-neg' }}">
        <div class="kpi-value">{{ ($totalDiff > 0 ? '+' : '') . number_format($totalDiff, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Écart net</div>
    </div>
</div>

{{-- Table --}}
<table>
    <thead>
        <tr>
            <th style="width:7%">Date</th>
            <th style="width:12%">Caissière</th>
            @if(!$shop)<th style="width:8%">Boutique</th>@endif
            <th style="width:6%">Ouverture</th>
            <th style="width:6%">Fermeture</th>
            <th class="num" style="width:9%">Solde ouvert. (F)</th>
            <th class="num" style="width:9%">+ Entrées (F)</th>
            <th class="num" style="width:9%">− Sorties (F)</th>
            <th class="num" style="width:9%">Solde attendu (F)</th>
            <th class="num" style="width:9%">Solde déclaré (F)</th>
            <th class="num" style="width:7%">Écart (F)</th>
            <th class="num" style="width:5%">Transac.</th>
            <th style="width:6%">Statut</th>
        </tr>
    </thead>
    <tbody>
    @forelse($cashRegisters as $cr)
    <tr class="{{ $cr->status === 'open' ? 'row-open' : '' }}">
        <td>
            <strong>{{ $cr->date->format('d/m/Y') }}</strong>
            @if($cr->date->isToday()) <em class="small muted">(auj.)</em>@endif
        </td>
        <td>{{ $cr->user?->name ?? 'N/A' }}</td>
        @if(!$shop)<td>{{ $cr->shop?->name ?? '—' }}</td>@endif
        <td>{{ $cr->opened_at?->format('H:i') ?? '—' }}</td>
        <td>{{ $cr->closed_at?->format('H:i') ?? '—' }}</td>
        <td class="num">{{ number_format($cr->opening_balance, 0, ',', ' ') }}</td>
        <td class="num pos">{{ number_format($cr->total_income, 0, ',', ' ') }}</td>
        <td class="num neg">{{ number_format($cr->total_expense, 0, ',', ' ') }}</td>
        <td class="num"><strong>{{ number_format($cr->calculated_balance, 0, ',', ' ') }}</strong></td>
        <td class="num">
            @if($cr->closing_balance !== null)
                {{ number_format($cr->closing_balance, 0, ',', ' ') }}
            @else
                <span class="muted">—</span>
            @endif
        </td>
        <td class="num">
            @if($cr->difference !== null)
                @if($cr->difference > 0)
                    <span class="pos bold">+{{ number_format($cr->difference, 0, ',', ' ') }}</span>
                @elseif($cr->difference < 0)
                    <span class="neg bold">{{ number_format($cr->difference, 0, ',', ' ') }}</span>
                @else
                    <span class="pos">0</span>
                @endif
            @else
                <span class="muted">—</span>
            @endif
        </td>
        <td class="num">{{ $cr->transactions->count() }}</td>
        <td class="small">
            @if($cr->status === 'open')
                <span class="pos bold">Ouverte</span>
            @else
                <span class="muted">Fermée</span>
            @endif
        </td>
    </tr>
    @empty
    <tr>
        <td colspan="{{ $shop ? 12 : 13 }}" class="empty">
            Aucune caisse trouvée.
        </td>
    </tr>
    @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="{{ $shop ? 4 : 5 }}">TOTAL ({{ $cashRegisters->count() }} caisses)</td>
            <td class="num">{{ number_format($cashRegisters->sum('opening_balance'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totalIncome, 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($totalExpense, 0, ',', ' ') }}</td>
            <td class="num"></td>
            <td class="num">{{ number_format($cashRegisters->whereNotNull('closing_balance')->sum('closing_balance'), 0, ',', ' ') }}</td>
            <td class="num">{{ ($totalDiff > 0 ? '+' : '') . number_format($totalDiff, 0, ',', ' ') }}</td>
            <td class="num">{{ $cashRegisters->sum(fn($cr) => $cr->transactions->count()) }}</td>
            <td></td>
        </tr>
    </tfoot>
</table>

@if($totalNegative < 0)
<div class="notice">
    <strong>Note écarts :</strong>
    Excédents : +{{ number_format($totalPositive, 0, ',', ' ') }} F —
    Déficits : {{ number_format($totalNegative, 0, ',', ' ') }} F —
    Écart net : {{ ($totalDiff > 0 ? '+' : '') . number_format($totalDiff, 0, ',', ' ') }} F
</div>
@endif
@endsection

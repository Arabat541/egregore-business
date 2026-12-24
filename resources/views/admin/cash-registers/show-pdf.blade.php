@extends('layouts.pdf', [
    'title' => 'Détail de caisse — ' . $cashRegister->date->format('d/m/Y'),
    'subtitle' => $cashRegister->user?->name ?? 'N/A',
    'pdfShop' => $cashRegister->shop,
    'meta' => [
        $cashRegister->status === 'open' ? 'Caisse ouverte' : 'Caisse fermée',
        $cashRegister->opened_at ? 'Ouverture ' . $cashRegister->opened_at->format('H:i') . ($cashRegister->closed_at ? ' · Fermeture ' . $cashRegister->closed_at->format('H:i') : '') : null,
        $transactions->count() . ' transaction(s)',
    ],
])

@push('pdf-styles')
.totals-block { display: table; width: 100%; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 4px; margin-bottom: 10px; }
.total-cell, .separator { display: table-cell; text-align: center; vertical-align: middle; padding: 7px 4px; }
.separator { font-size: 12px; color: #6c757d; }
.total-cell-value { font-size: 11px; font-weight: bold; white-space: nowrap; }
.total-cell-value.accent { color: #0d6efd; }
.total-cell-label { font-size: 7.5px; color: #6c757d; }
@endpush

@section('content')
{{-- Totals summary bar --}}
<div class="totals-block">
    <div class="total-cell">
        <div class="total-cell-value">{{ number_format($cashRegister->opening_balance, 0, ',', ' ') }} F</div>
        <div class="total-cell-label">Fond d'ouverture</div>
    </div>
    <div class="separator">+</div>
    <div class="total-cell">
        <div class="total-cell-value pos">{{ number_format($cashRegister->total_income, 0, ',', ' ') }} F</div>
        <div class="total-cell-label">Entrées</div>
    </div>
    <div class="separator">−</div>
    <div class="total-cell">
        <div class="total-cell-value neg">{{ number_format($cashRegister->total_expense, 0, ',', ' ') }} F</div>
        <div class="total-cell-label">Sorties</div>
    </div>
    <div class="separator">=</div>
    <div class="total-cell">
        <div class="total-cell-value accent">{{ number_format($cashRegister->calculated_balance, 0, ',', ' ') }} F</div>
        <div class="total-cell-label">Solde attendu</div>
    </div>
    @if($cashRegister->closing_balance !== null)
    <div class="separator">≠</div>
    <div class="total-cell">
        <div class="total-cell-value">{{ number_format($cashRegister->closing_balance, 0, ',', ' ') }} F</div>
        <div class="total-cell-label">Solde déclaré</div>
    </div>
    <div class="separator">→</div>
    <div class="total-cell">
        @if($cashRegister->difference > 0)
        <div class="total-cell-value pos">+{{ number_format($cashRegister->difference, 0, ',', ' ') }} F</div>
        @elseif($cashRegister->difference < 0)
        <div class="total-cell-value neg">{{ number_format($cashRegister->difference, 0, ',', ' ') }} F</div>
        @else
        <div class="total-cell-value pos">0 F</div>
        @endif
        <div class="total-cell-label">Écart</div>
    </div>
    @endif
</div>

{{-- Notes --}}
@if($cashRegister->opening_notes || $cashRegister->closing_notes)
<div class="notice">
    @if($cashRegister->opening_notes)
        <strong>Note d'ouverture :</strong> {{ $cashRegister->opening_notes }}<br>
    @endif
    @if($cashRegister->closing_notes)
        <strong>Note de fermeture :</strong> {{ $cashRegister->closing_notes }}
    @endif
</div>
@endif

{{-- Par catégorie --}}
@if($byCategory->count() > 0)
<div class="section-title">Résumé par catégorie</div>
<table>
    <thead>
        <tr>
            <th>Catégorie</th>
            <th class="num">Nb transac.</th>
            <th class="num">Entrées (F)</th>
            <th class="num">Sorties (F)</th>
            <th class="num">Net (F)</th>
        </tr>
    </thead>
    <tbody>
    @foreach($byCategory as $cat => $data)
    <tr>
        <td>
            {{ (new \App\Models\CashTransaction(['category' => $cat]))->category_label }}
        </td>
        <td class="num">{{ $data['count'] }}</td>
        <td class="num pos">{{ number_format($data['income'], 0, ',', ' ') }}</td>
        <td class="num neg">{{ number_format($data['expense'], 0, ',', ' ') }}</td>
        <td class="num bold {{ ($data['income'] - $data['expense']) >= 0 ? 'pos' : 'neg' }}">
            {{ ($data['income'] - $data['expense']) > 0 ? '+' : '' }}{{ number_format($data['income'] - $data['expense'], 0, ',', ' ') }}
        </td>
    </tr>
    @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>TOTAL</td>
            <td class="num">{{ $transactions->count() }}</td>
            <td class="num">{{ number_format($byCategory->sum('income'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($byCategory->sum('expense'), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($byCategory->sum('income') - $byCategory->sum('expense'), 0, ',', ' ') }}</td>
        </tr>
    </tfoot>
</table>
@endif

{{-- Transactions list --}}
<div class="section-title">Détail des transactions ({{ $transactions->count() }})</div>
<table>
    <thead>
        <tr>
            <th style="width:7%">Heure</th>
            <th style="width:10%">Type</th>
            <th style="width:16%">Catégorie</th>
            <th style="width:35%">Description</th>
            <th style="width:12%">Mode</th>
            <th class="num" style="width:20%">Montant (F)</th>
        </tr>
    </thead>
    <tbody>
    @forelse($transactions as $tx)
    @php $isIncome = $tx->type === \App\Models\CashTransaction::TYPE_INCOME; @endphp
    <tr>
        <td class="nowrap">{{ $tx->created_at->format('H:i:s') }}</td>
        <td class="bold {{ $isIncome ? 'pos' : 'neg' }}">{{ $tx->type_label }}</td>
        <td>{{ $tx->category_label }}</td>
        <td>{{ $tx->description ?? '—' }}</td>
        <td>{{ $tx->payment_method ? $tx->payment_method_label : '—' }}</td>
        <td class="num {{ $isIncome ? 'pos' : 'neg' }}">{{ $isIncome ? '+' : '−' }}{{ number_format($tx->amount, 0, ',', ' ') }}</td>
    </tr>
    @empty
    <tr>
        <td colspan="6" class="empty">Aucune transaction enregistrée.</td>
    </tr>
    @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5">Mouvement net (entrées − sorties)</td>
            <td class="num">
                @php $net = $byCategory->sum('income') - $byCategory->sum('expense'); @endphp
                {{ $net > 0 ? '+' : '' }}{{ number_format($net, 0, ',', ' ') }} F
            </td>
        </tr>
    </tfoot>
</table>

@if($cashRegister->closing_balance !== null && $cashRegister->difference < 0)
<div class="notice notice-neg">
    <strong>Écart négatif :</strong>
    Solde attendu {{ number_format($cashRegister->calculated_balance, 0, ',', ' ') }} F —
    Solde déclaré {{ number_format($cashRegister->closing_balance, 0, ',', ' ') }} F —
    Déficit de {{ number_format(abs($cashRegister->difference), 0, ',', ' ') }} F.
    Veuillez vérifier les transactions.
</div>
@endif
@endsection

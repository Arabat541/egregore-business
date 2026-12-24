@extends('layouts.pdf', [
    'title' => 'Rapport des dépenses',
    'subtitle' => 'Liste et synthèse des dépenses enregistrées',
    'pdfShop' => $shop,
    'meta' => [
        ($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : 'Toutes les dates',
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
    ],
])

@section('content')
<div class="kpi-bar">
    <div class="kpi">
        <div class="kpi-value">{{ $expenses->count() }}</div>
        <div class="kpi-label">Dépenses</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalApproved, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Montant approuvé</div>
    </div>
    <div class="kpi kpi-warn">
        <div class="kpi-value">{{ number_format($totalPending, 0, ',', ' ') }} F</div>
        <div class="kpi-label">En attente</div>
    </div>
    <div class="kpi">
        <div class="kpi-value">{{ number_format($totalAll, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Total, rejetées comprises</div>
    </div>
</div>

    <div class="section-title">Par catégorie (approuvées)</div>
    <table>
        <thead><tr><th>Catégorie</th><th class="num">Nb</th><th class="num">Montant (F)</th></tr></thead>
        <tbody>
        @foreach($byCategory as $cat => $data)
        <tr>
            <td>{{ $cat }}</td>
            <td class="num">{{ $data['count'] }}</td>
            <td class="num">{{ number_format($data['total'], 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td>TOTAL</td>
                <td class="num">{{ $byCategory->sum('count') }}</td>
                <td class="num">{{ number_format($byCategory->sum('total'), 0, ',', ' ') }}</td>
            </tr>
        </tfoot>
    </table>

<div class="section-title">Détail des dépenses ({{ $expenses->count() }} entrées)</div>
<table>
    <thead>
        <tr>
            <th style="width:8%">Date</th>
            <th style="width:10%">Réf.</th>
            <th style="width:22%">Description</th>
            <th style="width:14%">Catégorie</th>
            <th style="width:14%">Bénéficiaire</th>
            <th style="width:10%">Mode</th>
            <th class="num" style="width:12%">Montant (F)</th>
            <th style="width:10%">Statut</th>
        </tr>
    </thead>
    <tbody>
    @forelse($expenses as $expense)
    <tr>
        <td class="nowrap">{{ \Carbon\Carbon::parse($expense->expense_date)->format('d/m/Y') }}</td>
        <td class="nowrap">{{ $expense->reference ?? '—' }}</td>
        <td>{{ \Illuminate\Support\Str::limit($expense->description, 80) }}</td>
        <td>{{ $expense->category->name ?? '—' }}</td>
        <td>{{ \Illuminate\Support\Str::limit($expense->beneficiary ?? '—', 40) }}</td>
        <td>{{ $expense->payment_method ? $expense->payment_method_label : '—' }}</td>
        <td class="num">{{ number_format($expense->amount, 0, ',', ' ') }}</td>
        <td class="{{ $expense->status === 'approved' ? 'pos' : ($expense->status === 'pending' ? 'warn' : 'neg') }}">
            {{ $expense->status_label }}
        </td>
    </tr>
    @empty
    <tr><td colspan="8" class="empty">Aucune dépense trouvée.</td></tr>
    @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="6">TOTAL ({{ $expenses->count() }} dépenses)</td>
            <td class="num">{{ number_format($totalAll, 0, ',', ' ') }}</td>
            <td></td>
        </tr>
    </tfoot>
</table>
@endsection

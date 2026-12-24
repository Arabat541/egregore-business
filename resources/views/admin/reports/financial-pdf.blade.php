@extends('layouts.pdf', [
    'title' => 'Rapport financier',
    'subtitle' => 'Revenus · Dépenses · Marge brute · Impact S.A.V',
    'pdfShop' => $shop,
    'meta' => [
        \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' — ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
    ],
])

@section('content')
<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ number_format($salesRevenue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">CA Ventes</div>
    </div>
    <div class="kpi kpi-pos">
        <div class="kpi-value">{{ number_format($repairsRevenue, 0, ',', ' ') }} F</div>
        <div class="kpi-label">CA Réparations</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($savTotalImpact, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Impact S.A.V</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalExpenses, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Dépenses</div>
    </div>
    <div class="kpi {{ $finalNetProfit >= 0 ? 'kpi-pos' : 'kpi-neg' }}">
        <div class="kpi-value">{{ number_format($finalNetProfit, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Bénéfice net</div>
    </div>
</div>

<div class="cols">
<div class="col">
    <div class="section-title">Synthèse des revenus</div>
    <table>
        <thead><tr><th>Poste</th><th class="num">Montant (F)</th></tr></thead>
        <tbody>
            <tr><td>CA Ventes (facturé)</td><td class="num">{{ round($salesRevenue) != 0 ? '+' : '' }}{{ number_format($salesRevenue, 0, ',', ' ') }}</td></tr>
            <tr><td>CA Réparations (MO)</td><td class="num pos">{{ round($repairsRevenue) != 0 ? '+' : '' }}{{ number_format($repairsRevenue, 0, ',', ' ') }}</td></tr>
            <tr><td>Remboursements S.A.V</td><td class="num neg">{{ round($savRefunds) != 0 ? '−' : '' }}{{ number_format($savRefunds, 0, ',', ' ') }}</td></tr>
        </tbody>
        <tfoot>
            <tr><td>Revenu net</td><td class="num">{{ number_format($netRevenue, 0, ',', ' ') }}</td></tr>
        </tfoot>
    </table>

    <div class="section-title">Marge brute estimée</div>
    <table>
        <thead><tr><th>Poste</th><th class="num">Montant (F)</th></tr></thead>
        <tbody>
            <tr><td>CA Ventes</td><td class="num">{{ number_format($salesRevenue, 0, ',', ' ') }}</td></tr>
            <tr><td>Coût d'achat vendu</td><td class="num neg">{{ round($costOfGoodsSold) != 0 ? '−' : '' }}{{ number_format($costOfGoodsSold, 0, ',', ' ') }}</td></tr>
            <tr class="subtotal"><td>Marge brute ventes</td><td class="num pos">{{ number_format($grossProfit, 0, ',', ' ') }}</td></tr>
            <tr><td>% Marge</td><td class="num">{{ str_replace('.', ',', (string) $profitMargin) }} %</td></tr>
            {{-- Du résultat des ventes au bénéfice : chaque terme du calcul, pour que l'addition tombe juste. --}}
            <tr><td>CA Réparations (MO)</td><td class="num pos">{{ round($repairsRevenue) != 0 ? '+' : '' }}{{ number_format($repairsRevenue, 0, ',', ' ') }}</td></tr>
            <tr><td>Part technicien</td><td class="num neg">{{ round($technicianCommission) != 0 ? '−' : '' }}{{ number_format($technicianCommission, 0, ',', ' ') }}</td></tr>
            <tr><td>Pertes S.A.V</td><td class="num neg">{{ round($savTotalImpact) != 0 ? '−' : '' }}{{ number_format($savTotalImpact, 0, ',', ' ') }}</td></tr>
            <tr><td>Dépenses</td><td class="num neg">{{ round($totalExpenses) != 0 ? '−' : '' }}{{ number_format($totalExpenses, 0, ',', ' ') }}</td></tr>
            @if(($loyaltyBonuses ?? 0) > 0)
                <tr><td>Bonus fidélité versés</td><td class="num neg">{{ round($loyaltyBonuses) != 0 ? '−' : '' }}{{ number_format($loyaltyBonuses, 0, ',', ' ') }}</td></tr>
            @endif
        </tbody>
        <tfoot>
            <tr><td>Bénéfice net final</td><td class="num">{{ number_format($finalNetProfit, 0, ',', ' ') }}</td></tr>
        </tfoot>
    </table>
</div>
<div class="col">
    <div class="section-title">Ventes par mode de paiement</div>
    <table>
        <thead><tr><th>Mode</th><th class="num">CA total (F)</th></tr></thead>
        <tbody>
        @forelse($revenueByPayment as $row)
        <tr><td>{{ $row->payment_method_label }}</td><td class="num">{{ number_format($row->total, 0, ',', ' ') }}</td></tr>
        @empty
        <tr><td colspan="2" class="empty">Aucune vente</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr><td>TOTAL</td><td class="num">{{ number_format($revenueByPayment->sum('total'), 0, ',', ' ') }}</td></tr>
        </tfoot>
    </table>

    <div class="section-title">Dépenses par catégorie</div>
    <table>
        <thead><tr><th>Catégorie</th><th class="num">Montant (F)</th></tr></thead>
        <tbody>
        @forelse($expensesByCategory as $row)
        <tr><td>{{ $row->category->name ?? 'Sans catégorie' }}</td><td class="num">{{ number_format($row->total, 0, ',', ' ') }}</td></tr>
        @empty
        <tr><td colspan="2" class="empty">Aucune dépense</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr><td>TOTAL dépenses</td><td class="num">{{ number_format($totalExpenses, 0, ',', ' ') }}</td></tr>
        </tfoot>
    </table>
</div>
</div>
@endsection

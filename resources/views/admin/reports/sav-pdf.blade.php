@extends('layouts.pdf', [
    'title' => 'Rapport S.A.V',
    'subtitle' => 'Retours · Remboursements · Échanges · Usage interne',
    'pdfShop' => $shop,
    'meta' => [
        \Carbon\Carbon::parse($startDate)->format('d/m/Y') . ' — ' . \Carbon\Carbon::parse($endDate)->format('d/m/Y'),
        $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
        $savType ? 'Type SAV : ' . (['return' => 'Retour', 'exchange' => 'Échange', 'refund' => 'Remboursement', 'warranty' => 'Garantie', 'repair_warranty' => 'Garantie réparation', 'complaint' => 'Réclamation', 'other' => 'Autre'][$savType] ?? ucfirst($savType)) : null,
        $customerType ? 'Type client : ' . ($customerType === 'reseller' ? 'Réparateurs' : 'Clients particuliers') : null,
    ],
])

@section('content')
<div class="kpi-bar">
    <div class="kpi kpi-accent">
        <div class="kpi-value">{{ $totalTickets }}</div>
        <div class="kpi-label">Total tickets</div>
    </div>
    <div class="kpi kpi-warn">
        <div class="kpi-value">{{ $openTickets }}</div>
        <div class="kpi-label">Ouverts</div>
    </div>
    <div class="kpi kpi-neg">
        <div class="kpi-value">{{ number_format($totalRefunds, 0, ',', ' ') }} F</div>
        <div class="kpi-label">Remboursements</div>
    </div>
</div>

<div class="cols">
<div class="col">
    <div class="section-title">Tickets par type</div>
    <table>
        <thead><tr><th>Type</th><th class="num">Nb</th><th class="num">Remboursé (F)</th></tr></thead>
        <tbody>
        @foreach($ticketsByType as $row)
        @php
        $typeLabels = [
            'return' => 'Retour', 'exchange' => 'Échange', 'refund' => 'Remboursement',
            'warranty' => 'Garantie', 'repair_warranty' => 'Garantie répar.',
            'complaint' => 'Réclamation', 'other' => 'Autre'
        ];
        @endphp
        <tr>
            <td>{{ $typeLabels[$row->type] ?? ucfirst($row->type) }}</td>
            <td class="num">{{ $row->count }}</td>
            <td class="num">{{ number_format($row->total_refunds, 0, ',', ' ') }}</td>
        </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td>TOTAL</td>
                <td class="num">{{ $ticketsByType->sum('count') }}</td>
                <td class="num">{{ number_format($ticketsByType->sum('total_refunds'), 0, ',', ' ') }}</td>
            </tr>
        </tfoot>
    </table>
</div>
<div class="col">
    <div class="section-title">Tickets par statut</div>
    <table>
        <thead><tr><th>Statut</th><th class="num">Nb</th></tr></thead>
        <tbody>
        @foreach($ticketsByStatus as $row)
        @php
        $statusLabels = [
            'open' => 'Ouvert', 'in_progress' => 'En cours', 'waiting_customer' => 'Attente client',
            'waiting_parts' => 'Attente pièces', 'resolved' => 'Résolu', 'closed' => 'Fermé', 'rejected' => 'Rejeté'
        ];
        @endphp
        <tr><td>{{ $statusLabels[$row->status] ?? ucfirst($row->status) }}</td><td class="num">{{ $row->count }}</td></tr>
        @endforeach
        </tbody>
    </table>

    <div class="section-title" style="margin-top:6px">Par créateur (risque fraude)</div>
    <table>
        <thead><tr><th>Employé</th><th class="num">Tickets</th><th class="num">Remboursé (F)</th></tr></thead>
        <tbody>
        @foreach($ticketsByCreator as $row)
        <tr>
            <td>{{ $row->creator->name ?? '—' }}</td>
            <td class="num">{{ $row->total_tickets }}</td>
            <td class="num {{ $row->total_refunds > 50000 ? 'neg bold' : '' }}">
                {{ number_format($row->total_refunds, 0, ',', ' ') }}
            </td>
        </tr>
        @endforeach
        </tbody>
    </table>
</div>
</div>

<div class="section-title">Détail des remboursements et retours ({{ $recentRefunds->count() }} opérations)</div>
@if($recentRefunds->count() > 0)
<table>
    <thead>
        <tr>
            <th style="width:12%">N° Ticket</th>
            <th style="width:8%">Date</th>
            <th style="width:10%">Type</th>
            <th style="width:15%">Client</th>
            <th style="width:17%">Vente liée</th>
            <th style="width:14%">Créé par</th>
            <th class="num" style="width:12%">Remboursé (F)</th>
            <th style="width:12%">Résolution</th>
        </tr>
    </thead>
    <tbody>
    @foreach($recentRefunds as $ticket)
    <tr>
        <td class="nowrap"><strong>{{ $ticket->ticket_number }}</strong></td>
        <td class="nowrap">{{ $ticket->created_at->format('d/m/Y') }}</td>
        <td>{{ $typeLabels[$ticket->type] ?? $ticket->type }}</td>
        <td>{{ $ticket->customer->full_name ?? 'Anonyme' }}</td>
        <td class="nowrap">{{ $ticket->sale->invoice_number ?? '—' }}</td>
        <td>{{ $ticket->creator->name ?? '—' }}</td>
        <td class="num neg bold">{{ number_format($ticket->refund_amount ?? 0, 0, ',', ' ') }}</td>
        <td>{{ $ticket->resolved_at ? $ticket->resolved_at->format('d/m/Y') : '—' }}</td>
    </tr>
    @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="6">TOTAL remboursements</td>
            <td class="num">{{ number_format($recentRefunds->sum('refund_amount'), 0, ',', ' ') }}</td>
            <td></td>
        </tr>
    </tfoot>
</table>
@else
<p class="note" style="text-align:center">Aucun remboursement sur la période.</p>
@endif
@endsection

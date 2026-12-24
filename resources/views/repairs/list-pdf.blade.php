@extends('layouts.pdf', [
    'title' => $showMoney ? 'Réparations' : 'Ma liste de travail',
    'subtitle' => $repairs->count() . ' réparation(s)'
        . ($totalCount > $repairs->count() ? ' — les ' . $repairs->count() . ' plus récentes sur ' . $totalCount . ' : affinez les filtres pour tout voir' : ''),
    'pdfShop' => auth()->user()?->shop,
    'meta' => array_merge([($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : null], $filterLabels),
])

@section('content')
<table>
        <thead>
            <tr>
                <th style="width:12%">N° ticket</th>
                <th style="width:8%">Date</th>
                <th style="width:14%">Client</th>
                <th style="width:13%">Appareil</th>
                <th>Panne déclarée</th>
                @if($showMoney)<th style="width:10%">Technicien</th>@endif
                <th style="width:11%">Statut</th>
                @if($showMoney)
                    <th class="num" style="width:7%">Coût (F)</th>
                    <th class="num" style="width:7%">Payé (F)</th>
                    <th class="num" style="width:7%">Reste (F)</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($repairs as $r)
                <tr>
                    <td class="nowrap"><strong>{{ $r->repair_number }}</strong></td>
                    <td class="nowrap">{{ $r->created_at->format('d/m/Y') }}</td>
                    <td>{{ $r->customer?->full_name ?? '—' }}<br><span class="muted">{{ $r->customer?->phone }}</span></td>
                    <td>{{ trim($r->device_brand . ' ' . $r->device_model) }}</td>
                    <td>{{ \Illuminate\Support\Str::limit((string) $r->reported_issue, 90) }}</td>
                    @if($showMoney)<td>{{ $r->technician?->name ?? '—' }}</td>@endif
                    <td>{{ $r->status_label }}</td>
                    @if($showMoney)
                        <td class="num">{{ number_format((float) ($r->final_cost ?? $r->estimated_cost ?? 0), 0, ',', ' ') }}</td>
                        <td class="num">{{ number_format((float) $r->amount_paid, 0, ',', ' ') }}</td>
                        <td class="num">{{ $r->status === \App\Models\Repair::STATUS_CANCELLED ? '—' : number_format($r->remaining_amount, 0, ',', ' ') }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $showMoney ? 10 : 6 }}" class="empty">Aucune réparation avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($showMoney && $repairs->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="9">RESTE À ENCAISSER (hors annulées)</td>
                <td class="num">{{ number_format($totalRemaining, 0, ',', ' ') }} F</td>
            </tr>
        </tfoot>
        @endif
    </table>
@endsection

@extends('layouts.pdf', [
    'title' => 'Factures fournisseurs',
    'subtitle' => $orders->count() . ' facture(s)'
        . ($totalCount > $orders->count() ? ' — les ' . $orders->count() . ' plus récentes sur ' . $totalCount . ' : affinez les filtres pour tout voir' : ''),
    'pdfShop' => \App\Models\Shop::find(request()->integer('shop_id')),
    'meta' => array_merge([($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : null], $filterLabels),
])

@push('pdf-styles')
.struck { text-decoration: line-through; }
@endpush

@section('content')
<table>
        <thead>
            <tr>
                <th style="width:13%">Référence</th>
                <th style="width:9%">Date</th>
                @if($showShop)<th style="width:14%">Boutique</th>@endif
                <th>Fournisseur</th>
                <th class="num" style="width:8%">Articles</th>
                <th class="num" style="width:12%">Montant</th>
                <th style="width:11%">Statut</th>
                <th style="width:13%">Créé par</th>
            </tr>
        </thead>
        <tbody>
            @forelse($orders as $o)
                <tr>
                    <td class="nowrap"><strong>{{ $o->reference }}</strong></td>
                    <td class="nowrap">{{ $o->order_date?->format('d/m/Y') }}</td>
                    @if($showShop)<td>{{ $o->shop?->name ?? '—' }}</td>@endif
                    <td>{{ $o->supplier?->company_name ?? '—' }}</td>
                    <td class="num">{{ $o->items_count }}</td>
                    <td class="num {{ $o->status === 'cancelled' ? 'muted struck' : '' }}">{{ number_format((float) $o->total_amount, 0, ',', ' ') }} F</td>
                    <td>{{ $statusLabels[$o->status] ?? $o->status }}</td>
                    <td>{{ $o->user?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $showShop ? 8 : 7 }}" class="empty">Aucune facture avec ces filtres.</td></tr>
            @endforelse
        </tbody>
        @if($orders->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="{{ $showShop ? 5 : 4 }}">TOTAL (hors annulées)</td>
                <td class="num">{{ number_format($totalAmount, 0, ',', ' ') }} F</td>
                <td colspan="2"></td>
            </tr>
        </tfoot>
        @endif
    </table>
@endsection

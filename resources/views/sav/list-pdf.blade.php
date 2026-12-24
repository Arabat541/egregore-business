@extends('layouts.pdf', [
    'title' => 'Tickets S.A.V',
    'subtitle' => $tickets->count() . ' ticket(s)'
        . ($totalCount > $tickets->count() ? ' — les ' . $tickets->count() . ' plus récents sur ' . $totalCount . ' : affinez les filtres pour tout voir' : ''),
    'pdfShop' => $showShop ? null : \App\Models\Shop::find(auth()->user()?->hasRole('admin') ? request()->integer('shop_id') : auth()->user()?->shop_id),
    'meta' => array_merge([($dateFrom || $dateTo) ? ($dateFrom ? \Carbon\Carbon::parse($dateFrom)->format('d/m/Y') : '…') . ' — ' . ($dateTo ? \Carbon\Carbon::parse($dateTo)->format('d/m/Y') : '…') : null], $filterLabels),
])

@section('content')
<table>
        <thead>
            <tr>
                <th style="width:10%">N° ticket</th>
                <th style="width:7%">Créé le</th>
                @if($showShop)<th style="width:9%">Boutique</th>@endif
                <th style="width:9%">Type</th>
                <th style="width:13%">Client</th>
                <th style="width:12%">Produit</th>
                <th>Problème</th>
                <th style="width:6%">Priorité</th>
                <th style="width:10%">Statut</th>
                <th style="width:9%">Assigné à</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tickets as $t)
                @php
                    $client = $t->client();
                    $openDays = in_array($t->status, ['open', 'in_progress', 'waiting_customer', 'waiting_parts'], true)
                        ? (int) $t->created_at->copy()->startOfDay()->diffInDays(today()) : 0;
                @endphp
                <tr>
                    <td class="nowrap"><strong>{{ $t->ticket_number }}</strong></td>
                    <td class="nowrap">{{ $t->created_at->format('d/m/Y') }}</td>
                    @if($showShop)<td>{{ $t->shop?->name ?? '—' }}</td>@endif
                    <td>{{ $t->type_name }}</td>
                    <td>
                        @if($client)
                            {{ $client['name'] }}@if($client['reseller']) (revendeur)@endif<br><span class="muted">{{ $client['phone'] }}</span>
                        @else — @endif
                    </td>
                    <td>{{ \Illuminate\Support\Str::limit((string) ($t->product?->name ?? $t->product_name ?? '—'), 40) }}</td>
                    <td>{{ \Illuminate\Support\Str::limit((string) $t->issue_description, 90) }}</td>
                    <td class="{{ in_array($t->priority, ['urgent', 'high'], true) ? 'neg bold' : '' }}">{{ $t->priority_name }}</td>
                    <td>{{ $t->status_name }}@if($openDays > 0)<br><span class="{{ $openDays > 7 ? 'neg' : 'warn' }}">depuis {{ $openDays }} j</span>@endif</td>
                    <td>{{ $t->assignedUser?->name ?? 'Non assigné' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $showShop ? 10 : 9 }}" class="empty">Aucun ticket avec ces filtres.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection

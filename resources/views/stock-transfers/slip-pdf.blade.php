<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Bon de transfert {{ $transfer->reference }}</title>
<style>
@page { margin: 15mm 15mm 18mm 15mm; }
* { box-sizing: border-box; }
body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #222; line-height: 1.4; }
.header { display: table; width: 100%; border-bottom: 2px solid #6f42c1; padding-bottom: 10px; margin-bottom: 14px; }
.header-left, .header-right { display: table-cell; vertical-align: top; }
.header-right { text-align: right; }
.doc-title { font-size: 18px; font-weight: bold; color: #6f42c1; }
.ref { font-size: 12px; font-weight: bold; margin-top: 3px; }
.muted { color: #666; font-size: 9px; }
.route { display: table; width: 100%; margin-bottom: 14px; }
.route-box { display: table-cell; width: 45%; border: 1px solid #ddd; background: #f8f9fa; padding: 8px 10px; vertical-align: top; }
.route-arrow { display: table-cell; width: 10%; text-align: center; vertical-align: middle; font-size: 18px; color: #6f42c1; }
.box-label { font-size: 8px; text-transform: uppercase; color: #6f42c1; font-weight: bold; }
.box-value { font-size: 12px; font-weight: bold; margin-top: 2px; }
table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
thead tr { background: #6f42c1; color: #fff; }
thead th { padding: 5px 6px; text-align: left; font-size: 9px; }
thead th.num { text-align: right; }
tbody td { padding: 6px; border-bottom: 1px solid #e5e5e5; }
tbody td.num { text-align: right; }
td.fill { border: 1px solid #bbb; }
tfoot td { padding: 5px 6px; font-weight: bold; background: #f1f1f1; }
tfoot td.num { text-align: right; }
.notes { border: 1px solid #ffe08a; background: #fff8e1; padding: 6px 8px; margin-bottom: 14px; font-size: 9px; }
.signatures { display: table; width: 100%; margin-top: 20px; }
.sig { display: table-cell; width: 50%; padding: 0 10px; vertical-align: top; }
.sig-title { font-weight: bold; margin-bottom: 4px; }
.sig-line { border-bottom: 1px solid #333; height: 45px; margin-bottom: 4px; }
</style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <div class="doc-title">BON DE TRANSFERT</div>
            <div class="ref">{{ $transfer->reference }}</div>
        </div>
        <div class="header-right">
            <div>Créé le {{ $transfer->created_at->format('d/m/Y à H:i') }}</div>
            <div class="muted">par {{ $transfer->user?->name ?? '—' }}</div>
            <div style="margin-top:4px"><strong>Statut : {{ $transfer->status_label }}</strong></div>
        </div>
    </div>

    <div class="route">
        <div class="route-box">
            <div class="box-label">Boutique de départ</div>
            <div class="box-value">{{ $transfer->fromShop?->name ?? '—' }}</div>
            @if($transfer->in_transit_at)
                <div class="muted">Expédié le {{ $transfer->in_transit_at->format('d/m/Y H:i') }}{{ $transfer->sentBy ? ' par ' . $transfer->sentBy->name : '' }}</div>
            @endif
        </div>
        <div class="route-arrow">&rarr;</div>
        <div class="route-box">
            <div class="box-label">Boutique d'arrivée</div>
            <div class="box-value">{{ $transfer->toShop?->name ?? '—' }}</div>
            @if($transfer->received_at)
                <div class="muted">Reçu le {{ $transfer->received_at->format('d/m/Y H:i') }}{{ $transfer->receivedBy ? ' par ' . $transfer->receivedBy->name : '' }}</div>
            @endif
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width:5%">#</th>
                <th style="width:17%">Réf.</th>
                <th>Produit</th>
                <th class="num" style="width:12%">Qté envoyée</th>
                <th class="num" style="width:12%">Qté reçue</th>
                <th style="width:20%">Observations</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transfer->items as $i => $item)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $item->product?->sku ?? '—' }}</td>
                    <td>{{ $item->product?->name ?? 'Produit supprimé' }}</td>
                    <td class="num">{{ $item->quantity }}</td>
                    @if($item->quantity_received !== null)
                        <td class="num">{{ $item->quantity_received }}</td>
                    @else
                        <td class="fill"></td>
                    @endif
                    <td class="fill">{{ $item->notes }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3">TOTAL ({{ $transfer->items->count() }} référence(s))</td>
                <td class="num">{{ $transfer->items->sum('quantity') }}</td>
                <td class="num">{{ $transfer->items->whereNotNull('quantity_received')->isNotEmpty() ? $transfer->items->sum('quantity_received') : '' }}</td>
                <td></td>
            </tr>
        </tfoot>
    </table>

    @if($transfer->notes)
        <div class="notes"><strong>Notes :</strong> {{ $transfer->notes }}</div>
    @endif
    @if($transfer->reception_notes)
        <div class="notes"><strong>Notes de réception :</strong> {{ $transfer->reception_notes }}</div>
    @endif

    <div class="signatures">
        <div class="sig">
            <div class="sig-title">Expédié par</div>
            <div class="muted">{{ $transfer->fromShop?->name }}</div>
            <div class="sig-line"></div>
            <div class="muted">Nom, date et signature</div>
        </div>
        <div class="sig">
            <div class="sig-title">Reçu par</div>
            <div class="muted">{{ $transfer->toShop?->name }}</div>
            <div class="sig-line"></div>
            <div class="muted">Nom, date et signature</div>
        </div>
    </div>
</body>
</html>

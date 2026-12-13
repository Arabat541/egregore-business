<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Liste Inventaire {{ $inventory->reference }}</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: 'DejaVu Sans', Arial, sans-serif;
            font-size: 10px;
            line-height: 1.4;
            color: #333;
        }
        .header {
            text-align: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #333;
        }
        .header h1 {
            font-size: 18px;
            margin-bottom: 5px;
        }
        .header h2 {
            font-size: 14px;
            color: #666;
            font-weight: normal;
        }
        .info-block {
            display: flex;
            justify-content: space-between;
            margin-bottom: 15px;
            font-size: 9px;
        }
        .info-left, .info-right {
            width: 48%;
        }
        .info-box {
            background: #f5f5f5;
            padding: 10px;
            border-radius: 5px;
            margin-bottom: 10px;
        }
        .info-box strong {
            display: block;
            margin-bottom: 5px;
            font-size: 10px;
        }

        .category-header {
            background: #333;
            color: white;
            padding: 6px 10px;
            font-weight: bold;
            font-size: 11px;
            margin-top: 10px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 0;
        }
        th, td {
            border: 1px solid #ccc;
            padding: 6px 8px;
            text-align: left;
        }
        th {
            background: #e9e9e9;
            font-weight: bold;
            font-size: 9px;
        }
        td {
            font-size: 9px;
        }
        .text-center {
            text-align: center;
        }
        .text-right {
            text-align: right;
        }
        .col-product { width: 44%; }
        .col-sku { width: 14%; }
        .col-num { width: 11%; text-align: center; }
        .col-notes { width: 20%; }
        td { height: 16px; }
        .footer {
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px solid #ccc;
            font-size: 9px;
        }
        .signature-block {
            margin-top: 30px;
            display: flex;
            justify-content: space-between;
        }
        .signature-box {
            width: 45%;
            text-align: center;
        }
        .signature-line {
            border-bottom: 1px solid #333;
            margin-top: 40px;
            margin-bottom: 5px;
        }
        .page-break {
            page-break-after: always;
        }
        .summary {
            margin-top: 10px;
            font-size: 10px;
        }
        .summary strong {
            color: #333;
        }
        @page {
            margin: 15mm;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $shopName }}</h1>
        <h2>FICHE D'INVENTAIRE - {{ $inventory->reference }}</h2>
    </div>

    <table style="width: 100%; border: none; margin-bottom: 15px;">
        <tr>
            <td style="border: none; width: 50%; vertical-align: top;">
                <div class="info-box">
                    <strong>Informations inventaire</strong>
                    <div>Référence: {{ $inventory->reference }}</div>
                    <div>Boutique: {{ $inventory->shop->name }}</div>
                    <div>Créé par: {{ $inventory->user->name }}</div>
                    <div>Date: {{ $inventory->created_at->format('d/m/Y à H:i') }}</div>
                </div>
            </td>
            <td style="border: none; width: 50%; vertical-align: top;">
                <div class="info-box">
                    <strong>Récapitulatif</strong>
                    <div>Nombre total de produits: <strong>{{ $items->count() }}</strong></div>
                    <div>Nombre de catégories: <strong>{{ $itemsByCategory->count() }}</strong></div>
                    <div>Statut: <strong>{{ strtoupper($inventory->status_label) }}</strong></div>
                </div>
            </td>
        </tr>
    </table>

    <p style="margin-bottom: 10px; font-style: italic; font-size: 9px;">
        Instructions: Comptez chaque produit physiquement et notez la quantité dans la colonne "Physique". 
        Utilisez la colonne "Notes" pour tout commentaire (produit endommagé, mal placé, etc.).
    </p>

    {{-- Tableaux légers, par blocs de 25 lignes : DomPDF est lent sur les grands tableaux. --}}
    @foreach($itemsByCategory as $categoryName => $categoryItems)
        <div class="category-header">
            {{ $categoryName }} ({{ $categoryItems->count() }} produit{{ $categoryItems->count() > 1 ? 's' : '' }})
        </div>
        @foreach($categoryItems->chunk(25) as $chunk)
        <table>
            @if($loop->first)
            <tr>
                <th class="col-product">Produit</th>
                <th class="col-sku">Code</th>
                <th class="col-num">Théorique</th>
                <th class="col-num">Physique</th>
                <th class="col-notes">Notes</th>
            </tr>
            @endif
            @foreach($chunk as $item)
            <tr>
                <td class="col-product">{{ $item->product->name }}</td>
                <td class="col-sku">{{ $item->product->sku }}</td>
                <td class="col-num"><strong>{{ $item->theoretical_quantity }}</strong></td>
                <td class="col-num"></td>
                <td class="col-notes"></td>
            </tr>
            @endforeach
        </table>
        @endforeach
    @endforeach
    <div class="footer">
        <div class="summary">
            <strong>Total: {{ $items->count() }} produit(s) à inventorier</strong>
        </div>
        
        <table style="width: 100%; border: none; margin-top: 30px;">
            <tr>
                <td style="border: none; width: 50%; text-align: center;">
                    <div>Effectué par:</div>
                    <div class="signature-line" style="width: 80%; margin: 40px auto 5px;"></div>
                    <div>Nom et signature</div>
                </td>
                <td style="border: none; width: 50%; text-align: center;">
                    <div>Date et heure de fin:</div>
                    <div class="signature-line" style="width: 80%; margin: 40px auto 5px;"></div>
                    <div>____/____/________ à ____:____</div>
                </td>
            </tr>
        </table>
    </div>

    <div style="margin-top: 20px; font-size: 8px; color: #666; text-align: center;">
        Document généré le {{ now()->format('d/m/Y à H:i') }} - {{ $shopName }}
    </div>
</body>
</html>

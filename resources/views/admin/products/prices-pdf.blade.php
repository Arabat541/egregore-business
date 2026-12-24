@extends('layouts.pdf', [
    'title' => $title,
    'subtitle' => 'Prix réparateur',
    'pdfShop' => $shop,
    'meta' => array_merge($filterLabels ?? [], [$products->count() . ' produit(s)']),
])

@section('content')
@if($shop)
        {{-- Une seule boutique --}}
        <table>
            <thead>
                <tr>
                    <th style="width:16%">SKU</th>
                    <th>Produit</th>
                    <th style="width:18%">Catégorie</th>
                    <th class="num" style="width:18%">Prix Réparateur</th>
                </tr>
            </thead>
            <tbody>
                @foreach($products as $product)
                    <tr>
                        <td class="nowrap muted">{{ $product->sku ?? '-' }}</td>
                        <td>{{ $product->name }}</td>
                        <td>{{ $product->category->name ?? '-' }}</td>
                        <td class="num bold">{{ number_format($product->reseller_price ?? $product->normal_price ?? 0, 0, ',', ' ') }} F</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="num">
            <strong>Total : {{ $products->count() }} produits</strong>
        </p>
    @else
        {{-- Toutes les boutiques --}}
        @foreach($productsByShop as $shopId => $shopProducts)
            @if(!$loop->first)
                <div style="page-break-before: always"></div>
            @endif
            
            <div class="shop-section">
                <div class="section-title">
                    {{ $shops[$shopId]->name ?? 'Boutique inconnue' }} 
                    ({{ $shops[$shopId]->code ?? '?' }})
                    - {{ $shopProducts->count() }} produits
                </div>
                
                <table>
                    <thead>
                        <tr>
                            <th style="width:16%">SKU</th>
                            <th>Produit</th>
                            <th style="width:18%">Catégorie</th>
                            <th class="num" style="width:18%">Prix Réparateur</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($shopProducts as $product)
                            <tr>
                                <td class="nowrap muted">{{ $product->sku ?? '-' }}</td>
                                <td>{{ $product->name }}</td>
                                <td>{{ $product->category->name ?? '-' }}</td>
                                <td class="num bold">{{ number_format($product->reseller_price ?? $product->normal_price ?? 0, 0, ',', ' ') }} F</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    @endif
@endsection

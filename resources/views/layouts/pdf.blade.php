{{--
    Modèle commun des PDF (DomPDF) : en-tête avec logo et identité, style partagé, pied paginé.
    Utilisation : @extends('layouts.pdf', ['title' => …, 'subtitle' => …, 'pdfShop' => ?Shop, 'meta' => [lignes]])
    et 'footerNote' pour un document remis à un tiers (remplace « Document confidentiel »).
    puis @section('content') ; CSS propre au document via @push('pdf-styles').
    DomPDF ne gère ni flex ni grid : tout est en display: table.
--}}
@php
    // Boutique du document ou du filtre ; sinon l'entreprise (même règle que les tickets).
    $pdfShop = $pdfShop ?? null;
    $identityName = $pdfShop?->name ?: \App\Models\Setting::get('company_name', 'EGREGORE BUSINESS');
    $identityContact = collect([
        $pdfShop?->address ?: ($pdfShop ? '' : \App\Models\Setting::get('company_address', '')),
        $pdfShop?->phone ?: ($pdfShop ? '' : \App\Models\Setting::get('company_phone', '')),
    ])->filter()->implode(' · ');
    $meta = array_values(array_filter($meta ?? []));
@endphp
<!DOCTYPE html>
<html lang="fr" class="pdf-charte">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>{{ $title }}</title>
<style>
@page { margin: 14mm 14mm 18mm 14mm; }
/* Ne jamais remettre à zéro la marge de la racine (ni par sélecteur étoile) : DomPDF y porte la marge @page. */
body, div, p, table, th, td, img { margin: 0; padding: 0; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #212529; line-height: 1.4; }

/* En-tête */
.pdf-header { display: table; width: 100%; border-bottom: 2px solid #0d6efd; padding-bottom: 7px; margin-bottom: 12px; }
.pdf-brand, .pdf-doc { display: table-cell; vertical-align: middle; }
.pdf-brand img { height: 40px; width: auto; vertical-align: middle; margin-right: 8px; }
.pdf-brand-text { display: inline-block; vertical-align: middle; }
.pdf-shop-name { font-size: 11px; font-weight: bold; color: #212529; }
.pdf-contact { font-size: 7.5px; color: #6c757d; margin-top: 1px; }
.pdf-doc { text-align: right; }
.pdf-title { font-size: 15px; font-weight: bold; color: #0d6efd; }
.pdf-subtitle { font-size: 8.5px; color: #495057; margin-top: 1px; }
.pdf-meta { font-size: 8px; color: #6c757d; margin-top: 1px; }

/* Pied de page, répété sur chaque page */
.pdf-footer { position: fixed; bottom: -8mm; left: 0; right: 0; display: table; width: 100%; border-top: 1px solid #dee2e6; padding-top: 4px; font-size: 7px; color: #6c757d; }
.pdf-footer-left, .pdf-footer-right { display: table-cell; }
.pdf-footer-right { text-align: right; }
/* Place réservée à « Page X / Y », écrit par AppServiceProvider en fin de rendu. */
.pdf-page-count { display: table-cell; width: 50px; }

/* Chiffres clés */
.kpi-bar { display: table; width: 100%; margin-bottom: 12px; border-collapse: separate; border-spacing: 4px 0; }
.kpi { display: table-cell; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 4px; padding: 6px 8px; text-align: center; }
.kpi-value { font-size: 12px; font-weight: bold; color: #212529; white-space: nowrap; }
.kpi-label { font-size: 7.5px; color: #6c757d; margin-top: 1px; }
.kpi-accent .kpi-value { color: #0d6efd; }
.kpi-pos .kpi-value { color: #198754; }
.kpi-neg .kpi-value { color: #dc3545; }
.kpi-warn .kpi-value { color: #fd7e14; }

/* Sections et tableaux */
.section-title { font-size: 10px; font-weight: bold; color: #0d6efd; border-bottom: 1px solid #dee2e6; padding-bottom: 3px; margin: 10px 0 6px 0; }
table { width: 100%; border-collapse: collapse; font-size: 8.5px; margin-bottom: 8px; }
thead { display: table-header-group; }
thead tr { background: #0d6efd; color: #fff; }
thead th { padding: 4px 6px; font-weight: bold; text-align: left; }
tbody tr:nth-child(even) { background: #f3f7ff; }
tbody td { padding: 3px 6px; border-bottom: 1px solid #e9ecef; }
tbody tr.subtotal td { border-top: 1px solid #adb5bd; font-weight: bold; }
tfoot tr { background: #212529; color: #fff; font-weight: bold; }
tfoot td { padding: 4px 6px; }
tr { page-break-inside: avoid; }
.num { text-align: right; white-space: nowrap; }
th.num { text-align: right; }
.nowrap { white-space: nowrap; }
.pos { color: #198754; }
.neg { color: #dc3545; }
.warn { color: #fd7e14; }
.muted { color: #6c757d; }
.small { font-size: 7.5px; }
.bold { font-weight: bold; }
.note { font-size: 7.5px; color: #6c757d; margin: 4px 0; }
.notice { background: #fff8e6; border: 1px solid #ffc107; border-radius: 3px; padding: 5px 8px; margin: 8px 0; font-size: 8px; color: #664d03; }
.notice-neg { background: #fdeeee; border-color: #dc3545; color: #842029; }
/* Bloc « annulé » : exclu des totaux */
.section-title.cancelled { color: #dc3545; border-color: #dc3545; }
table.cancelled thead tr { background: #dc3545; }
table.cancelled tbody td { color: #6c757d; }
table.cancelled tfoot tr { background: #b02a37; }
td.empty { text-align: center; color: #6c757d; padding: 8px; }
.cols { display: table; width: 100%; border-collapse: separate; border-spacing: 6px 0; }
.col { display: table-cell; width: 50%; vertical-align: top; }
/* Fiches d'information côte à côte, cases à remplir à la main, signatures */
.boxes { display: table; width: 100%; border-collapse: separate; border-spacing: 4px 0; margin-bottom: 10px; }
.box { display: table-cell; width: 50%; vertical-align: top; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 4px; padding: 6px 8px; }
.box-label { font-size: 7.5px; font-weight: bold; color: #0d6efd; }
.box-value { font-size: 11px; font-weight: bold; margin: 1px 0; }
td.fill { border: 1px solid #adb5bd; }
.signatures { display: table; width: 100%; margin-top: 18px; page-break-inside: avoid; }
.sig { display: table-cell; width: 50%; text-align: center; vertical-align: top; }
.sig-line { width: 70%; height: 40px; margin: 0 auto 3px auto; border-bottom: 1px solid #495057; }
@stack('pdf-styles')
</style>
</head>
<body>

<div class="pdf-footer">
    <div class="pdf-footer-left">EGREGORE BUSINESS — {{ $title }} · {{ $footerNote ?? 'Document confidentiel' }}</div>
    <div class="pdf-footer-right">Généré le {{ now()->format('d/m/Y à H:i') }}</div>
    <div class="pdf-page-count"></div>
</div>

<div class="pdf-header">
    <div class="pdf-brand">
        <img src="{{ public_path('images/logo.png') }}" alt="">
        <div class="pdf-brand-text">
            <div class="pdf-shop-name">{{ $identityName }}</div>
            @if($identityContact !== '')<div class="pdf-contact">{{ $identityContact }}</div>@endif
        </div>
    </div>
    <div class="pdf-doc">
        <div class="pdf-title">{{ $title }}</div>
        @if(!empty($subtitle))<div class="pdf-subtitle">{{ $subtitle }}</div>@endif
        @foreach($meta as $line)<div class="pdf-meta">{{ $line }}</div>@endforeach
    </div>
</div>

@yield('content')

</body>
</html>

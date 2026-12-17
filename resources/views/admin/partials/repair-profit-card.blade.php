{{--
    Carte « Bénéfice réparations » (tableau de bord et rapport des réparations).
    $profit : résultat de RepairProfitService::forPeriod ; $title : titre ; $note : précision facultative sous le total.
--}}
@php $fmt = fn ($v) => number_format((float) ($v ?? 0), 0, ',', ' '); @endphp
<div class="card border-success">
    <div class="card-body">
        <div class="row align-items-center g-3">
            <div class="col-md-4">
                <h6 class="text-muted mb-1"><i class="bi bi-tools me-1"></i>{{ $title }}</h6>
                <h2 class="text-success mb-1">{{ $fmt($profit['profit']) }} <small>F</small></h2>
                <small class="text-muted">{{ $profit['count'] }} réparations livrées · main d'œuvre + marge sur les pièces</small>
                @isset($note)<small class="text-muted d-block mt-1">{{ $note }}</small>@endisset
            </div>
            <div class="col-md-8">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr><td>Main d'œuvre</td><td class="text-end">{{ $fmt($profit['labor']) }} F</td></tr>
                        <tr><td>Pièces au prix normal</td><td class="text-end">{{ $fmt($profit['parts']) }} F</td></tr>
                        <tr><td>Pièces au prix d'achat</td><td class="text-end">− {{ $fmt($profit['parts_purchase']) }} F</td></tr>
                        <tr><td>Marge sur les pièces</td><td class="text-end">{{ $fmt($profit['parts_margin']) }} F</td></tr>
                        <tr class="fw-bold"><td>Moyenne par réparation</td><td class="text-end">{{ $fmt($profit['avg']) }} F</td></tr>
                        <tr><td>Part technicien ({{ $profit['tech_share_percent'] }} %, moins SAV déduit)</td><td class="text-end">− {{ $fmt($profit['tech_payout']) }} F</td></tr>
                        <tr class="fw-bold text-success"><td>Après part technicien</td><td class="text-end">{{ $fmt($profit['after_tech']) }} F</td></tr>
                    </tbody>
                </table>
                <small class="text-muted">Loyer, salaires et autres charges non inclus : voir Dépenses.</small>
            </div>
        </div>
    </div>
</div>

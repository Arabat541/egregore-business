{{-- Boutons de l'étape suivante d'une réparation (fiche, liste et barre fixe du téléphone).
     $compact : sans « Non réparable » (irréversible, gardé sur la fiche). $form : id du formulaire si le bouton est hors de celui-ci. --}}
@php $formAttr = isset($form) ? 'form="' . e($form) . '"' : ''; $compact = $compact ?? false; @endphp
@switch($repair->status)
    @case('paid_pending_diagnosis')
    @case('pending')
        <button type="submit" {!! $formAttr !!} name="status" value="in_diagnosis" class="btn btn-info">
            <i class="bi bi-search"></i> Commencer le diagnostic
        </button>
        @break
    @case('in_diagnosis')
        <button type="submit" {!! $formAttr !!} name="status" value="waiting_parts" class="btn btn-secondary">
            <i class="bi bi-hourglass"></i> En attente de pièces
        </button>
        <button type="submit" {!! $formAttr !!} name="status" value="in_repair" class="btn btn-primary">
            <i class="bi bi-wrench"></i> Commencer la réparation
        </button>
        @unless($compact)
        <button type="submit" {!! $formAttr !!} name="status" value="unrepairable" class="btn btn-danger">
            <i class="bi bi-x-circle"></i> Non réparable
        </button>
        @endunless
        @break
    @case('waiting_parts')
        <button type="submit" {!! $formAttr !!} name="status" value="in_repair" class="btn btn-primary">
            <i class="bi bi-wrench"></i> Pièces reçues, réparer
        </button>
        @break
    @case('in_repair')
        <button type="submit" {!! $formAttr !!} name="status" value="repaired" class="btn btn-success">
            <i class="bi bi-check-circle"></i> Réparation terminée
        </button>
        @break
@endswitch

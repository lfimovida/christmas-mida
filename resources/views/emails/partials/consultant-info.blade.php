{{-- Consultor responsável (atribuído → criador) + Nº de agente. Incluído nas
     caixas de detalhes dos emails internos de crédito; $relatedModel vem do
     scope do parent (BaseNotification). Passa ['paragraph' => true] nos blades
     legacy que usam linhas <p> em vez de <br>. --}}
@php
    $ciProposal = ($relatedModel ?? null) instanceof \App\Models\Proposal ? $relatedModel : null;
    $ciConsultant = $ciProposal?->responsibleConsultant();
@endphp
@if($ciConsultant)
@if(!empty($paragraph))
<p style="margin: 10px 0;"><strong>Consultor:</strong> {{ $ciConsultant->name }}</p>
@if(!empty($ciConsultant->agent_code))<p style="margin: 10px 0;"><strong>Nº Agente:</strong> {{ $ciConsultant->agent_code }}</p>@endif
@else
<strong>Consultor:</strong> {{ $ciConsultant->name }}<br>
@if(!empty($ciConsultant->agent_code))<strong>Nº Agente:</strong> {{ $ciConsultant->agent_code }}<br>@endif
@endif
@endif

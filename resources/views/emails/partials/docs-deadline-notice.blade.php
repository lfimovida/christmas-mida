{{--
    O aviso de prazo da janela documental, igual em todas as variantes do
    lembrete (primeira submissão, submissão parcial, devolução).

    Desde a LF-100081 a regra é única e sem exceções: 30 dias a contar do pedido
    de documentos e, sem a documentação completa, o processo é cancelado
    automaticamente. O cancelamento nunca pode ser surpresa, por isso o email diz
    a data exata — não só "faltam N dias" — e diz também o que acontece aos
    ficheiros já enviados, que ficam guardados.

    Só sai no nível 'normal': a partir do dia 25 o corpo do email já é todo ele
    sobre o prazo, e repeti-lo aqui seria dizer duas vezes a mesma coisa.

    Espera: $tier, $daysLeft, $deadlineDate, $what (o que falta o cliente fazer).
--}}
@if($tier === 'normal' && $daysLeft !== null)
    <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
        O prazo é de <strong>30 dias</strong> a contar do pedido de documentos{!! $deadlineDate ? ', ou seja, até <strong>' . e($deadlineDate) . '</strong>' : '' !!}.
        Ainda tens <strong>{{ $daysLeft }} {{ (int) $daysLeft === 1 ? 'dia' : 'dias' }}</strong> para {{ $what }}.
        Se nessa data a documentação não estiver completa, o processo é cancelado automaticamente — os documentos que já enviaste ficam guardados.
    </p>
@endif

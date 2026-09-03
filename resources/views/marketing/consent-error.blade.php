@extends('marketing.layout')

@section('title', 'Não foi possível concluir')
@section('heading', 'Não foi possível concluir')

@section('content')
    {{-- Endereço em lfimovida.pt: o #209 apontava para geral@lfseguros.pt, um
         domínio que a L&F não usa — quem escrevesse para lá não era atendido. --}}
    <p style="margin: 0; color: #404040; font-size: 15px; line-height: 1.6;">
        Houve um problema a registar o teu pedido e <strong style="color: #000000;">não</strong>
        conseguimos confirmar que ficou concluído. Para garantires que deixas de receber as
        nossas comunicações, escreve-nos para
        <a href="mailto:geral@lfimovida.pt" style="color: #E2A90C; font-weight: bold;">geral@lfimovida.pt</a>
        e tratamos disso à mão.
    </p>
@endsection

@extends('emails.layouts.gold-email')

@php
    $failed = ($data['status'] ?? null) === 'failed';
    $titulo = $data['titulo'] ?? 'Vídeo da formação';
@endphp

@section('title', $failed ? 'O vídeo não foi gerado' : 'O vídeo da formação está pronto')
@section('preheader', $failed ? 'A Mida não conseguiu gerar o vídeo pedido.' : 'O vídeo que pediu à Mida já está no módulo.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Academia</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ $failed ? 'Vídeo não gerado' : 'Vídeo pronto' }}</p>
        </td>
    </tr>

    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            @if($failed)
                                A Mida não conseguiu gerar o vídeo <strong>{{ $titulo }}</strong>
                                (versão {{ $data['version'] ?? 1 }}) do módulo <strong>{{ $data['module_name'] ?? '' }}</strong>.
                                @if(!empty($data['error']))
                                    <br><span style="color: #555555;">Motivo: {{ $data['error'] }}</span>
                                @endif
                                <br>Pode tentar de novo na página do módulo.
                            @else
                                O vídeo <strong>{{ $titulo }}</strong> (versão {{ $data['version'] ?? 1 }})
                                já está no módulo <strong>{{ $data['module_name'] ?? '' }}</strong>.
                                Veja-o antes de ativar o módulo para os formandos.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['url'] ?? route('academy.modules.index') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Abrir o módulo</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
@endsection

<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>@yield('title', 'Grupo L&F')</title>
    @include('emails.partials.fonts')
</head>
<body style="margin: 0; padding: 0; background-color: #FFFFFF; font-family: 'BwModelica', Arial, Helvetica, sans-serif;">
    {{-- Preheader (texto de preview na caixa de entrada) --}}
    <div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; opacity: 0; color: transparent; height: 0; width: 0;">
        @yield('preheader')
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="background-color: #FFFFFF;">
        <tr>
            <td align="center" style="padding: 0;">

                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width: 100%; max-width: 600px; background-color: #FFFFFF; font-family: 'BwModelica', Arial, Helvetica, sans-serif;">

                    {{-- ============ CABEÇALHO (gold + logo + nuvens) ============ --}}
                    <tr>
                        <td style="padding: 0; font-size: 0; line-height: 0;">
                            <img src="{{ asset('img/email/header.png') }}" alt="Grupo L&amp;F" width="600" height="323" style="display: block; width: 600px; max-width: 100%; height: auto; border: 0;">
                        </td>
                    </tr>

                    @yield('content')

                    @include('emails.partials.footer')

                </table>

            </td>
        </tr>
    </table>
</body>
</html>

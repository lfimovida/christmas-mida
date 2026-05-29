<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>@yield('title', 'Grupo L&F')</title>
    @include('emails.partials.fonts')
</head>
<body style="margin: 0; padding: 0; background-color: #E6E6E6; font-family: 'BwModelica', Arial, Helvetica, sans-serif;">
    {{-- Preheader (texto de preview na caixa de entrada) --}}
    <div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; opacity: 0; color: transparent; height: 0; width: 0;">
        @yield('preheader')
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#E6E6E6" style="background-color: #E6E6E6;">
        <tr>
            <td align="center" style="padding: 24px 16px;">

                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width: 100%; max-width: 600px; background-color: #FFFFFF; font-family: 'BwModelica', Arial, Helvetica, sans-serif;">

                    {{-- ============ CABEÇALHO (gold + logo + nuvens) ============ --}}
                    {{-- header.png is a PNG-24 flattened over white (no alpha channel, on purpose):
                         transparency in email = fringes/halos in Outlook and webmail when resizing. --}}
                    <tr>
                        <td bgcolor="#FFFFFF" style="padding: 0; font-size: 0; line-height: 0;">
                            <img src="{{ asset('img/email/header-clouds.png') }}" alt="Grupo L&amp;F" width="600" style="display: block; width: 100%; max-width: 600px; height: auto; border: 0; outline: none; text-decoration: none; -ms-interpolation-mode: bicubic;">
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

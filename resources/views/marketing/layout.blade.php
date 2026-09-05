{{--
    Layout das páginas públicas de subscrição de marketing.

    Estas seis páginas nasceram com o #209 em azul, com o logótipo sobre fundo
    claro (onde se lê mal) e a tratar o cliente por «você». Desde que o opt-in de
    marketing passou a ser recolhido também na assinatura do RGPD de um processo
    de crédito (LF-225), o cliente chega aqui segundos depois de sair de um ecrã
    dourado que o trata por «tu» — a incoerência ficou visível no mesmo minuto.

    Mesma paleta e mesma estrutura da página de consentimento
    (Pages/Public/RgpdConsent.jsx): fundo #E6E6E6, cartão branco arredondado,
    chama dourada a sangrar no canto e o dourado #E2A90C nos destaques.

    Secções: @section('title'), @section('heading'), @section('content').
--}}
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>@yield('title') - Grupo L&amp;F</title>
</head>
<body style="margin: 0; padding: 0; background: #E6E6E6; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif;">
    <div style="position: relative; min-height: 100vh; overflow: hidden; display: flex; align-items: center; justify-content: center; padding: 40px 16px;">
        {{-- A chama fica atrás do cartão, como na página de consentimento. --}}
        <img src="{{ asset('img/rgpd-flame.webp') }}" alt="" aria-hidden="true"
             style="position: absolute; bottom: 0; right: 2%; width: 42%; max-width: 560px; transform: translateY(16%); pointer-events: none; user-select: none;">

        <div style="position: relative; z-index: 1; width: 100%; max-width: 620px; background: #FFFFFF; border-radius: 20px; padding: 48px 40px; box-shadow: 0 12px 40px rgba(0,0,0,0.08);">
            {{-- logo-black.png: o logo.png é dourado sobre escuro e desaparecia neste fundo. --}}
            <img src="{{ asset('img/logo-black.png') }}" alt="Grupo L&amp;F" style="width: 72px; height: auto; display: block; margin-bottom: 28px;">

            <h1 style="margin: 0 0 16px; color: #000000; font-size: 28px; font-weight: 900; line-height: 1.2;">@yield('heading')</h1>

            @yield('content')
        </div>
    </div>
</body>
</html>

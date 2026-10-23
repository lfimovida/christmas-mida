{{-- LF-100369 D5 — páginas de erro com as cores e o logótipo da L&F.
     Antes: degradê roxo #667eea→#764ba2, fora da marca, e o botão «Voltar»
     com branco sobre #667eea a 3,66:1. Aqui: fundo #212121, cartão branco,
     botão dourado com texto escuro (8,8:1). --}}
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>@yield('title') · Grupo L&amp;F</title>
    <style>
        @font-face { font-family: 'BwModelica'; src: url('/fonts/BwModelica-Regular.otf') format('opentype'); font-weight: 400; font-display: swap; }
        @font-face { font-family: 'BwModelica'; src: url('/fonts/BwModelica-Black.otf') format('opentype'); font-weight: 900; font-display: swap; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'BwModelica', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: #212121;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .card { background: #fff; border-radius: 16px; padding: 40px 32px; max-width: 480px; width: 100%; text-align: center; }
        .logo { height: 48px; width: auto; margin: 0 auto 24px; display: block; }
        .code { font-size: 64px; font-weight: 900; color: #7A5B00; line-height: 1; margin-bottom: 16px; }
        h1 { font-size: 24px; font-weight: 900; color: #212121; margin-bottom: 12px; }
        p { color: #4A4A4A; margin-bottom: 28px; line-height: 1.6; }
        .action {
            display: inline-block; padding: 12px 28px; border: 0; border-radius: 9999px;
            background: #EAB849; color: #212121; font: inherit; font-weight: 700;
            text-decoration: none; cursor: pointer;
        }
        .action:hover { background: #D4A43F; }
        .action:focus-visible { outline: 2px solid #212121; outline-offset: 2px; }
        @media (prefers-reduced-motion: no-preference) { .action { transition: background .15s; } }
    </style>
</head>
<body>
    <main class="card">
        <img class="logo" src="/img/logo-black.svg" alt="Grupo L&amp;F">
        <div class="code" aria-hidden="true">@yield('code')</div>
        <h1>@yield('heading')</h1>
        <p>@yield('message')</p>
        @yield('action')
    </main>
</body>
</html>

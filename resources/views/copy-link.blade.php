<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Copiar link — L&F</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #f5f5f5;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .card {
            background: #ffffff;
            border-radius: 16px;
            padding: 40px 32px;
            max-width: 520px;
            width: 100%;
            text-align: center;
            box-shadow: 0 4px 24px rgba(0,0,0,0.08);
        }
        .logo { margin-bottom: 28px; }
        .logo img { height: 40px; width: auto; }
        .icon {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
            font-size: 28px;
            background: #E2A90C;
            color: #000;
            transition: background 0.3s;
        }
        .icon.success { background: #22c55e; color: #fff; }
        h1 {
            font-size: 18px;
            font-weight: bold;
            color: #000;
            margin-bottom: 8px;
        }
        p {
            font-size: 14px;
            color: #555;
            margin-bottom: 24px;
            line-height: 1.5;
        }
        .url-box {
            display: flex;
            align-items: center;
            background: #f0f0f0;
            border-radius: 10px;
            padding: 10px 14px;
            margin-bottom: 20px;
            gap: 10px;
        }
        .url-box input {
            flex: 1;
            border: none;
            background: transparent;
            font-size: 12px;
            color: #333;
            outline: none;
            word-break: break-all;
        }
        .url-box button {
            flex-shrink: 0;
            background: #E2A90C;
            border: none;
            border-radius: 8px;
            padding: 7px 14px;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            color: #000;
            white-space: nowrap;
        }
        .url-box button:hover { background: #c9960a; }
        .open-btn {
            display: inline-block;
            background: #000;
            color: #fff;
            text-decoration: none;
            padding: 12px 28px;
            border-radius: 30px;
            font-size: 14px;
            font-weight: bold;
        }
        .open-btn:hover { background: #222; }
    </style>
</head>
<body>
    <div class="card">
        <div class="logo">
            <img src="{{ asset('img/logo-black.png') }}" alt="L&F">
        </div>

        <div class="icon" id="icon">📋</div>
        <h1 id="title">A copiar o link...</h1>
        <p id="subtitle">Aguarda um momento.</p>

        <div class="url-box">
            <input type="text" id="url-input" value="{{ $url }}" readonly>
            <button onclick="copyManual()">Copiar</button>
        </div>

        <a href="{{ $url }}" class="open-btn" id="open-btn">Abrir link</a>
    </div>

    <script>
        const url = @json($url);

        async function copyToClipboard() {
            try {
                await navigator.clipboard.writeText(url);
                showSuccess();
            } catch (e) {
                // Fallback: execCommand
                const input = document.getElementById('url-input');
                input.select();
                input.setSelectionRange(0, 99999);
                try {
                    document.execCommand('copy');
                    showSuccess();
                } catch (e2) {
                    showManual();
                }
            }
        }

        function copyManual() {
            const input = document.getElementById('url-input');
            input.select();
            input.setSelectionRange(0, 99999);
            try {
                navigator.clipboard.writeText(url).catch(() => {});
                document.execCommand('copy');
            } catch (e) {}
            document.getElementById('icon').textContent = '✓';
            document.getElementById('icon').classList.add('success');
            document.getElementById('title').textContent = 'Link copiado!';
            document.getElementById('subtitle').textContent = 'Podes fechar esta janela.';
        }

        function showSuccess() {
            document.getElementById('icon').textContent = '✓';
            document.getElementById('icon').classList.add('success');
            document.getElementById('title').textContent = 'Link copiado!';
            document.getElementById('subtitle').textContent = 'O link foi copiado para a área de transferência. Podes fechar esta janela.';
        }

        function showManual() {
            document.getElementById('icon').textContent = '📋';
            document.getElementById('title').textContent = 'Copia o link manualmente';
            document.getElementById('subtitle').textContent = 'Seleciona o texto abaixo e copia com Ctrl+C / Cmd+C.';
            document.getElementById('url-input').select();
        }

        copyToClipboard();
    </script>
</body>
</html>

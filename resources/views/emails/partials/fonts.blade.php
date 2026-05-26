{{-- Bw Modelica: renderiza no Apple Mail/iOS; outros clientes (Gmail/Outlook) caem para o fallback (Arial). --}}
<style>
    @font-face {
        font-family: 'BwModelica';
        src: url('{{ asset('fonts/BwModelica-Regular.otf') }}') format('opentype');
        font-weight: 400; font-style: normal; font-display: swap;
    }
    @font-face {
        font-family: 'BwModelica';
        src: url('{{ asset('fonts/BwModelica-Bold.otf') }}') format('opentype');
        font-weight: 700; font-style: normal; font-display: swap;
    }
    @font-face {
        font-family: 'BwModelica';
        src: url('{{ asset('fonts/BwModelica-Black.otf') }}') format('opentype');
        font-weight: 900; font-style: normal; font-display: swap;
    }
</style>

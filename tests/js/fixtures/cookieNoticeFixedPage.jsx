// Fixture da LF-100298: os elementos FIXOS ao fundo, com o aviso de cookies à
// vista. Tudo o que é medido é componente real da aplicação — o widget da
// Mida, o Toaster do sonner (o mesmo que o app.jsx monta) e o aviso — porque
// o defeito vive no CSS que os posiciona, e uma imitação provaria a imitação.
//
// A barra «Guardar» e o botão do WhatsApp não entram: são páginas inteiras
// (Admin/…, Welcome) com dependências de servidor. Usam a MESMA regra
// partilhada (`lf-lift-above-cookies`) que o botão da Mida, que é o que aqui
// se mede; o inventário (fixosAoFundoInventario.test.mjs) garante que não há
// elemento fixo ao fundo fora dela.
import { useEffect } from 'react';
import { Toaster, toast } from 'sonner';
import CookieConsentBanner from '@/Components/CookieConsent/CookieConsentBanner';
import MidaWidget from '@/Components/Mida/MidaWidget';

// `utilizador` (opcional): sem ele a Mida não pede o histórico (a lista de
// conversas fica vazia). O cantoInferiorDireito passa-o, com um `window.axios`
// falso, para medir a gaveta do histórico CHEIA (LF-1424).
export default function CookieNoticeFixedPage({ comToast, utilizador }) {
    useEffect(() => {
        if (!comToast) return;
        toast('Toast de teste', { duration: Infinity, id: 'toast-teste' });
    }, [comToast]);

    return (
        <>
            <div style={{ height: '300px', background: '#f5f5f5' }}>Conteúdo da página</div>
            {/* O toast só aparece quando pedido (`comToast`). O Toaster fica no
                canto por omissão (bottom-right), EXACTAMENTE como o app.jsx o
                monta: é o mesmo canto do botão da Mida, e até 600 px os toasts
                ocupam a largura toda — a colisão que a LF-100327 resolve
                subindo a pilha por cima do botão. Uma posição diferente aqui
                esconderia essa colisão. */}
            <Toaster />
            <MidaWidget enabled userId={utilizador} />
            <CookieConsentBanner />
        </>
    );
}

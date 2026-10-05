// Fixture da LF-100296: a forma que o defeito exige, e nada mais.
//
// A página do comprador (F5) é um contentor `min-h-screen` com a ÚNICA acção
// da página no fundo. É essa a forma reproduzida aqui — o conteúdo é
// irrelevante, o que conta é onde o botão calha. O aviso de cookies é o
// componente REAL da aplicação, não uma imitação: é a altura verdadeira dele
// que o CSS tem de reservar.
//
// As classes de posicionamento estão em estilo inline de propósito: assim o
// CSS compilado pelo Tailwind neste teste é exactamente o do projeto (a
// configuração varre `resources/js/**`), sem classes inventadas só para o
// teste. A única classe usada é `min-h-screen`, que é precisamente a que a
// correcção encolhe.
import CookieConsentBanner from '@/Components/CookieConsent/CookieConsentBanner';

export default function CookieNoticePage({ contentHeight }) {
    return (
        <>
            <div
                className="min-h-screen"
                style={{
                    display: 'flex',
                    flexDirection: 'column',
                    justifyContent: 'space-between',
                    margin: 0,
                }}
            >
                <div style={{ height: `${contentHeight}px`, background: '#f5f5f5' }}>
                    Conteúdo da página
                </div>
                <div style={{ padding: '16px', textAlign: 'center' }}>
                    <button
                        type="button"
                        id="accao-principal"
                        style={{
                            padding: '12px 24px',
                            background: '#333',
                            color: '#fff',
                            border: 0,
                        }}
                    >
                        Enviar proposta
                    </button>
                </div>
            </div>
            <CookieConsentBanner />
        </>
    );
}

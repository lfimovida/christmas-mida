import MidaWidget from "./MidaWidget";
import { useLivePageFlag, useLivePageUserId, useLivePageVisualAssets } from "@/lib/livePageProps";

/**
 * LF-100276 — o ponto de montagem da Mida, e a única razão de este ficheiro
 * existir: as capacidades dela têm de acompanhar a página ACTUAL sem que a Mida
 * seja remontada.
 *
 * Antes, o `app.jsx` lia os quatro props do `initialPage` — a fotografia do
 * primeiro carregamento. Entrar na sessão é uma navegação Inertia, por isso a
 * fotografia era a da página de entrada, onde ninguém tem Mida: quem entrava
 * ficava sem Mida nenhuma até calhar fazer um recarregamento completo. Sair e
 * entrar com outra conta no mesmo separador tinha o mesmo defeito ao contrário
 * — ficava com as capacidades da conta anterior.
 *
 * A correcção óbvia — pôr a Mida dentro do `<App>` — resolvia os props e
 * PARTIA o que se construiu de propósito: a Mida é irmã do `<App>` para que a
 * voz continue a falar ATRAVÉS de uma navegação em vez de ser cortada a meio da
 * frase. Dentro do `<App>` ela seria desmontada e remontada a cada visita.
 *
 * Por isso a ligação é feita aqui, num componente que:
 *  - lê os props através de um store externo (ver `@/lib/livePageProps`), o que
 *    é um RE-RENDER e não uma remontagem;
 *  - fora do preview visual explícito, devolve o mesmo `<MidaWidget>` na mesma posição, sem `key` e sem
 *    ramos condicionais. Para o React é o mesmo elemento de sempre, logo a
 *    mesma instância: a conversa, a locução em curso e o modelo 3D (com a sua
 *    entrada de ~2,6 s) sobrevivem a cada navegação.
 *
 * Quem mexer aqui: não meta um `key` dependente do URL/página, não devolva
 * `null` antes do `<MidaWidget>` fora do preview visual e não o envolva num ramo condicional — cada
 * uma dessas coisas volta a remontá-la. `tests/js/midaLivePageProps.test.mjs`
 * prende as duas metades ao mesmo tempo.
 *
 * ── O reverso disto (Francisco, em testes, 22/09) ───────────────────────────
 * Não ser remontada é o que preserva a fala através de uma navegação, e é
 * também a razão por que a CONVERSA sobrevivia a uma mudança de utilizador:
 * mudar de CEO para MarketingDirector no mesmo separador deixava o histórico
 * visível da pessoa anterior à vista até um recarregamento. Por isso o widget
 * recebe também o `userId` — para poder distinguir «mudou a PESSOA» de «mudou
 * a página», que é a distinção que a remontagem fazia por acidente e que aqui
 * tem de ser feita de propósito.
 */
export default function MidaMount() {
    const enabled = useLivePageFlag("midaEnabled");
    const avatar = useLivePageFlag("midaAvatar");
    const voice = useLivePageFlag("midaVoice");
    const speech = useLivePageFlag("midaSpeech");
    // LF-1919 — MIDA_VOICE_ENGINE=realtime: the voice is gpt-realtime instead of the speech chain.
    const realtime = useLivePageFlag("midaRealtime");
    const userId = useLivePageUserId();
    const visualAssets = useLivePageVisualAssets();
    const visualAssetsEnabled = useLivePageFlag("midaVisualAssetsEnabled");
    const suppress = useLivePageFlag("suppressMidaMount");
    const chatUploads = useLivePageFlag("midaChatUploads");

    // Visual preview explicitly unmounts voice, digest and conversation effects.
    return suppress ? null : <MidaWidget enabled={enabled} avatar={avatar} voice={voice} speech={speech} realtime={realtime} userId={userId} visualAssets={visualAssets} visualAssetsEnabled={visualAssetsEnabled} chatUploads={chatUploads} />;
}

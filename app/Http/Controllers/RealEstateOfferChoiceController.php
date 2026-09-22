<?php

namespace App\Http\Controllers;

use App\Models\RealEstateOffer;
use App\Models\RealEstateOfferChoiceRequest;
use App\Services\RealEstateOfferRegister;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A página onde o PROPRIETÁRIO escolhe entre as propostas — LF-100244.
 *
 * A Margarida pediu-a e disse, ela própria, que «ainda está por ser
 * desenhada» (09/09, Q5). Sem desenho, a forma não se inventa: é a das duas
 * páginas públicas que o módulo já tem (`/publico/rgpd-imobiliario/{token}` e
 * `/publico/contrato-angariacao/{token}`) — mesma moldura, mesmo tom, token de
 * 64 caracteres, prova com data, hora e endereço. Carga diferente.
 *
 * ## O que ele vê é o que lhe foi enviado
 *
 * A lista sai do **snapshot** do pedido, e não da consulta viva. É a resposta
 * da F4 ao defeito que este módulo repete: se a lista mudasse debaixo dos pés
 * de quem a está a ler, ele podia clicar numa proposta e escolher outra.
 *
 * E como o snapshot pode estar velho, compara-se com o presente e **diz-se**:
 * uma proposta que entretanto foi retirada ou recusada aparece marcada e não
 * se pode escolher; propostas novas que ainda não lhe foram enviadas são
 * contadas, sem serem mostradas (não são dele para escolher — ainda).
 *
 * ## A escolha não move o processo
 *
 * `chosen_at` é o acto dele, autenticado pelo token, e vale como escolha. Mas
 * quem regista a aceitação e faz o processo andar é o consultor, no detalhe.
 */
class RealEstateOfferChoiceController extends Controller
{
    public function show(string $token): Response
    {
        $request = RealEstateOfferChoiceRequest::with('process.house')->where('token', $token)->firstOrFail();

        // Substituído (o consultor enviou uma lista nova): não se mostram
        // dados nenhuns — lê-se como expirado, igual ao contrato.
        if (! $request->isOpen()) {
            return Inertia::render('Public/RealEstateOfferChoice', [
                'state' => 'expired',
                'token' => $request->token,
            ]);
        }

        $process = $request->process;
        $house = $process?->resolvedHouse();

        return Inertia::render('Public/RealEstateOfferChoice', [
            'state' => $request->chosen_at ? 'chosen' : 'pending',
            'token' => $request->token,
            'ownerName' => $process?->owner_name,
            'propertyLabel' => $house?->location,
            'propertyCity' => $house?->city,
            'sentAt' => $request->sent_at?->toIso8601String(),
            'askingPrice' => $request->asking_price_snapshot !== null ? (float) $request->asking_price_snapshot : null,
            'askingPriceNow' => $house?->price !== null ? (float) $house->price : null,
            'offers' => $this->offerRows($request),
            'chosenOfferId' => $request->chosen_offer_id,
            'chosenAt' => $request->chosen_at?->toIso8601String(),
            'newOffersSinceSent' => $this->newOffersSinceSent($request),
            'registerUrl' => route('public.real-estate-offer-choice.register', ['token' => $request->token]),
        ]);
    }

    /**
     * As propostas enviadas, com o estado de AGORA ao lado do que foi enviado.
     *
     * @return array<int, array<string, mixed>>
     */
    private function offerRows(RealEstateOfferChoiceRequest $request): array
    {
        $snapshot = (array) ($request->offers_snapshot ?: []);
        $live = RealEstateOffer::whereIn('id', array_column($snapshot, 'id'))->get()->keyBy('id');

        return array_values(array_map(function (array $row) use ($live, $request) {
            $offer = $live->get($row['id'] ?? null);
            // Escolhível = continua registada e em vigor. Uma proposta que já
            // não está na tabela (apagada) também não é escolhível: não se
            // deixa escolher o que não se consegue confirmar.
            $selectable = $offer !== null && $offer->isLive();

            return [
                'id' => $row['id'] ?? null,
                'buyer_name' => $row['buyer_name'] ?? null,
                'amount' => (float) ($row['amount'] ?? 0),
                'wants_our_credit' => $row['wants_our_credit'] ?? null,
                'message' => $row['message'] ?? null,
                'received_at' => $row['received_at'] ?? null,
                'selectable' => $selectable,
                // A frase só aparece quando há motivo; nunca se diz «disponível»
                // sobre algo que não se verificou.
                'unavailable_reason' => $selectable ? null : ($offer
                    ? 'Esta proposta já não está disponível (' . mb_strtolower($offer->statusLabel()) . ').'
                    : 'Esta proposta já não está disponível.'),
                'is_chosen' => (int) $request->chosen_offer_id === (int) ($row['id'] ?? 0),
            ];
        }, $snapshot));
    }

    /**
     * Quantas propostas registadas existem que NÃO foram nesta lista.
     *
     * Contam-se, não se mostram: o proprietário escolhe entre o que lhe foi
     * enviado. Mas esconder que existem era deixá-lo escolher às cegas.
     */
    private function newOffersSinceSent(RealEstateOfferChoiceRequest $request): int
    {
        $sentIds = array_column((array) ($request->offers_snapshot ?: []), 'id');

        return RealEstateOffer::where('real_estate_process_id', $request->real_estate_process_id)
            ->live()
            ->whereNotIn('id', $sentIds ?: [0])
            ->count();
    }

    /**
     * O proprietário escolhe.
     *
     * Escolher uma vez fecha a escolha: mudar de ideias passa a ser um
     * telefonema ao consultor, que reenvia a lista. É deliberado — uma escolha
     * que se pode trocar sozinha não serve de base a um CPCV.
     */
    public function choose(Request $httpRequest, string $token)
    {
        $request = RealEstateOfferChoiceRequest::where('token', $token)->firstOrFail();

        if (! $request->isOpen() || $request->chosen_at !== null) {
            abort(404);
        }

        $validated = $httpRequest->validate([
            'offer_id' => 'required|integer',
        ], [
            'offer_id.required' => 'Escolhe uma das propostas.',
        ]);

        $sentIds = array_map('intval', array_column((array) ($request->offers_snapshot ?: []), 'id'));

        // Só se escolhe o que foi enviado: um id que não esteja no snapshot é
        // alguém a escrever o formulário à mão.
        if (! in_array((int) $validated['offer_id'], $sentIds, true)) {
            return back()->withErrors(['offer_id' => 'Essa proposta não faz parte da lista que te enviámos.']);
        }

        $offer = RealEstateOffer::where('real_estate_process_id', $request->real_estate_process_id)
            ->whereKey($validated['offer_id'])
            ->first();

        if (! $offer || ! $offer->isLive()) {
            return back()->withErrors(['offer_id' => 'Essa proposta já não está disponível. Fala com o teu consultor.']);
        }

        $request->update([
            'chosen_offer_id' => $offer->id,
            'chosen_at' => now(),
            'chosen_ip' => $httpRequest->ip(),
            'chosen_user_agent' => substr((string) $httpRequest->userAgent(), 0, 255),
        ]);

        return redirect()->route('public.real-estate-offer-choice.show', ['token' => $token]);
    }

    /** «Descarregar o registo de propostas» (Margarida, 09/09). */
    public function register(string $token)
    {
        $request = RealEstateOfferChoiceRequest::with('process')->where('token', $token)->firstOrFail();

        if (! $request->isOpen()) {
            abort(404);
        }

        return RealEstateOfferRegister::downloadForChoiceRequest($request);
    }
}

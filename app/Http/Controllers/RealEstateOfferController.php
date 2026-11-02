<?php

namespace App\Http\Controllers;

use App\Models\RealEstateOffer;
use App\Models\RealEstateOfferLink;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A página pública onde o COMPRADOR envia uma proposta de compra — LF-100244.
 *
 * A via principal das duas que a Margarida deu (09/09, Q5). Irmã das outras
 * páginas públicas do módulo (`/publico/rgpd-imobiliario/{token}`,
 * `/publico/contrato-angariacao/{token}`): token de 64 caracteres, tabela
 * própria, prova com data, hora e endereço.
 *
 * ## A diferença face às outras: esta não é para uma pessoa
 *
 * O RGPD e o contrato são pedidos a um proprietário conhecido. Este link é
 * para quem vir o anúncio — muitos compradores, um token. Por isso não se
 * mostra aqui **nada** sobre o proprietário nem sobre o processo: mostra-se o
 * imóvel, que é público, e o preço pedido, que é público. Um link que
 * circulasse com o nome e o NIF do proprietário lá dentro era uma fuga de
 * dados à espera de acontecer.
 *
 * ## «Recebida» não é «registada»
 *
 * O que entra por aqui nasce com `registered_at` a NULL. Fica na caixa do
 * consultor, como um pedido, e **não move nada**: não vai ao proprietário, não
 * pode ser aceite, não muda a etapa. Só o consultor, autenticado, a regista.
 */
class RealEstateOfferController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $link = RealEstateOfferLink::with('process.house')->where('token', $token)->firstOrFail();
        $process = $link->process;
        $house = $process?->resolvedHouse();

        // O link fechou (revogado pelo consultor) ou o processo já saiu do
        // mercado (CPCV, análise de crédito, escriturado, cancelado). Em
        // qualquer dos casos não se mostra imóvel nem preço: lê-se como
        // fechado, e não como «ainda dá, mas não».
        $closed = ! $link->isOpen() || ! $process || ! $process->advertises();

        return Inertia::render('Public/RealEstateOffer', [
            'state' => $closed ? 'closed' : 'open',
            // Lido directamente da sessão: `offer_sent` não é uma das chaves
            // que o HandleInertiaRequests partilha, e não vale a pena
            // acrescentar uma chave global por causa de uma página.
            'justSent' => (bool) $request->session()->get('offer_sent'),
            'token' => $link->token,
            'property' => $closed || ! $house ? null : [
                // O link circula com o anúncio: só a localidade, nunca a rua
                // (`houses.location` é a «Morada» do proprietário).
                'city' => $house->city,
                'property_type' => $house->property_type,
                'bedrooms' => $house->bedrooms,
                'bathrooms' => $house->bathrooms,
                'area' => $house->area !== null ? (float) $house->area : null,
                // O preço pedido é o que o site já mostra a toda a gente — e
                // quando o site mostra «Sob consulta» (preço 0), aqui vai null.
                'asking_price' => $house->askingPrice(),
            ],
        ]);
    }

    /**
     * O comprador envia a proposta.
     *
     * Não há edição nem substituição: cada envio é uma proposta. Deixar
     * alguém alterar a proposta depois de entrar faria desta página um sítio
     * onde se negoceia sem o consultor — e o consultor deixaria de poder
     * confiar no que leu.
     */
    public function store(Request $request, string $token)
    {
        $link = RealEstateOfferLink::with('process.house')->where('token', $token)->firstOrFail();
        $process = $link->process;

        if (! $link->isOpen() || ! $process || ! $process->advertises()) {
            abort(404);
        }

        $validated = $request->validate([
            'buyer_name' => 'required|string|max:255',
            'buyer_email' => 'required_without:buyer_phone|nullable|email|max:255',
            'buyer_phone' => 'required_without:buyer_email|nullable|string|max:40',
            'amount' => 'required|numeric|min:1|max:99999999',
            'wants_our_credit' => 'required|boolean',
            'message' => 'nullable|string|max:2000',
        ], [
            'buyer_name.required' => 'Indica o teu nome.',
            'buyer_email.required_without' => 'Indica pelo menos um contacto: email ou telefone.',
            'buyer_phone.required_without' => 'Indica pelo menos um contacto: email ou telefone.',
            'buyer_email.email' => 'O email não parece válido.',
            'amount.required' => 'Indica o valor da tua proposta.',
            'amount.numeric' => 'O valor da proposta tem de ser um número.',
            'amount.min' => 'O valor da proposta tem de ser maior do que zero.',
            'wants_our_credit.required' => 'Diz-nos se queres tratar do crédito connosco.',
        ]);

        $house = $process->resolvedHouse();

        $offer = RealEstateOffer::create([
            'real_estate_process_id' => $process->id,
            'real_estate_offer_link_id' => $link->id,
            'source' => RealEstateOffer::SOURCE_PUBLIC_LINK,
            'buyer_name' => $validated['buyer_name'],
            'buyer_email' => $validated['buyer_email'] ?? null,
            'buyer_phone' => $validated['buyer_phone'] ?? null,
            'amount' => $validated['amount'],
            // O preço pedido NO MOMENTO: é contra este que o comprador fez a
            // proposta, e é o que permite dizer depois «o preço mudou».
            'asking_price_snapshot' => $house?->askingPrice(),
            'wants_our_credit' => (bool) $validated['wants_our_credit'],
            'message' => $validated['message'] ?? null,
            'received_at' => now(),
            'received_ip' => $request->ip(),
            'received_user_agent' => substr((string) $request->userAgent(), 0, 255),
            // registered_at fica a NULL. É o consultor que a regista.
        ]);

        // Avisa o consultor. Se o email não sair, a proposta não se perde —
        // está na base e aparece no detalhe como «por registar».
        try {
            EmailNotificationService::send('real_estate_offer_received', [
                'consultant_name' => $process->responsibleConsultant()?->name,
                'process_number' => $process->number,
                'property_label' => $house?->location,
                'buyer_name' => $offer->buyer_name,
                'amount_formatted' => number_format((float) $offer->amount, 2, ',', ' ') . ' €',
                'wants_our_credit' => $offer->wants_our_credit,
                'received_at_formatted' => $offer->received_at?->format('d-m-Y H:i'),
                'detail_url' => route('real-estate.process.detail', ['id' => $process->id]),
            ], $process);
        } catch (\Throwable $e) {
            Log::warning('Proposta de compra recebida: o aviso ao consultor não saiu', [
                'process_id' => $process->id,
                'offer_id' => $offer->id,
                'error' => $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('public.real-estate-offer.show', ['token' => $token])
            ->with('offer_sent', true);
    }
}

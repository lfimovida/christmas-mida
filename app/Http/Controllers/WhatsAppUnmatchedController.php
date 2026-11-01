<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Support\PhoneNumber;
use App\Support\ProcessManagementAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * LF-1132 — «WhatsApp por associar»: a vista que lê whatsapp_unmatched_messages.
 *
 * O webhook guarda ali tudo o que não consegue ligar a um processo (número
 * desconhecido, remetente ilegível, anexo de quem não conhecemos). Até aqui a
 * tabela era só de escrita: um cliente que respondia de um segundo telemóvel
 * ficava sem resposta e ninguém sabia. Esta página deixa a gestão de crédito:
 *
 *  - ver as mensagens à espera (o contador no menu diz que existem);
 *  - associar uma mensagem a um titular de um processo — a linha passa para
 *    whatsapp_messages (direction=inbound) e aparece na conversa do processo,
 *    opcionalmente corrigindo o telefone do titular para as seguintes entrarem
 *    sozinhas;
 *  - descartar o ruído (apaga a linha).
 *
 * Quem entra: o `role:` da rota (gestão de crédito). Para ONDE se associa: só
 * processos do âmbito de quem associa (ProcessManagementAccess::proposalsQuery),
 * para uma gestora não escrever na conversa de um processo que não vê.
 *
 * O purge diário (whatsapp:purge-unmatched) continua por baixo: uma linha que
 * ninguém trata sai ao fim da janela de retenção.
 */
class WhatsAppUnmatchedController extends Controller
{
    /** Motivos que o webhook escreve (WhatsAppWebhookController::ingestInbound). */
    public const REASON_LABELS = [
        'unmatched_phone' => 'Número sem titular',
        'unsupported_type' => 'Anexo de número sem titular',
        'unreadable_phone' => 'Número ilegível',
        'holder_without_process' => 'Titular sem processo',
    ];

    public function index()
    {
        $page = WhatsAppUnmatchedMessage::orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->through(fn (WhatsAppUnmatchedMessage $m) => [
                'id' => $m->id,
                'received_at' => $m->created_at?->toIso8601String(),
                'phone' => $m->phone,
                'message_type' => $m->message_type,
                'body' => $m->body,
                'reason' => $m->reason,
                'reason_label' => self::REASON_LABELS[$m->reason] ?? $m->reason,
                // Só um número em E.164 pode passar a ser o telefone do titular.
                'phone_usable' => PhoneNumber::toE164((string) $m->phone) === $m->phone,
            ]);

        return Inertia::render('WhatsApp/Unmatched', [
            'messages' => $page,
            'retentionDays' => max((int) config('services.whatsapp.unmatched_retention_days', 90), 1),
        ]);
    }

    /**
     * Procura titulares para associar: pelo número do processo (LFS…), pelo
     * nome ou pelo telefone do titular — sempre dentro dos processos que quem
     * procura pode ver.
     */
    public function search(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $like = '%' . addcslashes($q, '%_\\') . '%';
        $scope = ProcessManagementAccess::proposalsQuery(Auth::user())->select('proposals.id');

        $holders = AccountHolder::query()
            ->whereHas('fundingProposal', fn ($f) => $f->whereIn('proposal_id', $scope))
            ->where(function ($w) use ($like) {
                $w->where('name', 'like', $like)
                    ->orWhere('phone_number', 'like', $like)
                    ->orWhereHas('fundingProposal.proposal', fn ($p) => $p->where('number', 'like', $like));
            })
            ->with('fundingProposal.proposal:id,number')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'results' => $holders->map(fn (AccountHolder $h) => [
                'account_holder_id' => $h->id,
                'name' => $h->name,
                'phone' => $h->phone_number,
                'first_holder' => (bool) $h->first_holder,
                'proposal_id' => $h->fundingProposal?->proposal?->id,
                'process_number' => $h->fundingProposal?->proposal?->number,
            ])->values(),
        ]);
    }

    public function associate(Request $request, int $id)
    {
        $data = $request->validate([
            'account_holder_id' => ['required', 'integer'],
            'update_phone' => ['sometimes', 'boolean'],
        ]);

        $message = WhatsAppUnmatchedMessage::findOrFail($id);

        // O titular tem de estar num processo que quem associa vê. Um id de
        // outro processo responde 404, como se não existisse (sem IDOR).
        $scope = ProcessManagementAccess::proposalsQuery(Auth::user())->select('proposals.id');
        $holder = AccountHolder::query()
            ->whereKey($data['account_holder_id'])
            ->whereHas('fundingProposal', fn ($f) => $f->whereIn('proposal_id', $scope))
            ->with('fundingProposal.proposal')
            ->firstOrFail();
        $proposal = $holder->fundingProposal->proposal;

        $updatePhone = (bool) ($data['update_phone'] ?? false);
        $phone = PhoneNumber::toE164((string) $message->phone);
        if ($updatePhone && $phone !== $message->phone) {
            return back()->withErrors(['update_phone' => 'Este número não é um telefone válido; não pode passar a ser o do titular.']);
        }

        $moved = DB::transaction(function () use ($message, $holder, $proposal, $updatePhone, $phone) {
            // Apagar primeiro: se outra pessoa já tratou esta linha, apaga 0 e
            // nada se escreve — a mensagem nunca entra duas vezes na conversa.
            if (WhatsAppUnmatchedMessage::whereKey($message->id)->delete() !== 1) {
                return false;
            }

            WhatsAppMessage::create([
                'direction' => 'inbound',
                'wa_message_id' => $message->wa_message_id,
                'phone' => $message->phone,
                'type_key' => null,
                'template_name' => null,
                'body' => $message->message_type === 'text' || $message->body !== null
                    ? (string) $message->body
                    : WhatsAppWebhookController::mediaPlaceholder($message->message_type),
                'status' => 'received',
                'proposal_id' => $proposal->id,
                'account_holder_id' => $holder->id,
                // Quem associou, para a conversa não parecer ter chegado sozinha.
                'user_id' => Auth::id(),
                // A hora a que o cliente escreveu, não a da associação.
                'created_at' => $message->created_at,
            ]);

            if ($updatePhone) {
                $holder->forceFill(['phone_number' => $phone])->save();
            }

            return true;
        });

        if (! $moved) {
            return back()->with('warning', 'Esta mensagem já tinha sido tratada por outra pessoa.');
        }

        // Sem o número nem o texto: são dados pessoais e já estão na conversa.
        Log::info('WhatsApp unmatched message associated', [
            'by' => Auth::id(),
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'phone_updated' => $updatePhone,
        ]);

        return back()->with('success', $updatePhone
            ? "Mensagem associada ao processo {$proposal->number} e telefone do titular atualizado."
            : "Mensagem associada ao processo {$proposal->number}.");
    }

    /**
     * Descartar = apagar a linha. Liberta o wamid (ver o docblock do modelo):
     * uma reentrega da Meta dessa mensagem voltaria a entrar, mas a Meta deixa
     * de tentar ao fim de 24 h e quem descarta já viu a mensagem.
     */
    public function destroy(int $id)
    {
        $deleted = WhatsAppUnmatchedMessage::whereKey($id)->delete();
        if ($deleted === 0) {
            abort(404);
        }

        Log::info('WhatsApp unmatched message discarded', ['by' => Auth::id()]);

        return back()->with('success', 'Mensagem descartada.');
    }
}

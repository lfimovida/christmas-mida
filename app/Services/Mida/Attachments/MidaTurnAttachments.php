<?php

namespace App\Services\Mida\Attachments;

use App\Http\Controllers\MidaAttachmentController;
use App\Models\MidaAttachment;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LF-1661 — os anexos de UM turno da Mida: reclamados de forma atómica (um
 * anexo serve uma só mensagem, mesmo com dois pedidos em paralelo), postos no
 * prompt (MidaAttachmentPrompt) e ligados à pergunta do utilizador quando o
 * turno termina. Um turno que falha devolve-os (podem ser reenviados).
 */
final class MidaTurnAttachments
{
    public const INVALID = 'Um dos ficheiros já não está disponível. Volte a anexá-lo.';

    /** @param  list<int>  $ids */
    private function __construct(
        private readonly array $ids,
        private readonly ?MidaConversation $conversation,
        private readonly ?User $user,
    ) {}

    public static function none(): self
    {
        return new self([], null, null);
    }

    /** @param  list<int>  $ids */
    public static function claim(array $ids, MidaConversation $conversation, User $user): self
    {
        $claimed = [];
        foreach ($ids as $id) {
            $won = DB::table('mida_attachments')->where('id', $id)
                ->where('user_id', $user->id)->where('conversation_id', $conversation->id)
                ->whereNull('sent_at')->whereNull('message_id')
                ->update(['sent_at' => now(), 'updated_at' => now()]);
            if ($won !== 1) {
                (new self($claimed, $conversation, $user))->release();
                abort(response()->json(['message' => self::INVALID], 422));
            }
            $claimed[] = (int) $id;
        }

        return new self($claimed, $conversation, $user);
    }

    /**
     * O pedido do browser com o bloco dos anexos para o MidaChatService: os
     * desta mensagem e os últimos já enviados nesta conversa (para perguntas
     * de seguimento sobre o mesmo documento).
     */
    public function client(array $client): array
    {
        if ($this->conversation === null || ! MidaAttachmentController::enabled()) {
            return $client;
        }
        $current = $this->ids === [] ? collect() : MidaAttachment::whereIn('id', $this->ids)->orderBy('id')->get();
        $earlier = MidaAttachment::where('conversation_id', $this->conversation->id)
            ->where('user_id', $this->user->id)
            ->whereNotNull('message_id')
            ->orderByDesc('id')->limit(MidaAttachmentPrompt::EARLIER_LIMIT)->get()->reverse()->values();
        $prompt = app(MidaAttachmentPrompt::class)->build($current, $earlier, $this->user);
        if ($prompt['block'] !== null) {
            // Texto de documentos (talvez um CC) neste turno, também nos de
            // seguimento: sem Debugbar nem Sentry, como nas rotas dos anexos.
            \App\Http\Middleware\CitizenCardPrivacy::silence();
            $client['attachments_block'] = $prompt['block'];
            $client['attachments_notice'] = $prompt['notice'];
            $client['attachments_processes'] = $prompt['process_ids'];
            // O mesmo bloco sem os CC de processos que o turno deixar cair.
            $user = $this->user;
            $client['attachments_rebuild'] = fn (array $withhold): array => app(MidaAttachmentPrompt::class)->build($current, $earlier, $user, $withhold);
        }

        return $client;
    }

    /** Liga os anexos à pergunta deste turno (a mensagem de utilizador antes da resposta). */
    public function attachTo(MidaMessage $assistant): void
    {
        if ($this->ids === [] || ! $assistant->getKey()) {
            return;
        }
        $question = MidaMessage::where('conversation_id', $this->conversation->id)
            ->where('role', 'user')->where('id', '<', $assistant->getKey())
            ->orderByDesc('id')->value('id');
        if ($question === null) {
            $this->release();

            return;
        }
        DB::table('mida_attachments')->whereIn('id', $this->ids)->whereNull('message_id')
            ->update(['message_id' => (int) $question, 'updated_at' => now()]);
    }

    public function release(): void
    {
        if ($this->ids === []) {
            return;
        }
        DB::table('mida_attachments')->whereIn('id', $this->ids)->whereNull('message_id')
            ->update(['sent_at' => null, 'updated_at' => now()]);
    }

    /** @return Collection<int, int> */
    public function ids(): Collection
    {
        return collect($this->ids);
    }
}

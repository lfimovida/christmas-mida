<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;

/**
 * LF-100912 (LOW-2): ShouldBeEncrypted — a queued client notification carries
 * token links (signing_url, docs_url, ...) and personal data. While the queue
 * is sync nothing is stored; the day a worker is switched on, the jobs and
 * failed_jobs rows hold it encrypted with APP_KEY. Drain the queue before an
 * APP_KEY rotation (a row encrypted with the old key cannot be read).
 */
abstract class BaseNotification extends Notification implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable, SerializesModels;

    /**
     * Emails de CLIENTE do processo de crédito (LF-100134): nestes — e só
     * nestes — o rodapé e os blocos de contacto mostram os contactos da
     * Gestor(a) de Crédito atribuída ao processo (fallback por campo para os
     * contactos da empresa). Emails de staff, bancos, seguros, etc. (outras
     * keys) mantêm sempre os contactos genéricos.
     *
     * ATENÇÃO — esta lista é por KEY, não por DESTINATÁRIO. Também é ela que
     * decide o remetente (a GC atribuída, ou os financiamentos sem GC —
     * LF-308 + decisão de 30/09) e o Reply-To, e o
     * critério é o tipo de email, não quem o recebe. As 15 keys são hoje
     * exclusivamente de cliente porque a sua configuração em Definições de
     * Email as manda só ao cliente. Se um administrador puser uma delas em
     * `mixed` ou `roles`, as cópias que forem para staff passam a sair
     * igualmente em nome da GC (ou dos financiamentos) e com o Reply-To dela. Não é
     * um bug de segurança — é uma consequência a saber antes de mexer nessa
     * configuração; separar remetente de audiência exigiria uma segunda
     * dimensão em EmailNotificationSetting.
     */
    public const CLIENT_CREDIT_KEYS = [
        'rgpd_consent_request',
        'rgpd_consent_reminder',
        'rgpd_consent_confirmed',
        'rgpd_consent_rejected',
        'funding_documents_request',
        'funding_documents_reminder',
        'funding_property_documents_request',
        'funding_property_documents_reminder',
        'funding_additional_docs_request',
        'funding_documents_expired',
        'funding_documents_rejected',
        'funding_document_removed_client',
        'funding_documents_approved',
        'funding_approved_client',
        'funding_cancelled_client',
        'funding_deeded_client',
        'funding_deed_scheduled_client', // LF-1112
    ];

    protected $data;
    protected $relatedModel;
    /** @var array{address: string, name: ?string}|null ver sendAs() */
    protected ?array $senderOverride = null;

    /**
     * Create a new notification instance.
     */
    public function __construct(array $data = [], ?Model $relatedModel = null)
    {
        $this->data = $data;
        // Unload problematic relationships before serialization to avoid "getQuery() on null" errors
        // This prevents serialization issues with dynamic relationships that can return null
        if ($relatedModel) {
            $relatedModel->unsetRelations();
        }
        $this->relatedModel = $relatedModel;
    }

    /**
     * Notificações que PODEM sair de um processo já expurgado: são as da
     * própria retirada de consentimento — a confirmação ao titular, o aviso à
     * equipa e o aviso aos restantes titulares. Todas as outras deixam de ter
     * destinatário e de ter base.
     */
    public const RGPD_WITHDRAWAL_KEYS = [
        'rgpd_consent_rejected',
        'rgpd_consent_expired',
        'funding_cancelled_client',
        // LF-252: o aviso aos bancos que receberam o dossier sai precisamente
        // porque o processo foi retirado.
        'rgpd_withdrawal_bank_notice',
        // LF-100642: a retirada é um direito também num processo já recusado.
        'rgpd_withdrawal_code',
    ];

    /**
     * Get the notification's delivery channels.
     */
    public function via($notifiable): array
    {
        // Um processo já retirado quando a notificação é despachada (LF-100200).
        // ATENÇÃO: isto só apanha o dispatch — o via() é avaliado nesse momento e
        // os canais ficam gravados DENTRO do job. Quem trava o job que já estava
        // na fila é o shouldSend() abaixo, avaliado quando o job corre.
        if ($this->blockedByRgpdWithdrawal()) {
            return [];
        }

        // Only send database notifications to User models
        // Email addresses (strings) only get email notifications
        if ($notifiable instanceof \App\Models\User) {
            // LF-100506: o sininho ANTES do email. Com a fila sync cada canal é
            // um envio à vez; se o email falhar (servidor em baixo, disjuntor)
            // a excepção pára os canais seguintes — com o email primeiro o
            // sininho perdia-se. A excepção continua a chegar a quem chamou
            // (EmailNotificationService conta-a como falha).
            $channels = ['database', 'mail'];
            // LF-1468: push em último, para nunca atrasar email nem sininho.
            if ($this->pushEnabledForType()) {
                $channels[] = \App\Notifications\Channels\OneSignalChannel::class;
            }
            return $channels;
        }
        return ['mail'];
    }

    /**
     * LF-1468 — o push (OneSignal) só entra quando o canal pode enviar daqui
     * (chave + produção, ver OneSignalPushService::ready()) e o tipo está
     * ligado e com «Push (app móvel)» nas Definições de Email. O ambiente é
     * testado primeiro: no DEV nem se consulta a base de dados.
     */
    protected function pushEnabledForType(): bool
    {
        if (! \App\Services\OneSignalPushService::ready()) {
            return false;
        }

        return \App\Models\EmailNotificationSetting::query()
            ->whereHas('notificationType', fn ($q) => $q->where('key', $this->getTypeKey()))
            ->where('is_enabled', true)
            ->where('push_enabled', true)
            ->exists();
    }

    /**
     * LF-1468 — título e texto do push. A mesma regra do sininho do WhatsApp
     * (PR #534): nunca texto do cliente, nomes de titulares nem outros dados
     * pessoais — o ecrã de bloqueio do telemóvel mostra-o a quem estiver ao
     * lado. Por isso NÃO se usa o getSubject(): vários assuntos levam o nome do
     * cliente, do lead ou do consultor. Título = nome do tipo (das Definições
     * de Email); texto = número do processo, quando há. Quem sobrepõe isto
     * mantém a regra.
     *
     * @return array{title: string, body: string}
     */
    public function toPush($notifiable): array
    {
        $title = \App\Models\EmailNotificationType::where('key', $this->getTypeKey())->value('name');
        // «Nova nota (Notificação ao Staff)»: o sufixo entre parênteses é só
        // para a lista das Definições de Email, não para o ecrã do telemóvel.
        $title = trim((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', (string) $title));
        $number = $this->pushProcessNumber();

        return [
            'title' => $title !== '' ? $title : 'Nova notificação',
            'body' => $number ? "Processo nº {$number}" : 'Abra a app para ver o detalhe.',
        ];
    }

    /**
     * O número do processo (LFS.MM.NNN ou semelhante), só se tiver a forma de
     * um número: um valor livre em $data nunca passa para o push.
     */
    protected function pushProcessNumber(): ?string
    {
        $candidates = [
            $this->relatedModel instanceof \App\Models\Proposal ? $this->relatedModel->number : null,
            $this->data['proposal_number'] ?? null,
            $this->data['process_number'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && preg_match('/^#?[A-Z]{0,5}[.\-\/]?[0-9][0-9A-Z.\-\/]{0,30}$/i', (string) $candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * Avaliado NO ENVIO, e é por isso que existe além do via(): com
     * QUEUE_CONNECTION=database, uma notificação despachada ANTES da retirada
     * fica em `jobs` com os canais já escolhidos, e quando o job corre — depois
     * do expurgo — o via() já não é consultado. Sem isto, o canal `database`
     * reescrevia a linha com o nome do cliente que o deleteStaffNotifications()
     * tinha apagado dentro da transação, e o email seguia para um titular que
     * pediu para ser esquecido (revisão de 11/09).
     *
     * O SerializesModels vai buscar o processo à base de dados no momento em que
     * o job corre, por isso a etapa lida aqui é a etapa REAL.
     */
    public function shouldSend($notifiable, string $channel): bool
    {
        // LF-100653 — um utilizador arquivado (Inactive) não recebe notificações
        // de negócio, nem por notify() directo nem por job já em fila (este
        // método corre no envio). Só as que são sobre ele próprio lhe chegam.
        if ($notifiable instanceof \App\Models\User
            && \App\Http\Middleware\EnsureUserIsActive::isInactive($notifiable)
            && ! ($this->relatedModel instanceof \App\Models\User && $this->relatedModel->is($notifiable))) {
            return false;
        }

        return ! $this->blockedByRgpdWithdrawal();
    }

    /** O processo desta notificação foi expurgado e ela não é da própria retirada. */
    protected function blockedByRgpdWithdrawal(): bool
    {
        $proposal = $this->relatedModel instanceof \App\Models\Proposal ? $this->relatedModel : null;

        return $proposal
            && $proposal->stage === 'Recusado RGPD'
            && ! in_array($this->getTypeKey(), self::RGPD_WITHDRAWAL_KEYS, true);
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail($notifiable): MailMessage
    {
        $viewData = [
            'data' => $this->data,
            'relatedModel' => $this->relatedModel,
            'notifiable' => $notifiable,
        ];

        // LF-100134: nos emails de cliente de um processo de crédito, o rodapé
        // e os blocos de contacto mostram os contactos da GC atribuída
        // (fallback por campo para os da empresa). A audiência é determinada
        // pela KEY do tipo de notificação — as keys de staff/banco nunca estão
        // na lista, por isso nunca recebem $footerContact e os partials caem
        // nos defaults da empresa.
        if (
            in_array($this->getTypeKey(), self::CLIENT_CREDIT_KEYS, true)
            && $this->relatedModel instanceof \App\Models\Proposal
        ) {
            // Depois de o relay recusar a mailbox da GC, o rodapé mostra o
            // endereço que de facto enviou (ClientReportMail::clientFooterContact).
            $viewData['footerContact'] = \App\Mail\ClientReportMail::clientFooterContact(
                $this->relatedModel->footerContact(),
                $this->senderOverride,
            );
        }

        $mail = (new MailMessage)
            ->subject($this->getSubject())
            ->view($this->getView(), $viewData);

        // Os emails de CLIENTE do processo de crédito saem em nome da GC
        // atribuída — From e Reply-To = a GC, como os emails aos bancos
        // (decisão do André de 30/09, revendo a LF-308). Sem GC válida, saem
        // do endereço dos financiamentos (config mail.credit_from, LF-308) com
        // o Reply-To do contacto que o rodapé mostra (LF-100134). As keys de
        // staff/banco/seguros nunca estão na lista e mantêm o default. Ver a
        // nota em CLIENT_CREDIT_KEYS: o critério é a KEY, não o destinatário.
        if (in_array($this->getTypeKey(), self::CLIENT_CREDIT_KEYS, true)) {
            $proposal = $this->relatedModel instanceof \App\Models\Proposal ? $this->relatedModel : null;
            // senderOverride: o remetente de recurso quando o relay recusou a
            // GC (GcFallbackMailChannel → GcSenderFallback).
            $sender = $this->senderOverride
                ?? ($proposal ? $proposal->clientCreditSender() : \App\Models\Proposal::creditFromFallback());

            if ($sender) {
                $mail->from($sender['address'], $sender['name'] ?? null);
            }

            // Reply-To = o próprio remetente quando é a GC, ou quando é o
            // recurso depois de a mailbox da GC ter sido recusada (responder
            // para ela devolvia o email).
            if ($sender && (!empty($sender['is_gc']) || !empty($sender['rejected_gc']))) {
                $mail->replyTo($sender['address'], $sender['name'] ?? null);
            } elseif ($proposal) {
                $replyTo = $viewData['footerContact']['email'] ?? null;
                if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                    $mail->replyTo($replyTo);
                }
            }
        }

        return $mail;
    }

    /**
     * O remetente GC desta notificação — só nas keys de cliente do crédito com
     * GC que pode assinar; null nas restantes. Lido pelo GcFallbackMailChannel
     * para saber se uma recusa do remetente é recuperável.
     *
     * @return array{address: string, name: ?string, is_gc: bool}|null
     */
    public function gcSender(): ?array
    {
        if (
            !in_array($this->getTypeKey(), self::CLIENT_CREDIT_KEYS, true)
            || !$this->relatedModel instanceof \App\Models\Proposal
        ) {
            return null;
        }

        $sender = $this->relatedModel->clientCreditSender();

        return !empty($sender['is_gc']) ? $sender : null;
    }

    /** Força o remetente do próximo toMail() (null = resolução normal). */
    public function sendAs(?array $sender): void
    {
        $this->senderOverride = $sender;
    }

    /**
     * Para o log do GcSenderFallback.
     *
     * @return array<string, mixed>
     */
    public function senderLogContext(): array
    {
        return [
            'proposal_id' => $this->relatedModel?->id,
            'email'       => $this->getTypeKey(),
        ];
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray($notifiable): array
    {
        return [
            'type' => $this->getTypeKey(),
            // Human-readable title stored with the notification: the bell uses
            // it as a fallback, so a new type never renders as the generic
            // "Notificação" even if the frontend map doesn't know it yet.
            'title' => $this->getSubject(),
            'data' => $this->data,
            'related_model_type' => $this->relatedModel ? get_class($this->relatedModel) : null,
            'related_model_id' => $this->relatedModel ? $this->relatedModel->id : null,
        ];
    }

    /**
     * Get the subject line for the email
     */
    abstract protected function getSubject(): string;

    /**
     * Get the view name for the email template
     */
    abstract protected function getView(): string;

    /**
     * Get the notification type key
     */
    abstract protected function getTypeKey(): string;

    /**
     * Nome do cliente (1º titular) de um processo de financiamento — usado para
     * identificar a quem o email diz respeito. Prefere o valor já em $data;
     * senão vai buscar o 1º titular ao processo. NULL quando não resolve.
     *
     * Usa queries explícitas (não acesso lazy) porque preventLazyLoading está
     * ativo fora de produção e o construtor faz unsetRelations() antes da queue.
     */
    protected function resolveClientName(): ?string
    {
        if (!empty($this->data['client_name'])) {
            return $this->data['client_name'];
        }

        $proposal = $this->relatedModel instanceof \App\Models\Proposal ? $this->relatedModel : null;
        $details = $proposal?->proposalDetails()?->first();
        if (!$details || !method_exists($details, 'accountHolders')) {
            return null;
        }

        $holder = $details->accountHolders()->where('first_holder', true)->first()
            ?? $details->accountHolders()->first();

        return $holder?->name;
    }

    /**
     * Nome do consultor responsável (atribuído → criador) de um processo de
     * seguro — usado para identificar quem o produziu. NULL quando não resolve.
     */
    protected function resolveConsultantName(): ?string
    {
        $proposal = $this->relatedModel instanceof \App\Models\Proposal ? $this->relatedModel : null;

        return $proposal?->responsibleConsultant()?->name;
    }

    /**
     * Public accessors used by the NotificationSent listener that writes the
     * per-proposal email ledger (proposal_email_logs). They just expose the
     * protected template methods/state — no behaviour change.
     */
    public function logTypeKey(): string
    {
        return $this->getTypeKey();
    }

    public function logSubject(): string
    {
        return $this->getSubject();
    }

    public function logRelatedModel(): ?Model
    {
        return $this->relatedModel;
    }

    public function logData(): array
    {
        return $this->data;
    }
}


<?php

namespace App\Services;

use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use App\Models\User;
use App\Support\VisualDesignerAccess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Email Notification Service
 * 
 * This service handles sending email notifications throughout the application.
 * 
 * IMPORTANT: Email notifications are BEST EFFORT and should NEVER block the main application flow.
 * All email notification calls should be wrapped in try-catch blocks that log warnings but do not
 * throw exceptions. The only exception is ContactController, where email is the primary purpose
 * of the form submission.
 * 
 * Example usage:
 * ```php
 * try {
 *     EmailNotificationService::send('notification_key', $data, $model);
 * } catch (\Exception $e) {
 *     // Log but don't throw - email notifications are best effort
 *     Log::warning('Failed to send email notification: ' . $e->getMessage());
 * }
 * ```
 */
class EmailNotificationService
{
    /**
     * LF-1772 (#1247 review): $data keys only the dynamic (client) recipient
     * gets; every other recipient (copies by role, address or related user)
     * gets the email without them.
     */
    public const CLIENT_ONLY_KEYS = ['consent_url', 'contact_preferences_url'];

    /**
     * Send email notification for a given type
     * 
     * This method is designed to be non-blocking. It catches all exceptions internally
     * and returns false on failure. However, callers should still wrap this in try-catch
     * to handle any unexpected errors gracefully.
     *
     * @param string $typeKey The key of the notification type (e.g., 'new_lead')
     * @param array $data Data to pass to the notification
     * @param Model|null $relatedModel Related model (e.g., Proposal, Simulation) for user-related recipients
     * @param string|null $dynamicEmail Dynamic email address for 'form_email' recipient type
     * @param int|null $excludeUserId Optional user ID to exclude from recipients (e.g., to avoid notifying the actor)
     * @param array<int,string> $skipRecipientKeys LF-100369 D13 — recipients (as
     *              returned by recipientKeys()) that another notification of the
     *              SAME request already reaches: they are left out here, so one
     *              request never lands twice on the same person.
     * @return bool True only when the notification actually left the system:
     *              false if no recipient could be reached, and false if a
     *              $dynamicEmail (the client) was supplied and that specific
     *              recipient failed — even when the internal copies went out.
     *              Never throws exceptions.
     */
    public static function send(string $typeKey, array $data = [], ?Model $relatedModel = null, ?string $dynamicEmail = null, ?int $excludeUserId = null, array $skipRecipientKeys = []): bool
    {
        // Financial alert delivery is held until policy and recipients are approved.
        if ($typeKey === \App\Services\MidaMeet\Finance\EmailSettingsFinancialAlertDelivery::TYPE) {
            Log::notice("Email notification '{$typeKey}' is hard-disabled pending approval");
            return false;
        }
        try {
            // Get notification type
            $notificationType = EmailNotificationType::where('key', $typeKey)
                ->where('is_active', true)
                ->first();

            if (!$notificationType) {
                Log::warning("Email notification type '{$typeKey}' not found or inactive");
                return false;
            }

            // Get settings
            $setting = $notificationType->setting;
            if (!$setting) {
                Log::warning("Email notification setting not found for type '{$typeKey}'");
                return false;
            }

            // Check if enabled
            if (!$setting->is_enabled) {
                Log::debug("Email notification '{$typeKey}' is disabled");
                return false;
            }

            // O endereço externo passado pelo processo (form_email) é o do
            // cliente. Comparado normalizado porque getRecipients() pode
            // tê-lo deduplicado contra um User com o mesmo email.
            $dynamicAddress = ($dynamicEmail && filter_var($dynamicEmail, FILTER_VALIDATE_EMAIL))
                ? mb_strtolower(trim($dynamicEmail))
                : null;

            // LF-1133: um endereço de cliente que nem sequer valida é uma falha
            // de entrega como qualquer outra — a coluna `email` do titular é
            // NOT NULL, por isso lixo como "sem email" ou "joao@" é real. Até
            // aqui getRecipients() deixava-o cair em silêncio e o processo lia
            // "o cliente foi avisado". Fica registado no histórico do processo
            // e o envio conta como falhado para o cliente (o retorno abaixo).
            $dynamicInvalid = $relatedModel instanceof \App\Models\Proposal
                && $dynamicEmail !== null
                && $dynamicAddress === null;
            if ($dynamicInvalid) {
                \App\Models\ProposalEmailLog::recordClientFailure(
                    $relatedModel,
                    $typeKey,
                    $dynamicEmail,
                    null,
                    \App\Models\ProposalEmailLog::invalidAddressReason($dynamicEmail)
                );
            }

            // Determine recipients
            // loadMissing para o warning de papéis em falta poder nomear o tipo (LF-100169).
            $setting->loadMissing('notificationType');
            $recipients = self::getRecipients($setting, $relatedModel, $dynamicEmail, $excludeUserId);
            if ($skipRecipientKeys !== []) {
                $recipients = array_values(array_filter(
                    $recipients,
                    fn ($recipient) => ! in_array(self::recipientKey($recipient), $skipRecipientKeys, true)
                ));
            }

            // LF-1773: an insurance client who answered «Não» to email does not
            // get it. Only the client's own copy is held back, and the attempt
            // is recorded so the policy page shows «não enviado».
            if ($dynamicAddress !== null && \App\Services\Insurance\InsuranceClientEmailGate::blocks($typeKey, $relatedModel)) {
                $recipients = array_values(array_filter(
                    $recipients,
                    fn ($recipient) => mb_strtolower(trim((string) ($recipient instanceof User ? $recipient->email : $recipient))) !== $dynamicAddress
                ));
                \App\Services\Insurance\InsuranceClientEmailGate::record(
                    $typeKey,
                    $relatedModel,
                    $dynamicAddress,
                    \App\Models\InsuranceClientEmailLog::STATUS_BLOCKED,
                    \App\Models\InsuranceClientEmailLog::REASON_NO_EMAIL_CONSENT
                );
                Log::info("Email notification '{$typeKey}' held back: the insurance client did not authorise email");
                if (empty($recipients)) {
                    return false;
                }
                $dynamicAddress = null;
            }

            if (empty($recipients)) {
                Log::warning("No recipients found for email notification '{$typeKey}'");
                return false;
            }

            // Get notification class name
            $notificationClass = self::getNotificationClass($typeKey);
            if (!class_exists($notificationClass)) {
                Log::error("Notification class '{$notificationClass}' not found for type '{$typeKey}'");
                return false;
            }

            // LF-252: every email to the client of a credit or real-estate
            // process carries his withdrawal link. Added here, for the client's
            // own copy only, so a sender that forgot it is still covered and
            // staff copies never get the client's link.
            $clientWithdrawUrl = $dynamicAddress !== null && empty($data['rgpd_withdraw_url'])
                ? self::clientWithdrawUrl($typeKey, $relatedModel, $dynamicAddress)
                : null;

            // Send notifications
            $delivered = 0;
            $failed = 0;
            $dynamicFailed = $dynamicInvalid;
            $dynamicAddressed = false;
            $skippedDown = 0;

            foreach ($recipients as $recipient) {
                $address = $recipient instanceof User
                    ? $recipient->email
                    : (is_string($recipient) ? $recipient : null);
                $isDynamic = $dynamicAddress !== null
                    && $address !== null
                    && mb_strtolower(trim($address)) === $dynamicAddress;
                $dynamicAddressed = $dynamicAddressed || $isDynamic;

                $payload = ($isDynamic && $clientWithdrawUrl !== null)
                    ? $data + ['rgpd_withdraw_url' => $clientWithdrawUrl]
                    : $data;
                // LF-1772 (#1247 review): links that let the CLIENT decide
                // (the recording consent) go in the client's own copy only;
                // a staff copy would let someone else decide for them.
                if (! $isDynamic) {
                    $payload = array_diff_key($payload, array_flip(self::CLIENT_ONLY_KEYS));
                }

                // LF-100646: as cópias de um email de cliente vão sem o link
                // pessoal dele; quem recebe continua o mesmo, só muda o conteúdo.
                if (! $isDynamic && EmailNotificationType::isClientFacingKey($typeKey)) {
                    $payload = self::withoutClientLinks($payload);
                }

                try {
                    if ($recipient instanceof User) {
                        // Send to User model (supports both email and in-app)
                        $recipient->notify(new $notificationClass($payload, $relatedModel));
                    } elseif (is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                        // Send to email address directly (email only)
                        Notification::route('mail', $recipient)
                            ->notify(new $notificationClass($payload, $relatedModel));
                    } else {
                        // Não é um destinatário endereçável — não conta como entregue.
                        $failed++;
                        continue;
                    }
                    $delivered++;
                    if ($isDynamic) {
                        \App\Services\Insurance\InsuranceClientEmailGate::record($typeKey, $relatedModel, $address, \App\Models\InsuranceClientEmailLog::STATUS_SENT);
                    }
                } catch (\Exception $e) {
                    $failed++;
                    if ($isDynamic) {
                        $dynamicFailed = true;
                        \App\Services\Insurance\InsuranceClientEmailGate::record($typeKey, $relatedModel, $address, \App\Models\InsuranceClientEmailLog::STATUS_FAILED);
                        // LF-1133: a falha para o CLIENTE deixa rasto no
                        // histórico do processo (endereço, tipo de email e
                        // mensagem do relay) — é o que a Gestora de Crédito vê
                        // no processo, em vez de uma linha num log de servidor
                        // a que não tem acesso. Vale para envios manuais e
                        // para o scheduler: ambos passam por aqui.
                        if ($relatedModel instanceof \App\Models\Proposal) {
                            \App\Models\ProposalEmailLog::recordClientFailure(
                                $relatedModel,
                                $typeKey,
                                $address,
                                $recipient instanceof User ? $recipient->name : null,
                                $e->getMessage()
                            );
                        }
                    }
                    // LF-100506: com o disjuntor armado não houve tentativa — uma
                    // linha no fim (só ids), não uma por destinatário.
                    if ($e instanceof \App\Mail\Transport\MailServerUnavailable) {
                        $skippedDown++;
                        continue;
                    }
                    Log::error("Failed to send notification '{$typeKey}' to recipient: " . ($recipient instanceof User ? $recipient->email : $recipient), [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($skippedDown > 0) {
                Log::warning("Email notification '{$typeKey}' not attempted: " . \App\Support\MailCircuitBreaker::reason(), [
                    'related_type' => $relatedModel ? class_basename($relatedModel) : null,
                    'related_id' => $relatedModel?->getKey(),
                    'recipients' => $skippedDown,
                ]);
                if ($delivered === 0) {
                    return false;
                }
            }

            $total = count($recipients);

            // Passaram um endereço de cliente, mas a configuração do tipo não o
            // usa (recipient_type sem 'form_email'): o email foi só para dentro
            // de casa. Não é o que esta correcção trata — o retorno continua a
            // descrever o que foi tentado — mas fica registado, porque à vista
            // do processo é indistinguível de "o cliente foi avisado".
            if ($dynamicAddress !== null && !$dynamicAddressed) {
                Log::warning("Email notification '{$typeKey}' was given a client address but the type's recipient configuration does not include it (user_related_field is not 'form_email')");
            }

            // O destinatário externo é sempre o interlocutor do processo (o
            // cliente). Se as cópias internas saíram mas a dele não, o envio
            // NÃO foi um sucesso: quem chama usa este retorno para decidir se
            // o cliente foi mesmo contactado (sent_at do consentimento RGPD,
            // flag docs_request_send_failed) e um "true" aqui transforma uma
            // avaria de transporte em "o cliente não respondeu".
            if ($dynamicFailed) {
                Log::error("Email notification '{$typeKey}' failed for the client recipient ({$delivered}/{$total} delivered)");
                return false;
            }

            if ($delivered === 0) {
                Log::error("Email notification '{$typeKey}' was not delivered to any of the {$total} recipient(s)");
                return false;
            }

            if ($failed > 0) {
                Log::warning("Email notification '{$typeKey}' partially sent: {$delivered} of {$total} recipient(s) delivered, {$failed} failed");
            } else {
                Log::info("Email notification '{$typeKey}' sent to {$delivered} of {$total} recipient(s)");
            }

            return true;
        } catch (\Exception $e) {
            Log::error("Error sending email notification '{$typeKey}': " . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * Utilizadores com algum dos papéis indicados.
     *
     * `whereHas` e não `User::role()`: o scope do Spatie ATIRA RoleDoesNotExist se
     * UM dos nomes não existir, o que matava a notificação inteira. Um papel que
     * não existe não contribui com ninguém (e fica um warning com o nome); os que
     * existem continuam a resolver.
     */
    private static function usersWithRoles($roles, ?string $typeKey = null): \Illuminate\Support\Collection
    {
        $names = array_values(array_filter((array) $roles));
        if ($names === []) {
            return collect();
        }

        $existing = \Spatie\Permission\Models\Role::whereIn('name', $names)->pluck('name')->all();
        $missing = array_values(array_diff($names, $existing));
        if ($missing !== []) {
            Log::warning('Email notification' . ($typeKey ? " '{$typeKey}'" : '') . ' refers to role(s) that do not exist: ' . implode(', ', $missing));
        }
        if ($existing === []) {
            return collect();
        }

        return User::whereHas('roles', fn ($q) => $q->whereIn('name', $existing))->get();
    }

    /**
     * Get recipients based on settings
     *
     * @param EmailNotificationSetting $setting
     * @param Model|null $relatedModel
     * @param string|null $dynamicEmail Dynamic email for 'form_email' type
     * @param int|null $excludeUserId Optional user ID to exclude from the final list
     * @return array Array of User models or email addresses
     */
    public static function getRecipients(EmailNotificationSetting $setting, ?Model $relatedModel = null, ?string $dynamicEmail = null, ?int $excludeUserId = null): array
    {
        $recipients = [];

        // Get recipients based on recipient_type
        switch ($setting->recipient_type) {
            case 'roles':
                if ($setting->recipient_roles) {
                    $users = self::usersWithRoles($setting->recipient_roles, $setting->relationLoaded('notificationType') ? $setting->notificationType?->key : null);
                    $recipients = array_merge($recipients, $users->all());
                }
                break;

            case 'emails':
                if ($setting->recipient_emails) {
                    $recipients = array_merge($recipients, $setting->recipient_emails);
                }
                break;

            case 'user_related':
                if ($setting->user_related_field) {
                    // Handle form_email as a special case - use dynamic email instead of looking up user
                    if ($setting->user_related_field === 'form_email') {
                        if ($dynamicEmail && filter_var($dynamicEmail, FILTER_VALIDATE_EMAIL)) {
                            $recipients[] = $dynamicEmail;
                        }
                    } elseif ($relatedModel) {
                        $userId = $relatedModel->{$setting->user_related_field};
                        if ($userId) {
                            $user = User::find($userId);
                            if ($user) {
                                $recipients[] = $user;
                            }
                        }
                    }
                }
                break;

            case 'mixed':
                // Get users by roles
                if ($setting->recipient_roles) {
                    $users = self::usersWithRoles($setting->recipient_roles, $setting->relationLoaded('notificationType') ? $setting->notificationType?->key : null);
                    $recipients = array_merge($recipients, $users->all());
                }

                // Get specific emails
                if ($setting->recipient_emails) {
                    $recipients = array_merge($recipients, $setting->recipient_emails);
                }

                // Get user-related recipient
                if ($setting->user_related_field) {
                    // Handle form_email as a special case - use dynamic email instead of looking up user
                    if ($setting->user_related_field === 'form_email') {
                        if ($dynamicEmail && filter_var($dynamicEmail, FILTER_VALIDATE_EMAIL)) {
                            $recipients[] = $dynamicEmail;
                        }
                    } elseif ($relatedModel) {
                        $userId = $relatedModel->{$setting->user_related_field};
                        if ($userId) {
                            $user = User::find($userId);
                            if ($user) {
                                $recipients[] = $user;
                            }
                        }
                    }
                }
                break;
        }

        // LF-100152 — rede de segurança. Num tipo que serve o cliente
        // (EmailNotificationType::CLIENT_FACING_KEYS) o endereço externo entra
        // SEMPRE, mesmo que a linha gravada diga «só funções» ou «só emails»:
        // a página já não deixa gravar isso, mas uma linha anterior a esta
        // correcção (ou escrita por fora da página) não pode transformar o
        // pedido RGPD num email só para dentro de casa com sent_at preenchido.
        // Fica um aviso no log porque a configuração foi, nesse ponto, ignorada.
        if ($dynamicEmail
            && filter_var($dynamicEmail, FILTER_VALIDATE_EMAIL)
            && !$setting->includesFormEmail()) {
            // loadMissing, não acesso preguiçoso: fora de produção o
            // AppServiceProvider proíbe lazy loading em modelos hidratados em
            // lote, e uma linha vinda de um ->get() rebentava aqui.
            $type = $setting->loadMissing('notificationType')->notificationType;
            if ($type && $type->isClientFacing()) {
                $recipients[] = $dynamicEmail;
                Log::warning(
                    "Email notification '{$type->key}' is client-facing but its recipient configuration does not include the client"
                    . " (recipient_type '{$setting->recipient_type}', user_related_field '" . ($setting->user_related_field ?? 'null') . "'):"
                    . ' the client address was added anyway — fix it in Administração → Definições de Email'
                );
            }
        }

        // Add the direct supervisor (responsável hierárquico) when enabled. The
        // base person is the notification's main user-related recipient — usually
        // the consultant (creator_id) or policy owner (user_id), and the newly
        // assigned responsible (assigned_id) for assignment notifications. Falls
        // back to creator/user/assignee when no user field is configured.
        // Never applied to client-facing emails (form_email recipient).
        if ($setting->include_supervisor
            && $relatedModel
            && $setting->user_related_field !== 'form_email') {
            $field = $setting->user_related_field;
            $baseUserId = ($field && $relatedModel->{$field})
                ? $relatedModel->{$field}
                : ($relatedModel->creator_id ?? $relatedModel->user_id ?? $relatedModel->assigned_id ?? null);
            if ($baseUserId) {
                $supervisor = optional(User::find($baseUserId))->supervisor;
                if ($supervisor) {
                    $recipients[] = $supervisor;
                }
            }
        }

        // Add the assigned user (responsável atribuído) when enabled — resolved
        // from the related model's assigned_id. Never for client-facing emails.
        if ($setting->include_assigned
            && $relatedModel
            && $setting->user_related_field !== 'form_email'
            && !empty($relatedModel->assigned_id)) {
            $assigned = User::find($relatedModel->assigned_id);
            if ($assigned) {
                $recipients[] = $assigned;
            }
        }

        // LF-100473 — a Gestora de Crédito atribuída ao processo (credit_manager_id)
        // junta-se aos destinatários já configurados quando o tipo o pede. É
        // aditivo: não substitui cargos, emails nem user_related_field. Sem
        // gestora atribuída não acrescenta nada. Nunca para emails ao cliente.
        if ($setting->include_credit_manager
            && $relatedModel
            && $setting->user_related_field !== 'form_email'
            && !empty($relatedModel->credit_manager_id)) {
            $creditManager = User::find($relatedModel->credit_manager_id);
            if ($creditManager) {
                $recipients[] = $creditManager;
            }
        }

        // Remove duplicates
        $uniqueRecipients = [];
        $seenEmails = [];

        foreach ($recipients as $recipient) {
            if ($recipient instanceof User) {
                if ($excludeUserId !== null && $recipient->id === $excludeUserId) {
                    continue;
                }
                // LF-100429 — a Designer 3D (externa, recusada nos processos,
                // apólices e leads) nunca recebe por email um registo de negócio,
                // mesmo que ainda esteja em seu nome (creator_id, user_id,
                // assigned_id…) ou que um admin lhe junte o papel. Só os emails
                // sobre ela própria (o modelo relacionado é ela) lhe chegam.
                if (VisualDesignerAccess::restricts($recipient)
                    && !($relatedModel instanceof User && $relatedModel->is($recipient))) {
                    continue;
                }
                // LF-100653 — quem foi arquivado (papel Inactive) deixa de receber
                // dados de clientes por email, venha como cargo, campo do registo,
                // responsável hierárquico, atribuído ou gestora de crédito. Mesma
                // regra da plataforma (EnsureUserIsActive::isInactive). Os emails
                // escritos à mão (strings) não passam por aqui; só os emails sobre
                // a própria pessoa (o modelo relacionado é ela) lhe chegam.
                if (\App\Http\Middleware\EnsureUserIsActive::isInactive($recipient)
                    && !($relatedModel instanceof User && $relatedModel->is($recipient))) {
                    continue;
                }
                if (!in_array($recipient->email, $seenEmails)) {
                    $uniqueRecipients[] = $recipient;
                    $seenEmails[] = $recipient->email;
                }
            } elseif (is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                if (!in_array($recipient, $seenEmails)) {
                    $uniqueRecipients[] = $recipient;
                    $seenEmails[] = $recipient;
                }
            }
        }

        return $uniqueRecipients;
    }

    /**
     * LF-100369 D13 — who a type WOULD reach right now, as stable keys
     * ("user:12", "mail:a@b.pt"). Empty when the type is missing, inactive or
     * switched off. Used to hand a second notification of the same request
     * the people the first one already reaches (send()'s $skipRecipientKeys).
     *
     * @return array<int,string>
     */
    public static function addressesClient(string $typeKey, ?Model $relatedModel, string $clientEmail): bool
    {
        // LF-100646 — o envio chega mesmo ao cliente? Quem diz à equipa «foi
        // enviado ao novo endereço» pergunta isto, porque send() devolve true
        // também quando só as cópias internas saíram.
        try {
            $setting = EmailNotificationType::where('key', $typeKey)->where('is_active', true)->first()?->setting;
            if (! $setting || ! $setting->is_enabled) {
                return false;
            }
            $client = mb_strtolower(trim($clientEmail));

            foreach (self::getRecipients($setting->loadMissing('notificationType'), $relatedModel, $clientEmail) as $recipient) {
                $address = $recipient instanceof User ? $recipient->email : (is_string($recipient) ? $recipient : null);
                if ($address !== null && mb_strtolower(trim($address)) === $client) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning("Could not resolve recipients of '{$typeKey}': " . $e->getMessage());

            return false;
        }
    }

    public static function recipientKeys(string $typeKey, ?Model $relatedModel = null, ?int $excludeUserId = null): array
    {
        try {
            $notificationType = EmailNotificationType::where('key', $typeKey)
                ->where('is_active', true)
                ->first();
            $setting = $notificationType?->setting;
            if (! $setting || ! $setting->is_enabled) {
                return [];
            }

            return array_values(array_filter(array_map(
                fn ($recipient) => self::recipientKey($recipient),
                self::getRecipients($setting, $relatedModel, null, $excludeUserId)
            )));
        } catch (\Throwable $e) {
            Log::warning("Could not resolve recipients of '{$typeKey}': " . $e->getMessage());

            return [];
        }
    }

    /**
     * LF-100188 — quem recebe CÓPIA de um tipo cujo destinatário principal é
     * escolhido pelo próprio envio (EmailNotificationType::FIXED_PRIMARY_RECIPIENT_KEYS):
     * os bancos de um processo, o cliente. É a configuração da página, lida
     * como em qualquer outro tipo (funções, emails, utilizador relacionado,
     * responsável, Gestora de Crédito), sem o endereço dinâmico — esse é o
     * principal e o envio trata dele. Vazio quando o tipo está desligado, não
     * admite cópias, ou a resolução falha (as cópias nunca bloqueiam o envio).
     *
     * @param  array<int,string>  $exclude  endereços que já recebem (o principal)
     * @return array<int, array{email: string, name: string}>
     */
    public static function copyRecipients(string $typeKey, ?Model $relatedModel = null, array $exclude = []): array
    {
        try {
            $type = EmailNotificationType::where('key', $typeKey)->where('is_active', true)->first();
            $setting = $type?->setting;
            if (! $type || ! $type->allowsCopies() || ! $setting || ! $setting->is_enabled) {
                return [];
            }

            $seen = array_map(fn ($e) => mb_strtolower(trim((string) $e)), $exclude);
            $copies = [];
            foreach (self::getRecipients($setting->loadMissing('notificationType'), $relatedModel) as $recipient) {
                $email = $recipient instanceof User ? $recipient->email : (is_string($recipient) ? $recipient : null);
                $key = $email ? mb_strtolower(trim($email)) : null;
                if (! $key || ! filter_var($email, FILTER_VALIDATE_EMAIL) || in_array($key, $seen, true)) {
                    continue;
                }
                $seen[] = $key;
                $copies[] = ['email' => $email, 'name' => $recipient instanceof User ? $recipient->name : $email];
            }

            return $copies;
        } catch (\Throwable $e) {
            Log::warning("Could not resolve copy recipients of '{$typeKey}': " . $e->getMessage());

            return [];
        }
    }

    /**
     * LF-100646 — o payload de uma cópia: tudo o que traga um link público do
     * cliente (qualquer rota em /publico ou /marketing, que abrem só com o
     * token) sai, seja qual for a chave, e client_link_removed diz aos
     * templates para mostrarem a nota em vez do botão.
     */
    private static function withoutClientLinks(array $data): array
    {
        $removed = false;
        $strip = function (array $values) use (&$strip, &$removed): array {
            foreach ($values as $key => $value) {
                if (is_array($value)) {
                    $values[$key] = $strip($value);
                } elseif (is_string($value) && preg_match('~https?://[^/\s]+/(publico|marketing)/~i', $value)) {
                    $values[$key] = null;
                    $removed = true;
                }
            }

            return $values;
        };
        $data = $strip($data);

        return $removed ? $data + ['client_link_removed' => true] : $data;
    }

    /**
     * LF-252 — the withdrawal link for a client-facing email of a credit or
     * real-estate process, resolved by the RECIPIENT's address: the consent of
     * the titular/owner the email goes to, and nobody else's (#819 review — a
     * co-holder used to get the 1st titular's page, with his NIF, email and
     * phone). No exact match, or an address shared by two titulares: no link.
     * Null for any other type or model; the confirmation of a
     * refusal/withdrawal (rgpd_consent_rejected) does not get one.
     */
    private static function clientWithdrawUrl(string $typeKey, ?Model $relatedModel, string $recipient): ?string
    {
        if (! EmailNotificationType::isClientFacingKey($typeKey) || $typeKey === 'rgpd_consent_rejected') {
            return null;
        }

        try {
            return match (true) {
                $relatedModel instanceof \App\Models\Proposal => \App\Models\ProposalRgpdConsent::withdrawUrlForRecipient($relatedModel, $recipient),
                $relatedModel instanceof \App\Models\RealEstateProcess => \App\Models\RealEstateRgpdConsent::withdrawUrlForProcess($relatedModel, $recipient),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::warning("Could not resolve the RGPD withdrawal link of '{$typeKey}': " . $e::class);

            return null;
        }
    }

    private static function recipientKey(mixed $recipient): ?string
    {
        if ($recipient instanceof User) {
            return 'user:' . $recipient->id;
        }

        return is_string($recipient) ? 'mail:' . mb_strtolower(trim($recipient)) : null;
    }

    /**
     * Get notification class name for a type key
     *
     * @param string $typeKey
     * @return string
     */
    private static function getNotificationClass(string $typeKey): string
    {
        // Convert snake_case to StudlyCase
        $className = str_replace('_', '', ucwords($typeKey, '_')) . 'Notification';
        return "App\\Notifications\\{$className}";
    }

    /**
     * Check if a notification type is enabled.
     *
     * send() asks this on its way to resolving recipients. Emails that cannot
     * go through send() — the ones addressed to an address chosen inside a
     * process, such as the banks a Gestora de Crédito picks, rather than to a
     * role — call it directly so they still obey the admin's switch.
     *
     * @param string $typeKey
     * @return bool
     */
    public static function isEnabled(string $typeKey): bool
    {
        if ($typeKey === \App\Services\MidaMeet\Finance\EmailSettingsFinancialAlertDelivery::TYPE) {
            return false;
        }
        $notificationType = EmailNotificationType::where('key', $typeKey)
            ->where('is_active', true)
            ->first();

        if (!$notificationType) {
            return false;
        }

        $setting = $notificationType->setting;
        return $setting && $setting->is_enabled;
    }
}


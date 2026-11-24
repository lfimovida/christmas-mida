<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use App\Models\GeneralSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmailSettingsController extends Controller
{
    private const FINANCIAL_ALERT_KEY = 'mida_finance_alert';

    private function rejectFinancialAlertMutation(EmailNotificationType $type): void
    {
        if ($type->key === self::FINANCIAL_ALERT_KEY) {
            throw ValidationException::withMessages(['is_enabled' => 'Os alertas financeiros estão desativados até aprovação operacional.']);
        }
    }
    /**
     * Check if user has access to email settings
     */
    private function checkAccess(): void
    {
        $user = auth()->user();
        if (!$user || !$user->hasAnyRole(['CEO', 'SuperAdmin', 'MarketingDirector'])) {
            abort(403, 'Não tem permissão para aceder a esta página.');
        }
    }

    /**
     * Display email settings page
     */
    public function index(): Response
    {
        $this->checkAccess();

        $notificationTypes = EmailNotificationType::with('setting')
            ->orderBy('category')
            ->orderBy('name')
            ->get()
            ->map(function ($type) {
                $setting = $type->setting;
                return [
                    'id' => $type->id,
                    'key' => $type->key,
                    'name' => $type->name,
                    'description' => $type->description,
                    'category' => $type->category,
                    'is_active' => $type->is_active,
                    // LF-100152: o ecrã bloqueia o destinatário «form_email»
                    // nos tipos que servem o cliente.
                    'is_client_facing' => $type->isClientFacing(),
                    // LF-100188: destinatário principal escolhido pelo envio
                    // (banco, cliente, o próprio utilizador). A configuração
                    // define só as cópias — ou nada, quando não as admite.
                    'fixed_primary_recipient' => $type->fixedPrimaryRecipient(),
                    'allows_copies' => $type->allowsCopies(),
                    // Whether a WhatsApp template is actually mapped for this
                    // type (LF-152). Without it the page offered "Canal de
                    // Envio" on all 61 enabled types while only two can ever
                    // send: the other 59 saved, flashed success, and produced
                    // nothing — the send path is never even reached for them.
                    'has_whatsapp_template' => \App\Services\WhatsAppService::templateName($type->key) !== null,
                    'setting' => $setting ? [
                        'id' => $setting->id,
                        'is_enabled' => $setting->is_enabled,
                        'channel' => $setting->channel ?? 'email',
                        'recipient_type' => $setting->recipient_type,
                        'recipient_roles' => $setting->recipient_roles ?? [],
                        'recipient_emails' => $setting->recipient_emails ?? [],
                        'user_related_field' => $setting->user_related_field,
                        'include_supervisor' => $setting->include_supervisor,
                        'include_assigned' => $setting->include_assigned,
                        'include_credit_manager' => $setting->include_credit_manager,
                        'mail_enabled' => $setting->mail_enabled ?? true,
                        'push_enabled' => (bool) ($setting->push_enabled ?? false),
                    ] : null,
                ];
            });

        // Get all roles for dropdown
        $roles = Role::all()->map(function ($role) {
            return [
                'name' => $role->name,
                'display_name' => $role->display_name ?? $role->name,
            ];
        });

        // Get available user-related fields based on common models
        $userRelatedFields = [
            'creator_id' => 'Criador da Proposta/Processo',
            'user_id' => 'Utilizador Associado',
            'assigned_id' => 'Responsável Atribuído',
            'assigned_to_id' => 'Atribuído a',
            // LF-148: recipient of the GC assignment notification. Without it the
            // backoffice renders the stored credit_manager_id as "no field chosen",
            // and any edit silently drops the recipient.
            'credit_manager_id' => 'Gestor(a) de Crédito Atribuída',
            // LF-148: recipient of the "process waiting for a GC" notice. Not a
            // column — an accessor on Proposal that climbs the supervisor chain.
            'structure_ddj_id' => 'DDJ da Estrutura',
            // LF-1773 (D): accessor on Proposal — the consultant who declared
            // the CC reading a person of this insurance proposal contested.
            'emission_cc_read_declarer_id' => 'Consultor que declarou a leitura do CC (seguros)',
            // LF-100383: accessor on RealEstateProcess — the consultant the card
            // shows (assigned, else creator), else the CEO.
            'responsible_consultant_id' => 'Consultor Responsável (atribuído → criador → CEO)',
            // LF-100445 + LF-100512: both AcademyVideoGeneration (video asked of Mida)
            // and MidaMeeting (Mida sent to a meeting) keep the requester in
            // `requested_by`; the key is the model column the recipient is read
            // from, so it cannot be renamed. One key, one label naming both —
            // a duplicate array key silently kept only the last one. Without the
            // entry the page shows the stored field as "no field chosen" and an
            // edit silently drops the recipient (same trap as LF-148).
            'requested_by' => 'Quem pediu (vídeo da Mida / Mida à reunião)',
            // LF-1138: o diretor dono do candidato (AcademyCandidate) — a
            // candidatura feita no microsite dele.
            'owner_id' => 'Diretor Dono do Candidato',
            'form_email' => 'Email do Formulário (dinâmico)', // Only shown for recruitment_candidate_confirmation in frontend
        ];

        return Inertia::render('Admin/EmailSettings', [
            'notificationTypes' => $notificationTypes,
            'roles' => $roles,
            'userRelatedFields' => $userRelatedFields,
            'categories' => EmailNotificationType::distinct()->pluck('category')->sort()->values(),
            'whatsapp' => $this->whatsAppSwitchState(),
            // LF-100389 — números de WhatsApp das equipas (null com a flag desligada).
            'whatsappTeams' => \App\Support\Features::whatsappTeams() && \App\Services\TeamWhatsApp\TeamWhatsApp::canManageSettings(auth()->user())
                ? \App\Services\TeamWhatsApp\TeamWhatsApp::settings()
                : null,
        ]);
    }

    /**
     * The «Envio por WhatsApp» switch and who flipped it last. The date is the
     * value row's updated_at, only meaningful once someone has changed it — the
     * migration that seeded the row is not a change anyone made.
     */
    private function whatsAppSwitchState(): array
    {
        $row = GeneralSetting::where('key', 'whatsapp_enabled')->first();
        $changedBy = GeneralSetting::getValue('whatsapp_enabled_changed_by');
        $changedByName = $changedBy ? User::find($changedBy)?->name : null;

        return [
            'enabled' => WhatsAppService::enabled(),
            'changed_by_name' => $changedByName,
            'changed_at' => $changedBy && $row?->updated_at ? $row->updated_at->format('d-m-Y H:i') : null,
        ];
    }

    /**
     * LF-100389 — o número de WhatsApp de cada equipa (Seguros, Imobiliário).
     * Fase 1: só o número apresentado e «ativo»; nada é enviado. O
     * phone_number_id da Meta é da fase 2. Só CEO e SuperAdmin
     * (TeamWhatsApp::canManageSettings), não todo o acesso desta página.
     */
    public function updateWhatsAppTeams(Request $request)
    {
        $this->checkAccess();
        abort_unless(\App\Support\Features::whatsappTeams(), 404);
        abort_unless(\App\Services\TeamWhatsApp\TeamWhatsApp::canManageSettings($request->user()), 403);

        $rules = ['teams' => ['required', 'array']];
        foreach (array_keys(\App\Services\TeamWhatsApp\TeamWhatsApp::TEAMS) as $team) {
            $rules["teams.{$team}"] = ['sometimes', 'array'];
            $rules["teams.{$team}.phone"] = ['nullable', 'string', 'max:20'];
            $rules["teams.{$team}.active"] = ["required_with:teams.{$team}", 'boolean'];
        }
        $validated = $request->validate($rules);

        $teams = [];
        $errors = [];
        foreach (array_keys(\App\Services\TeamWhatsApp\TeamWhatsApp::TEAMS) as $team) {
            // Só as equipas conhecidas; uma chave inventada (ex.: «credito») é ignorada.
            if (empty($validated['teams'][$team]) || ! is_array($validated['teams'][$team])) {
                continue;
            }
            $row = $validated['teams'][$team];
            $raw = trim((string) ($row['phone'] ?? ''));
            $e164 = $raw === '' ? null : \App\Support\PhoneNumber::toE164($raw);
            if ($raw !== '' && $e164 === null) {
                $errors["teams.{$team}.phone"] = 'Número inválido.';
            }
            $active = (bool) ($row['active'] ?? false);
            // Only an empty field is «missing»; a mistyped one keeps «Número inválido».
            if ($active && $raw === '') {
                $errors["teams.{$team}.phone"] = 'Indique o número antes de ativar.';
            }
            $teams[$team] = ['phone' => $e164, 'active' => $active];
        }
        if ($errors !== []) {
            return back()->withErrors($errors);
        }

        DB::transaction(fn () => \App\Services\TeamWhatsApp\TeamWhatsApp::saveSettings($teams, auth()->id()));

        return back()->with('success', 'Números de WhatsApp das equipas guardados.');
    }

    /**
     * Turn the WhatsApp channel on or off (LF-152).
     *
     * Off stops every outbound message — notifications and the free text a note
     * carries to the client — through WhatsAppService::enabled(); email is
     * untouched and inbound messages keep being recorded.
     *
     * It also RE-ROUTES every WhatsApp-capable notification type: on sets them
     * to "Email + WhatsApp", off puts them back to "Email". Two reasons. One
     * decision instead of nine: turning the channel on and then having to flip
     * eight selectors by hand is how a type gets forgotten, and a forgotten type
     * fails silently — it simply never sends. And honesty: with the master
     * switch off, a selector still reading "Email + WhatsApp" was describing an
     * envio that could not happen.
     *
     * Capable means "has a template mapped in services.whatsapp.templates", so a
     * ninth type added tomorrow is included without touching this code, and the
     * internal alerts (whatsapp_client_replied) are left alone — they have no
     * Meta template and are not client messages.
     *
     * What this costs: a per-type choice does not survive a round trip through
     * the switch. Deliberate — the switch is the decision, the selector is the
     * detail — but worth knowing before someone curates the eight and then
     * toggles the channel off and on.
     */
    public function updateWhatsApp(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'enabled' => 'required|boolean',
        ]);
        $enabled = (bool) $validated['enabled'];

        if ($enabled !== WhatsAppService::enabled()) {
            DB::transaction(function () use ($enabled) {
                // updateOrCreate rather than setValue: setValue silently does
                // nothing when the row is missing, and the screen would then say
                // "desligado" while the channel stays on.
                GeneralSetting::updateOrCreate(
                    ['key' => 'whatsapp_enabled'],
                    ['value' => $enabled ? 'true' : 'false', 'type' => 'boolean']
                )->touch();
                GeneralSetting::updateOrCreate(
                    ['key' => 'whatsapp_enabled_changed_by'],
                    ['value' => (string) auth()->id(), 'type' => 'integer']
                );

                $retuned = self::retuneCapableTypes($enabled);

                Log::info('WhatsApp channel toggled', [
                    'enabled'       => $enabled,
                    'user_id'       => auth()->id(),
                    'types_retuned' => $retuned,
                ]);
            });
        }

        return redirect()->back()->with(
            'success',
            $enabled
                ? 'Envio por WhatsApp ligado — os avisos ao cliente passam a sair por email e WhatsApp.'
                : 'Envio por WhatsApp desligado — os avisos ao cliente voltam a sair só por email.'
        );
    }

    /**
     * Point every WhatsApp-capable notification type at the channel the master
     * switch implies, and return how many were changed.
     *
     * Only types with a template mapped are touched: without one the send is
     * refused anyway, and offering the channel would be describing something
     * that cannot happen. Rows already on the target channel are left alone, so
     * the count in the log is the real number of changes.
     */
    private static function retuneCapableTypes(bool $enabled): int
    {
        $channel = $enabled ? 'both' : 'email';
        $keys = array_keys(config('services.whatsapp.templates', []));

        if (empty($keys)) {
            return 0;
        }

        return EmailNotificationSetting::whereIn(
            'email_notification_type_id',
            EmailNotificationType::whereIn('key', $keys)->pluck('id')
        )->where('channel', '!=', $channel)->update(['channel' => $channel]);
    }

    /**
     * Update email notification setting
     */
    public function update(Request $request, $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'is_enabled' => 'required|boolean',
            // 'whatsapp' sozinho NÃO é aceite (LF-152). O EmailNotificationService
            // não lê esta coluna — só o is_enabled — por isso o email sai sempre, e
            // guardar 'whatsapp' comportar-se-ia exatamente como 'both' enquanto
            // prometia a quem o escolhesse que os emails deixavam de sair.
            //
            // O seletor no admin já só oferece duas opções por esta razão, mas a
            // guarda vivia apenas no JSX: repor a terceira <option>, ou escrever o
            // valor por seeder ou por um POST à mão, trazia o problema de volta em
            // silêncio. Recusar aqui põe a regra onde não depende de ninguém se
            // lembrar de um comentário no frontend.
            'channel' => 'nullable|in:email,both',
            'recipient_type' => 'required|in:roles,emails,user_related,mixed',
            'recipient_roles' => 'nullable|array',
            'recipient_roles.*' => 'string',
            'recipient_emails' => 'nullable|array',
            'recipient_emails.*' => 'email',
            'user_related_field' => 'nullable|string',
            'include_supervisor' => 'nullable|boolean',
            'include_assigned' => 'nullable|boolean',
            'include_credit_manager' => 'nullable|boolean',
            'mail_enabled' => 'nullable|boolean',
            'push_enabled' => 'nullable|boolean',
        ]);

        $notificationType = EmailNotificationType::findOrFail($id);
        $this->rejectFinancialAlertMutation($notificationType);

        if ($error = $this->clientRecipientError($notificationType, $validated)) {
            throw ValidationException::withMessages(['user_related_field' => $error]);
        }

        $setting = $notificationType->setting;
        if (!$setting) {
            $setting = new EmailNotificationSetting();
            $setting->email_notification_type_id = $notificationType->id;
        }

        $validated = self::withoutWhatTheSendIgnores($notificationType, $validated);

        $setting->is_enabled = $validated['is_enabled'];
        $setting->channel = $validated['channel'] ?? 'email';
        $setting->recipient_type = $validated['recipient_type'];
        $setting->recipient_roles = $validated['recipient_roles'] ?? null;
        $setting->recipient_emails = $validated['recipient_emails'] ?? null;
        $setting->user_related_field = $validated['user_related_field'] ?? null;
        $setting->include_supervisor = $validated['include_supervisor'] ?? false;
        $setting->include_assigned = $validated['include_assigned'] ?? false;
        $setting->include_credit_manager = $validated['include_credit_manager'] ?? false;
        // LF-1462: ausente = ligado (só um tipo lê o campo).
        $setting->mail_enabled = $validated['mail_enabled'] ?? true;
        // LF-1468: ausente = desligado (o push só sai quando alguém o liga).
        $setting->push_enabled = $validated['push_enabled'] ?? false;
        $setting->save();

        return redirect()->back()->with('success', 'Configuração de email atualizada com sucesso.');
    }

    /**
     * Send test email using DB configuration
     */
    public function sendTest(Request $request, $id)
    {
        $this->checkAccess();

        $notificationType = EmailNotificationType::findOrFail($id);
        $this->rejectFinancialAlertMutation($notificationType);
        $mailDriver = config('mail.default');

        // Check if mail driver is configured
        if ($mailDriver === 'log') {
            Log::warning("Test email requested but mail driver is set to 'log' - email will only be logged");
            return redirect()->back()->with('error', 'O sistema de email não está configurado. O driver está definido como "log", o que significa que os emails são apenas registados nos logs e não são enviados. Configure SMTP no ficheiro .env (MAIL_MAILER=smtp).');
        }

        // Check if notification is enabled
        $setting = $notificationType->setting;
        if (!$setting || !$setting->is_enabled) {
            return redirect()->back()->with('error', 'Esta notificação não está ativada. Ative-a primeiro antes de testar.');
        }

        // Get recipients from settings
        $recipients = \App\Services\EmailNotificationService::getRecipients($setting, null);

        if (empty($recipients)) {
            return redirect()->back()->with('error', 'Não há destinatários configurados para esta notificação. Configure os destinatários antes de testar.');
        }

        try {
            // Use EmailNotificationService to send test email
            // We'll send to all configured recipients
            $testData = [
                'test' => true,
                'message' => 'Este é um email de teste para verificar a configuração.',
                'notification_type' => $notificationType->name,
            ];
            // LF-101106 — the policy variant only renders as itself with its sample data.
            if ($notificationType->key === \App\Services\Insurance\ProposalReceivedMessage::POLICY_TYPE) {
                $testData = $this->buildTestData($notificationType, null);
            }

            // Send synchronously to each recipient
            $notificationClass = 'App\\Notifications\\' . str_replace('_', '', ucwords($notificationType->key, '_')) . 'Notification';

            if (!class_exists($notificationClass)) {
                Log::error("Notification class '{$notificationClass}' not found for type '{$notificationType->key}'");
                return redirect()->back()->with('error', 'Classe de notificação não encontrada.');
            }

            $reflection = new \ReflectionClass($notificationClass);
            $getViewMethod = $reflection->getMethod('getView');
            $getViewMethod->setAccessible(true);
            $getSubjectMethod = $reflection->getMethod('getSubject');
            $getSubjectMethod->setAccessible(true);

            $notification = new $notificationClass($testData);
            $view = $getViewMethod->invoke($notification);
            $subject = $getSubjectMethod->invoke($notification);

            $sentCount = 0;
            foreach ($recipients as $recipient) {
                $email = $recipient instanceof \App\Models\User ? $recipient->email : $recipient;

                \Illuminate\Support\Facades\Mail::send(
                    $view,
                    [
                        'data' => $testData,
                        'relatedModel' => null,
                        'notifiable' => $email,
                    ],
                    function ($message) use ($email, $subject) {
                        $message->to($email)->subject($subject);
                    }
                );
                $sentCount++;
            }

            Log::info("Test email sent synchronously to {$sentCount} recipient(s) for notification type '{$notificationType->key}'");
            return redirect()->back()->with('success', "Email de teste enviado com sucesso para {$sentCount} destinatário(s) configurado(s).");
        } catch (\Exception $e) {
            Log::error('Failed to send test email: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'mail_driver' => $mailDriver,
            ]);
            return redirect()->back()->with('error', 'Erro ao enviar email de teste: ' . $e->getMessage());
        }
    }

    /**
     * Send test email to custom email address
     */
    public function sendTestCustom(Request $request, $id)
    {
        $this->checkAccess();

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'email'   => 'required|string|email',
            'variant' => 'nullable|string|in:reminder,ending,ultimatum',
        ]);

        $notificationType = EmailNotificationType::findOrFail($id);
        $this->rejectFinancialAlertMutation($notificationType);
        $mailDriver = config('mail.default');

        // Check if mail driver is configured
        if ($mailDriver === 'log') {
            Log::warning("Test email requested but mail driver is set to 'log' - email will only be logged");
            return redirect()->back()->with('error', 'O sistema de email não está configurado. O driver está definido como "log", o que significa que os emails são apenas registados nos logs e não são enviados. Configure SMTP no ficheiro .env (MAIL_MAILER=smtp).');
        }

        try {
            // Get notification class name
            $notificationClass = 'App\\Notifications\\' . str_replace('_', '', ucwords($notificationType->key, '_')) . 'Notification';

            if (!class_exists($notificationClass)) {
                Log::error("Notification class '{$notificationClass}' not found for type '{$notificationType->key}'");
                return redirect()->back()->with('error', 'Classe de notificação não encontrada.');
            }

            // Build representative sample data. For the day-driven reminder
            // types a variant (reminder/ending/ultimatum) fills in the real
            // fields (name, days_left, is_final_day) so the correct visual
            // variant AND subject render; other types keep the generic payload.
            $testData = $this->buildTestData($notificationType, $request->input('variant'));

            // Create notification instance with the same data so getSubject()
            // (which depends on is_final_day) matches the rendered body.
            $notification = new $notificationClass($testData);

            // Use reflection to access protected methods
            $reflection = new \ReflectionClass($notification);
            $getViewMethod = $reflection->getMethod('getView');
            $getViewMethod->setAccessible(true);
            $getSubjectMethod = $reflection->getMethod('getSubject');
            $getSubjectMethod->setAccessible(true);

            $view = $getViewMethod->invoke($notification);
            $subject = $getSubjectMethod->invoke($notification);

            // Send test email synchronously (not queued) directly to specified email
            // Use Mail facade directly to bypass queue
            \Illuminate\Support\Facades\Mail::send(
                $view,
                [
                    'data' => $testData,
                    'relatedModel' => null,
                    'notifiable' => $validated['email'],
                ],
                function ($message) use ($validated, $subject) {
                    $message->to($validated['email'])
                        ->subject($subject);
                }
            );

            Log::info("Test email sent synchronously to {$validated['email']} for notification type '{$notificationType->key}'");
            return redirect()->back()->with('success', 'Email de teste enviado com sucesso para ' . $validated['email']);
        } catch (\Exception $e) {
            Log::error('Failed to send test email: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'mail_driver' => $mailDriver,
            ]);
            return redirect()->back()->with('error', 'Erro ao enviar email de teste: ' . $e->getMessage());
        }
    }

    /**
     * Build the sample payload for a test email.
     *
     * For the two day-driven reminder types, an optional variant
     * (reminder | ending | ultimatum) fills in the real template fields
     * (client_name, days_left, is_final_day, …) so the "Testar Email
     * (customizado)" preview renders the exact variant the client would
     * receive — normal reminder, "faltam X dias", or the ultimatum — subject
     * included. Any other notification type keeps the generic test payload.
     */
    private function buildTestData(EmailNotificationType $type, ?string $variant): array
    {
        $generic = [
            'test' => true,
            'message' => 'Este é um email de teste para verificar a configuração.',
            'notification_type' => $type->name,
        ];

        $common = [
            'client_name' => 'Nome Apelido',
            'financing_type' => 'Crédito Habitação',
            'proposal_id' => 0,
            'rgpd_withdraw_url' => url('/'),
        ];

        if ($type->key === 'rgpd_consent_reminder') {
            $v = $variant === 'ultimatum'
                ? ['reminder_day' => 7, 'days_left' => 0, 'is_final_day' => true]
                : ['reminder_day' => 4, 'days_left' => 3, 'is_final_day' => false];

            return $generic + $common + $v + [
                'reminder_window' => 'rgpd',
                'signing_url' => url('/'),
                'consent_id' => 0,
                'deadline_date' => now()->addDays(7)->format('d-m-Y'),
            ];
        }

        // LF-101106 — the holder's «apólice emitida — falta um passo» (resend after issue).
        if ($type->key === \App\Services\Insurance\ProposalReceivedMessage::POLICY_TYPE) {
            return $generic + [
                'first_name' => 'Nome',
                'client_name' => 'Nome Apelido',
                'insurance_type' => 'Seguro de Vida',
                'proposal_id' => 0,
                'with_rgpd' => true,
                'policy_issued' => true,
                'policy_number' => 'RV04/123456',
                'consent_url' => url('/'),
            ];
        }

        if ($type->key === 'funding_documents_reminder') {
            $v = match ($variant) {
                'ultimatum' => ['reminder_day' => 30, 'days_left' => 0, 'is_final_day' => true],
                'ending'    => ['reminder_day' => 25, 'days_left' => 5, 'is_final_day' => false],
                default     => ['reminder_day' => 10, 'days_left' => 20, 'is_final_day' => false],
            };

            return $generic + $common + $v + [
                'reminder_window' => 'docs',
                'upload_url' => url('/'),
                'documents_filled' => 2,
                'documents_total' => 5,
                'deadline_date' => now()->addDays(30)->format('d-m-Y'),
            ];
        }

        return $generic;
    }

    /**
     * Bulk update multiple settings
     */
    public function bulkUpdate(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'settings' => 'required|array',
            'settings.*.id' => 'required|exists:email_notification_types,id',
            'settings.*.is_enabled' => 'required|boolean',
            // Mesma regra do update() individual acima.
            'settings.*.channel' => 'nullable|in:email,both',
            'settings.*.recipient_type' => 'required|in:roles,emails,user_related,mixed',
            'settings.*.recipient_roles' => 'nullable|array',
            'settings.*.recipient_emails' => 'nullable|array',
            'settings.*.user_related_field' => 'nullable|string',
            'settings.*.include_supervisor' => 'nullable|boolean',
            'settings.*.include_assigned' => 'nullable|boolean',
            'settings.*.include_credit_manager' => 'nullable|boolean',
            'settings.*.mail_enabled' => 'nullable|boolean',
            'settings.*.push_enabled' => 'nullable|boolean',
        ]);

        // Tudo ou nada: verifica-se cada tipo ANTES de gravar o primeiro, para
        // que um erro num tipo que serve o cliente não deixe metade do ecrã
        // gravada e a outra metade não.
        $types = EmailNotificationType::whereIn('id', array_column($validated['settings'], 'id'))
            ->get()
            ->keyBy('id');
        $errors = [];
        foreach ($validated['settings'] as $index => $settingData) {
            $type = $types->get($settingData['id']);
            if ($type?->key === self::FINANCIAL_ALERT_KEY) {
                $errors["settings.{$index}.is_enabled"] = 'Os alertas financeiros estão desativados até aprovação operacional.';
            }
            if ($type && ($error = $this->clientRecipientError($type, $settingData))) {
                $errors["settings.{$index}.user_related_field"] = $error;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // A validação acima já é «tudo ou nada»; a gravação também tem de ser,
        // senão uma avaria a meio do ciclo (BD, evento de modelo) deixa as
        // primeiras linhas gravadas e as restantes não — e o ecrã, que mostra
        // «Erro ao guardar», fica a mentir sobre metade delas.
        DB::transaction(function () use ($validated) {
            foreach ($validated['settings'] as $settingData) {
                $notificationType = EmailNotificationType::findOrFail($settingData['id']);
                $settingData = self::withoutWhatTheSendIgnores($notificationType, $settingData);
                $setting = $notificationType->setting;

                if (!$setting) {
                    $setting = new EmailNotificationSetting();
                    $setting->email_notification_type_id = $notificationType->id;
                }

                $setting->is_enabled = $settingData['is_enabled'];
                $setting->channel = $settingData['channel'] ?? 'email';
                $setting->recipient_type = $settingData['recipient_type'];
                $setting->recipient_roles = $settingData['recipient_roles'] ?? null;
                $setting->recipient_emails = $settingData['recipient_emails'] ?? null;
                $setting->user_related_field = $settingData['user_related_field'] ?? null;
                $setting->include_supervisor = $settingData['include_supervisor'] ?? false;
                $setting->include_assigned = $settingData['include_assigned'] ?? false;
                $setting->include_credit_manager = $settingData['include_credit_manager'] ?? false;
                $setting->mail_enabled = $settingData['mail_enabled'] ?? true;
                $setting->push_enabled = $settingData['push_enabled'] ?? false;
                $setting->save();
            }
        });

        return redirect()->back()->with('success', 'Configurações atualizadas com sucesso.');
    }

    /**
     * LF-100152 — um tipo que serve o cliente não pode ficar sem ele.
     *
     * getRecipients() só usa o endereço que o processo entrega quando a
     * configuração é user_related/mixed com «form_email». Antes, mudar o tipo
     * de destinatário do rgpd_consent_request para «Por Funções» gravava sem
     * aviso e o pedido RGPD passava a sair só para staff — com sent_at
     * preenchido e o processo promovido, como se o cliente tivesse sido
     * contactado. Devolve a mensagem a mostrar ao admin, ou null se está tudo
     * bem. Tipos só de staff passam sempre.
     */
    /**
     * LF-100188 — o email de definir password leva um link pessoal: nunca há
     * cópias, venha o pedido de onde vier (a página nem mostra os campos).
     * Grava-se o que o envio faz — só o próprio utilizador.
     * Fixed-recipient types also never store a push switch (see below).
     */
    private static function withoutWhatTheSendIgnores(EmailNotificationType $type, array $data): array
    {
        // These types are sent directly, never through BaseNotification, so a
        // push switch saved here would never fire.
        if ($type->fixedPrimaryRecipient()) {
            $data['push_enabled'] = false;
        }

        // LF-1526: no relatório ao cliente o consultor é a opção
        // include_assigned; o campo do utilizador relacionado não é lido nem
        // mostrado, por isso não se grava.
        if ($type->key === 'client_report_sent') {
            $data['user_related_field'] = null;
            if (($data['recipient_type'] ?? null) === 'user_related') {
                $data['recipient_type'] = 'emails';
            }
        }

        if ($type->allowsCopies()) {
            return $data;
        }

        return array_merge($data, [
            'recipient_type' => 'user_related',
            'user_related_field' => 'form_email',
            'recipient_roles' => null,
            'recipient_emails' => [],
            'include_supervisor' => false,
            'include_assigned' => false,
            'include_credit_manager' => false,
        ]);
    }

    private function clientRecipientError(EmailNotificationType $type, array $data): ?string
    {
        if (!$type->isClientFacing()) {
            return null;
        }

        if (EmailNotificationSetting::reachesFormEmail($data['recipient_type'] ?? null, $data['user_related_field'] ?? null)) {
            return null;
        }

        return "«{$type->name}» é enviada ao cliente: o destinatário «Email do Formulário (dinâmico)» não pode ser retirado. "
            . 'Para juntar cópias internas use o tipo «Misto» mantendo esse campo.';
    }
}


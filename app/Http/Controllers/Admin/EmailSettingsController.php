<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmailSettingsController extends Controller
{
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
                    'setting' => $setting ? [
                        'id' => $setting->id,
                        'is_enabled' => $setting->is_enabled,
                        'recipient_type' => $setting->recipient_type,
                        'recipient_roles' => $setting->recipient_roles ?? [],
                        'recipient_emails' => $setting->recipient_emails ?? [],
                        'user_related_field' => $setting->user_related_field,
                        'include_supervisor' => $setting->include_supervisor,
                        'include_assigned' => $setting->include_assigned,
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
            'form_email' => 'Email do Formulário (dinâmico)', // Only shown for recruitment_candidate_confirmation in frontend
        ];

        return Inertia::render('Admin/EmailSettings', [
            'notificationTypes' => $notificationTypes,
            'roles' => $roles,
            'userRelatedFields' => $userRelatedFields,
            'categories' => EmailNotificationType::distinct()->pluck('category')->sort()->values(),
        ]);
    }

    /**
     * Update email notification setting
     */
    public function update(Request $request, $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'is_enabled' => 'required|boolean',
            'recipient_type' => 'required|in:roles,emails,user_related,mixed',
            'recipient_roles' => 'nullable|array',
            'recipient_roles.*' => 'string',
            'recipient_emails' => 'nullable|array',
            'recipient_emails.*' => 'email',
            'user_related_field' => 'nullable|string',
            'include_supervisor' => 'nullable|boolean',
            'include_assigned' => 'nullable|boolean',
        ]);

        $notificationType = EmailNotificationType::findOrFail($id);

        if ($error = $this->clientRecipientError($notificationType, $validated)) {
            throw ValidationException::withMessages(['user_related_field' => $error]);
        }

        $setting = $notificationType->setting;
        if (!$setting) {
            $setting = new EmailNotificationSetting();
            $setting->email_notification_type_id = $notificationType->id;
        }

        $setting->is_enabled = $validated['is_enabled'];
        $setting->recipient_type = $validated['recipient_type'];
        $setting->recipient_roles = $validated['recipient_roles'] ?? null;
        $setting->recipient_emails = $validated['recipient_emails'] ?? null;
        $setting->user_related_field = $validated['user_related_field'] ?? null;
        $setting->include_supervisor = $validated['include_supervisor'] ?? false;
        $setting->include_assigned = $validated['include_assigned'] ?? false;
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
            'settings.*.recipient_type' => 'required|in:roles,emails,user_related,mixed',
            'settings.*.recipient_roles' => 'nullable|array',
            'settings.*.recipient_emails' => 'nullable|array',
            'settings.*.user_related_field' => 'nullable|string',
            'settings.*.include_supervisor' => 'nullable|boolean',
            'settings.*.include_assigned' => 'nullable|boolean',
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
                $setting = $notificationType->setting;

                if (!$setting) {
                    $setting = new EmailNotificationSetting();
                    $setting->email_notification_type_id = $notificationType->id;
                }

                $setting->is_enabled = $settingData['is_enabled'];
                $setting->recipient_type = $settingData['recipient_type'];
                $setting->recipient_roles = $settingData['recipient_roles'] ?? null;
                $setting->recipient_emails = $settingData['recipient_emails'] ?? null;
                $setting->user_related_field = $settingData['user_related_field'] ?? null;
                $setting->include_supervisor = $settingData['include_supervisor'] ?? false;
                $setting->include_assigned = $settingData['include_assigned'] ?? false;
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


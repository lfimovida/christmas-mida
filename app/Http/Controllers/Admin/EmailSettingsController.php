<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
            'email' => 'required|string|email',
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

            // Create notification instance
            $notification = new $notificationClass([
                'test' => true,
                'message' => 'Este é um email de teste para verificar a configuração.',
                'notification_type' => $notificationType->name,
            ]);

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
                    'data' => [
                        'test' => true,
                        'message' => 'Este é um email de teste para verificar a configuração.',
                        'notification_type' => $notificationType->name,
                    ],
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

        return redirect()->back()->with('success', 'Configurações atualizadas com sucesso.');
    }
}


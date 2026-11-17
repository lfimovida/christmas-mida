<?php

namespace App\Notifications;

use App\Models\DynamicSettingChangeProposal;
use Illuminate\Notifications\Notification;

class DynamicSettingChangeNotification extends Notification
{
    public function __construct(private DynamicSettingChangeProposal $proposal) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $observation = $this->proposal->observation;

        return [
            'type' => 'dynamic_financial_setting',
            'title' => 'Alteração de variável financeira',
            'data' => [
                'proposal_id' => $this->proposal->id,
                'variable_key' => $observation?->variable_key,
                'current_value' => $this->proposal->current_value,
                'proposed_value' => $observation?->value,
                'reference_date' => $observation?->reference_date?->format('Y-m-d'),
                'provider' => $observation?->provider,
                'url' => route('admin.dynamic-settings.index', ['proposal' => $this->proposal->id]),
            ],
        ];
    }
}

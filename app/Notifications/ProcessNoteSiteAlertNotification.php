<?php

namespace App\Notifications;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;

/**
 * Alerta in-app ("Site") de uma nova nota do processo — aparece no sino do
 * destinatário. Só canal database (o email é tratado à parte), por isso não
 * duplica o email quando os dois canais estão marcados.
 */
class ProcessNoteSiteAlertNotification extends Notification
{
    public function __construct(
        public array $data = [],
        public ?Model $relatedModel = null,
    ) {
        if ($relatedModel) {
            $relatedModel->unsetRelations();
        }
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return [
            'type' => 'process_note_added',
            'title' => $ref
                ? "Nova nota no processo de financiamento {$ref}"
                : 'Nova nota num processo de financiamento',
            'data' => $this->data,
            'related_model_type' => $this->relatedModel ? get_class($this->relatedModel) : null,
            'related_model_id' => $this->relatedModel ? $this->relatedModel->id : null,
        ];
    }
}

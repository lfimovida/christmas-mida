<?php

namespace App\Notifications;

/**
 * A client wrote on WhatsApp (LF-152).
 *
 * The class name is the StudlyCase of the type key, which is how
 * EmailNotificationService resolves it — `whatsapp_client_replied` gives
 * `WhatsappClientReplied`, with a lowercase "app". Renaming it to the prettier
 * `WhatsAppClientRepliedNotification` breaks the lookup silently: the service
 * logs a missing class and nobody is notified.
 *
 * BaseNotification::via() returns ['mail', 'database'] for a User, so one class
 * covers both the email and the bell.
 */
class WhatsappClientRepliedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);

        return $ref
            ? "O cliente respondeu por WhatsApp no processo {$ref}"
            : 'O cliente respondeu por WhatsApp';
    }

    protected function getView(): string
    {
        return 'emails.notifications.whatsapp-client-replied';
    }

    protected function getTypeKey(): string
    {
        return 'whatsapp_client_replied';
    }
}

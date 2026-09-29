<?php

namespace App\Notifications;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;

class UserRoleChangedNotification extends BaseNotification
{
    public function __construct(array $data = [], ?Model $relatedModel = null)
    {
        // Call sites pass internal role names (e.g. "TeamDirector") — resolve
        // them to display names here so the email never shows internals. Done
        // before the parent constructor so the value survives queue
        // serialization.
        // Archiving a user routes through the same role change (-> "Inactive"), so this
        // email also reaches people who have just left. Flag it here, while the internal
        // name is still available: after the loop below new_role holds the display name
        // ("Inativo(a)") and the blade can no longer tell the two cases apart.
        $data['is_deactivation'] = ($data['new_role'] ?? null) === 'Inactive';

        foreach (['old_role', 'new_role'] as $key) {
            if (!empty($data[$key])) {
                $data[$key] = Role::where('name', $data[$key])->value('display_name') ?? $data[$key];
            }
        }

        parent::__construct($data, $relatedModel);
    }

    protected function getSubject(): string
    {
        return 'Função Atualizada' . (isset($this->data['user_name']) ? " — {$this->data['user_name']}" : '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.user-role-changed';
    }

    protected function getTypeKey(): string
    {
        return 'user_role_changed';
    }
}

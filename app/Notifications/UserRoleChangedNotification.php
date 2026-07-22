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

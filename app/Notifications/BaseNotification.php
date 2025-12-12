<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

abstract class BaseNotification extends Notification implements ShouldQueue
{
    use Queueable;

    protected $data;
    protected $relatedModel;

    /**
     * Create a new notification instance.
     */
    public function __construct(array $data = [], ?Model $relatedModel = null)
    {
        $this->data = $data;
        $this->relatedModel = $relatedModel;
    }

    /**
     * Get the notification's delivery channels.
     */
    public function via($notifiable): array
    {
        // Only send database notifications to User models
        // Email addresses (strings) only get email notifications
        if ($notifiable instanceof \App\Models\User) {
            return ['mail', 'database'];
        }
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->getSubject())
            ->view($this->getView(), [
                'data' => $this->data,
                'relatedModel' => $this->relatedModel,
                'notifiable' => $notifiable,
            ]);
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray($notifiable): array
    {
        return [
            'type' => $this->getTypeKey(),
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
}


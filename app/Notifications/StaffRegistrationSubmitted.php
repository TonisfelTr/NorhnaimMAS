<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

final class StaffRegistrationSubmitted extends Notification
{
    public function __construct(private int $applicationId) {}
    public function via(object $notifiable): array { return ['database','mail']; }
    public function toArray(object $notifiable): array
    {
        return ['category'=>'registration','title'=>'Новая заявка сотрудника',
            'message'=>'Поступила заявка на вступление в клинику.',
            'application_id'=>$this->applicationId,'url'=>route('registration.review.index',[],false),'icon'=>'bell'];
    }
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Новая заявка сотрудника — Норхнейм')
            ->line('Поступила заявка на вступление в вашу клинику. Войдите в систему для её рассмотрения.')
            ->action('Рассмотреть заявки',route('registration.review.index'));
    }
}

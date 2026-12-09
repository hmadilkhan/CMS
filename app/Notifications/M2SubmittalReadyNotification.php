<?php

namespace App\Notifications;

use App\Models\Project;
use App\Services\NotificationTemplateService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a Funding Manager that a project's system is activated, so its M2 can
 * be submitted. Sent once per Funding Manager when the System Activation Date
 * (Activation department) is first entered - see
 * ProjectDateChangeNotifier.
 */
class M2SubmittalReadyNotification extends Notification
{
    use Queueable;

    public function __construct(public Project $project)
    {
    }

    public function via(object $notifiable): array
    {
        return $notifiable->wantsEmail('m2_submittal_ready') ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = app(NotificationTemplateService::class)->render('m2_submittal_ready', [
            'recipient_name' => $notifiable->name,
            'finance_option' => $this->project->customer?->finances?->finance?->name ?? 'No finance option',
        ], ['project' => $this->project]);

        return (new MailMessage)
            ->subject($mail['subject'])
            ->markdown('emails.notification-template', ['body' => $mail['body']]);
    }
}

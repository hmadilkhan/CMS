<?php

namespace App\Notifications;

use App\Models\Project;
use App\Services\NotificationTemplateService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a Funding Manager that a project's inspection is approved, so its M1
 * can be submitted. Sent once per Funding Manager when the Inspection Approval
 * Date is first entered - see ProjectDateChangeNotifier.
 */
class M1SubmittalReadyNotification extends Notification
{
    use Queueable;

    public function __construct(public Project $project)
    {
    }

    public function via(object $notifiable): array
    {
        return $notifiable->wantsEmail('m1_submittal_ready') ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = app(NotificationTemplateService::class)->render('m1_submittal_ready', [
            'recipient_name' => $notifiable->name,
            'finance_option' => $this->project->customer?->finances?->finance?->name ?? 'No finance option',
        ], ['project' => $this->project]);

        return (new MailMessage)
            ->subject($mail['subject'])
            ->markdown('emails.notification-template', ['body' => $mail['body']]);
    }
}

<?php

namespace App\Notifications;

use App\Services\DailyFollowUpDigestService;
use App\Services\NotificationTemplateService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The 6 AM list of an employee's follow ups due today and overdue. Built by
 * DailyFollowUpDigestService, sent by `followups:daily-digest`. Email only;
 * the employee can switch it off on their profile.
 */
class DailyFollowUpsNotification extends Notification
{
    use Queueable;

    /** @param  array<string, string>  $data  the template's own placeholders */
    public function __construct(public array $data)
    {
    }

    public function via(object $notifiable): array
    {
        return $notifiable->wantsEmail(DailyFollowUpDigestService::TEMPLATE) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = app(NotificationTemplateService::class)->render(DailyFollowUpDigestService::TEMPLATE, $this->data);

        return (new MailMessage)
            ->subject($mail['subject'])
            ->markdown('emails.notification-template', ['body' => $mail['body']]);
    }
}

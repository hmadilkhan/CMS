<?php

namespace App\Notifications;

use App\Models\ProjectGuestLink;
use App\Services\NotificationTemplateService;
use App\Services\ProjectGuestLinkService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails a guest link to an outside address (an on-demand notifiable - there
 * is no CRM user behind it, so there is no profile switch to honour).
 *
 * The template carries no records on purpose: the recipient is outside the
 * company, so no record tag (customer phone, ...) can be put into it.
 */
class ProjectGuestLinkNotification extends Notification
{
    use Queueable;

    public function __construct(public ProjectGuestLink $link, public ?string $senderName = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $project = $this->link->project;

        // Own placeholders go into the body as given, so the typed values are
        // escaped here.
        $mail = app(NotificationTemplateService::class)->render('project_guest_link', [
            'guest_name' => e($this->link->guest_name ?: 'there'),
            'sender_name' => e($this->senderName ?: 'Solen Energy'),
            'project_name' => e((string) $project->project_name),
            'project_code' => e((string) $project->code),
            'guest_link_url' => app(ProjectGuestLinkService::class)->url($this->link),
            'expires_on' => $this->link->expires_at ? $this->link->expires_at->format('M j, Y') : 'no expiry date',
        ]);

        return (new MailMessage)
            ->subject($mail['subject'])
            ->markdown('emails.notification-template', ['body' => $mail['body']]);
    }
}

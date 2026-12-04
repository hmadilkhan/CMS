<?php

namespace App\Notifications;

use App\Jobs\Concerns\ThrottlesMail;
use App\Services\NotificationTemplateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class NoteMentionedNotification extends Notification implements ShouldQueue
{
    use Queueable, ThrottlesMail;

    public $project;
    public $note;
    public $mentionedBy;

    /**
     * Where "View Project" goes. NotesSection passes the mention's signed link,
     * which also lends the user their own department's Notes and Files on the
     * project for MENTION_EDIT_DAYS (config/mentions.php); without one it is the
     * plain project page.
     */
    public $projectUrl;

    /**
     * Create a new notification instance.
     */
    public function __construct($project, $note, $mentionedBy, ?string $projectUrl = null)
    {
        $this->project = $project;
        $this->note = $note;
        $this->mentionedBy = $mentionedBy;
        $this->projectUrl = $projectUrl;
    }

    /** The "View Project" link: the mention's signed link, else the project page. */
    public function projectUrl(): string
    {
        return $this->projectUrl ?? url('/projects/' . $this->project->id);
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // The bell entry always goes; the email only to users who opted in.
        if ($notifiable->wantsEmail('note_mentioned')) {
            return ['database', 'mail'];
        }

        return ['database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $mail = app(NotificationTemplateService::class)->render('note_mentioned', [
            'recipient_name' => $notifiable->name,
            'mentioned_by' => $this->mentionedBy->name,
            'project_name' => $this->project->project_name,
            'note' => $this->note,
            'project_url' => $this->projectUrl(),
        ], ['project' => $this->project]);

        return (new MailMessage)
            ->subject($mail['subject'])
            ->markdown('emails.notification-template', ['body' => $mail['body']]);
    }

    /**
     * Get the array representation of the notification (for database).
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $data = [
            'project_id' => $this->project->id,
            'project_name' => $this->project->project_name,
            'note' => $this->note,
            'mentioned_by' => $this->mentionedBy->name,
            'message' => $this->mentionedBy->name . ' mentioned you in a note on project: ' . $this->project->project_name,
            'url' => $this->projectUrl(),
        ];
        // Log::info('NoteMentionedNotification toArray', $data);
        return $data;
    }
}

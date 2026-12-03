<?php

namespace App\Jobs;

use App\Jobs\Concerns\ThrottlesMail;
use App\Models\Project;
use App\Models\User;
use App\Notifications\NtpSubmittalReadyNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendNtpSubmittalReadyEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ThrottlesMail;

    public array $backoff = [60, 300, 900];

    public function __construct(
        public User $user,
        public Project $project
    ) {
    }

    public function handle(): void
    {
        if (empty($this->user->email)) {
            return;
        }

        $this->user->notify(new NtpSubmittalReadyNotification($this->project));
    }
}

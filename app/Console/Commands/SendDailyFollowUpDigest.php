<?php

namespace App\Console\Commands;

use App\Notifications\DailyFollowUpsNotification;
use App\Services\DailyFollowUpDigestService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Emails every employee the follow ups due by the day: that day's and the
 * older ones still open, never later ones. No open follow up, no email.
 * Scheduled at 6 AM America/Los_Angeles (app/Console/Kernel.php).
 */
class SendDailyFollowUpDigest extends Command
{
    protected $signature = 'followups:daily-digest
        {--dry-run : List who would get the email, send nothing}
        {--date= : The day to send for, YYYY-MM-DD (default: today, Pacific time)}';

    protected $description = 'Email each employee their follow ups due today and overdue';

    public function handle(DailyFollowUpDigestService $service): int
    {
        $date = $service->today();

        if ($this->option('date')) {
            try {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $this->option('date'), DailyFollowUpDigestService::TIMEZONE);
            } catch (\Throwable) {
                $date = false;
            }

            if (! $date || $date->format('Y-m-d') !== $this->option('date')) {
                $this->error('--date must be YYYY-MM-DD.');

                return self::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $digests = $service->digests($date);

        $this->info(($dryRun ? '[dry run] ' : '').'Follow ups due by '.$date->format('D, M j, Y').': '.$digests->count().' employee(s) with open follow ups.');

        $rows = [];
        $sent = $skipped = $failed = 0;

        foreach ($digests as $digest) {
            $reason = $service->skipReason($digest);
            $result = $reason ? 'skip: '.$reason : ($dryRun ? 'would send' : 'sent');

            if ($reason) {
                $skipped++;
            } elseif (! $dryRun) {
                try {
                    $digest['user']->notify(new DailyFollowUpsNotification($service->templateData($digest, $date)));
                    $sent++;
                } catch (\Throwable $e) {
                    // One bad address must not stop everyone else's email.
                    $failed++;
                    $result = 'failed';
                    Log::warning('Daily follow ups email failed.', [
                        'employee_id' => $digest['employee']->id,
                        'user_id' => $digest['user']->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            } else {
                $sent++;
            }

            $rows[] = [
                $digest['employee']->name,
                $digest['user']?->email ?? '-',
                $digest['due_today']->count(),
                $digest['overdue']->count(),
                $result,
            ];
        }

        if ($rows) {
            $this->table(['Employee', 'Email', 'Due today', 'Overdue', 'Result'], $rows);
        }

        $this->info(($dryRun ? 'Would send' : 'Sent').": {$sent}, skipped: {$skipped}".($failed ? ", failed: {$failed}" : '').'.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

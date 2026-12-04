<?php

namespace App\Console\Commands;

use App\Models\NotesMention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ends or extends the Notes/Files access that @mention links lend
 * (MentionLaneEditService). The link carries no expiry of its own, so this
 * changes links already emailed as well.
 *
 *   mentions:expiry end                       every open access ends now
 *   mentions:expiry extend --days=7           every open access gets 7 more days
 *   mentions:expiry extend --days=7 --include-expired
 *                                             expired ones reopen for 7 days from now
 *   --user=<id> / --project=<id>              only that user's / project's mentions
 *
 * Mentions made before the feature (no edit_expires_at) are never touched:
 * their emails carry the plain project link. New mentions follow
 * MENTION_EDIT_DAYS, not this command.
 */
class MentionEditExpiry extends Command
{
    protected $signature = 'mentions:expiry
        {action : end or extend}
        {--days= : Days to add (extend)}
        {--user= : Only mentions of this user id}
        {--project= : Only mentions on this project id}
        {--include-expired : extend: also reopen mentions that already expired, for --days from now}
        {--dry-run : Report what would change without writing}';

    protected $description = 'End or extend the Notes/Files edit access given by @mention links';

    public function handle(): int
    {
        $action = $this->argument('action');

        if (! in_array($action, ['end', 'extend'], true)) {
            $this->error('Action must be "end" or "extend".');

            return self::FAILURE;
        }

        $days = (int) $this->option('days');

        if ($action === 'extend' && $days < 1) {
            $this->error('extend needs --days=<number of days, 1 or more>.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $now = now();

        $open = $this->scoped()->where('edit_expires_at', '>', $now);
        $expired = $this->scoped()->where('edit_expires_at', '<=', $now);

        if ($action === 'end') {
            $count = $dryRun ? $open->count() : $open->update(['edit_expires_at' => $now]);
            $this->info(($dryRun ? 'Would end ' : 'Ended ') . "{$count} open mention access(es).");

            return self::SUCCESS;
        }

        $extended = $dryRun
            ? $open->count()
            : $open->update(['edit_expires_at' => DB::raw('DATE_ADD(edit_expires_at, INTERVAL ' . $days . ' DAY)')]);
        $this->info(($dryRun ? 'Would extend ' : 'Extended ') . "{$extended} open mention access(es) by {$days} day(s).");

        if ($this->option('include-expired')) {
            $reopened = $dryRun ? $expired->count() : $expired->update(['edit_expires_at' => $now->copy()->addDays($days)]);
            $this->info(($dryRun ? 'Would reopen ' : 'Reopened ') . "{$reopened} expired mention access(es) until " . $now->copy()->addDays($days)->format('M j, Y g:i A') . '.');
        }

        return self::SUCCESS;
    }

    private function scoped()
    {
        return NotesMention::query()
            ->whereNotNull('edit_expires_at')
            ->when($this->option('user'), fn ($q, $user) => $q->where('user_id', (int) $user))
            ->when($this->option('project'), fn ($q, $project) => $q->where('project_id', (int) $project));
    }
}

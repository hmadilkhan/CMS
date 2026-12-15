<?php

namespace App\Console\Commands;

use App\Models\FinanceOption;
use App\Services\FinanceMilestoneCatchUp;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Raises the finance milestones existing projects never got - after a row is
 * added, switched back on, or moved to another trigger in Operations ->
 * Finance Options (the editor says when a save left projects without one).
 *
 * Lists by default; writes only with --run. A project is raised only when its
 * money checks out (FinanceMilestoneCatchUp::plan); the rest are listed with
 * the reason, for a person to settle by hand. A project with a row whose email
 * would go to accounting at once needs --allow-emails as well.
 *
 * What it created is written to storage/app/exports, so it can be undone by id.
 * Safe to run twice: a row raised once is never raised again.
 */
class CatchUpFinanceMilestones extends Command
{
    protected $signature = 'finance-milestones:catch-up
        {--option=* : Finance option id or exact name (all with milestones on when left out)}
        {--except-option=* : Finance option id or exact name to leave out}
        {--project=* : Only these project codes}
        {--since= : Count an email-now row only if its date was entered after this (default: when the row last changed)}
        {--run : Create the transactions (without it nothing is written)}
        {--allow-emails : Also raise projects where accounting would be emailed at once}';

    protected $description = 'Raise the finance milestones existing projects never got (lists only, unless --run).';

    public function handle(FinanceMilestoneCatchUp $catchUp): int
    {
        $run = (bool) $this->option('run');
        $allowEmails = (bool) $this->option('allow-emails');
        $since = $this->option('since') ? Carbon::parse($this->option('since')) : null;

        try {
            $options = $this->optionIds((array) $this->option('option'));
            $except = $this->optionIds((array) $this->option('except-option'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $safe = [];
        $review = [];
        $waitingEmail = [];

        foreach ($catchUp->projects($options, $except, (array) $this->option('project'))->cursor() as $project) {
            $plan = $catchUp->plan($project, $since);

            if ($plan['rows'] === []) {
                continue;
            }

            if ($plan['reasons'] !== []) {
                $review[] = $plan;
            } elseif ($plan['emails_now'] > 0 && ! $allowEmails) {
                $waitingEmail[] = $plan;
            } else {
                $safe[] = $plan;
            }
        }

        $this->section($run ? 'Raising' : 'Would raise', $safe);
        $this->section('Would email accounting at once - not raised without --allow-emails', $waitingEmail);

        if ($review) {
            $this->newLine();
            $this->warn('For a person to check - not raised:');
            foreach ($review as $plan) {
                $this->line("  {$plan['project']->code} {$plan['project']->project_name}");
                foreach (array_unique($plan['reasons']) as $reason) {
                    $this->line("      - {$reason}");
                }
            }
        }

        $this->newLine();
        $this->info(sprintf('%d project(s) safe, %d waiting on --allow-emails, %d to check.', count($safe), count($waitingEmail), count($review)));

        if (! $run) {
            $this->line('Nothing written. Add --run to create them.');

            return self::SUCCESS;
        }

        $created = [];
        $failed = [];
        foreach ($safe as $plan) {
            try {
                foreach ($catchUp->run($plan, $allowEmails) as $row) {
                    $created[] = ['code' => $plan['project']->code] + $row;
                }
            } catch (\Throwable $e) {
                $failed[] = "{$plan['project']->code}: {$e->getMessage()}";
            }
        }

        $log = storage_path('app/exports/finance-milestone-catch-up-'.now()->format('Y-m-d_His').'.json');
        @mkdir(dirname($log), 0775, true);
        file_put_contents($log, json_encode(['ran_at' => now()->toDateTimeString(), 'created' => $created, 'failed' => $failed], JSON_PRETTY_PRINT));

        $this->info(sprintf('Created %d transaction(s), %d emailed. Log: %s', count($created), count(array_filter(array_column($created, 'emailed'))), $log));
        foreach ($failed as $line) {
            $this->error("  Not raised: {$line}");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array<int, array<string, mixed>>  $plans */
    private function section(string $title, array $plans): void
    {
        if ($plans === []) {
            return;
        }

        $this->newLine();
        $this->line("<options=bold>{$title}:</>");
        $rows = [];
        foreach ($plans as $plan) {
            foreach ($plan['rows'] as $row) {
                $rows[] = [$plan['project']->code, mb_strimwidth((string) $plan['project']->project_name, 0, 30), $row['label'], number_format($row['amount'], 2), $row['email']];
            }
        }
        $this->table(['Code', 'Project', 'Milestone', 'Amount', 'Email'], $rows);
    }

    /** @return array<int, int> */
    private function optionIds(array $values): array
    {
        return array_map(function ($value) {
            $option = is_numeric($value) ? FinanceOption::withTrashed()->find((int) $value) : FinanceOption::withTrashed()->where('name', $value)->first();

            if (! $option) {
                throw new \InvalidArgumentException("No finance option \"{$value}\".");
            }

            return $option->id;
        }, $values);
    }
}

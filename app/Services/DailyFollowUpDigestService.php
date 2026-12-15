<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\ProjectFollowUp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The 6 AM "Daily Follow Ups" email: every employee's open follow ups due by
 * the day (that day's and the older ones still open - never a later date).
 * An employee with none gets no email. Sent by `followups:daily-digest`.
 */
class DailyFollowUpDigestService
{
    public const TEMPLATE = 'daily_follow_ups';

    /** The company works on Pacific time; "today" is today there (PST or PDT). */
    public const TIMEZONE = 'America/Los_Angeles';

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * One digest per employee with an open follow up due on or before $date.
     *
     * @return Collection<int, array{employee: Employee, user: ?User, due_today: Collection, overdue: Collection}>
     */
    public function digests(CarbonImmutable $date): Collection
    {
        $day = $date->toDateString();

        return ProjectFollowUp::query()
            ->with(['project:id,code,project_name', 'department:id,name', 'subDepartment:id,name', 'zone:id,name', 'employee.user'])
            ->where('status', '!=', 'Resolved')
            ->whereDate('follow_up_date', '<=', $day)
            // A deleted project's follow ups are not shown on the dashboard either.
            ->whereHas('project')
            ->whereHas('employee')
            ->orderBy('follow_up_date')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(function (Collection $followUps) use ($day) {
                $employee = $followUps->first()->employee;

                return [
                    'employee' => $employee,
                    'user' => $employee->user,
                    'due_today' => $followUps->filter(fn ($f) => $f->follow_up_date->toDateString() === $day)->values(),
                    'overdue' => $followUps->filter(fn ($f) => $f->follow_up_date->toDateString() < $day)->values(),
                ];
            })
            ->sortBy(fn ($digest) => $digest['employee']->name)
            ->values();
    }

    /** Why a digest will not be emailed, or null when it will. */
    public function skipReason(array $digest): ?string
    {
        $user = $digest['user'];

        if (! $user) {
            return 'no CRM user';
        }

        if (empty($user->email)) {
            return 'no email address';
        }

        if (! $user->wantsEmail(self::TEMPLATE)) {
            return 'switched off in profile';
        }

        return null;
    }

    /**
     * The values the template's own placeholders take for one digest.
     *
     * @return array<string, string>
     */
    public function templateData(array $digest, CarbonImmutable $date): array
    {
        $dueToday = $digest['due_today'];
        $overdue = $digest['overdue'];

        return [
            'recipient_name' => (string) ($digest['user']?->name ?? $digest['employee']->name),
            'digest_date' => $date->format('l, M j'),
            'due_today_count' => (string) $dueToday->count(),
            'overdue_count' => (string) $overdue->count(),
            'total_count' => (string) ($dueToday->count() + $overdue->count()),
            'follow_ups' => $this->sectionHtml('Due today', $dueToday, $date)
                .$this->sectionHtml('Overdue', $overdue, $date),
            'dashboard_url' => route('dashboard'),
            'settings_url' => route('profile.edit'),
        ];
    }

    /**
     * One section as an HTML table. Everything typed by users is escaped, and
     * it is one line with no blank lines: the mail layout is Markdown, which
     * would otherwise turn an indented line into a code block.
     */
    private function sectionHtml(string $title, Collection $followUps, CarbonImmutable $date): string
    {
        if ($followUps->isEmpty()) {
            return '';
        }

        $cell = 'style="padding:6px 8px;border-bottom:1px solid #e8e5ef;vertical-align:top;text-align:left;"';
        $head = 'style="padding:6px 8px;border-bottom:2px solid #e8e5ef;text-align:left;"';

        $rows = $followUps->map(function (ProjectFollowUp $followUp) use ($cell, $date) {
            $project = $followUp->project;
            $label = trim(($project->code ? '#'.$project->code.' · ' : '').$project->project_name);
            $link = route('projects.show', $project->id);
            $notes = nl2br(e(trim((string) $followUp->notes)), false);
            $notes = str_replace(["\r\n", "\n", "\r"], '', $notes);

            return '<tr>'
                .'<td '.$cell.'><a href="'.e($link).'">'.e($label).'</a></td>'
                .'<td '.$cell.'>'.e($this->laneLabel($followUp)).'</td>'
                .'<td '.$cell.'>'.$notes.'</td>'
                .'<td '.$cell.'>'.e($this->dueLabel($followUp, $date)).'</td>'
                .'</tr>';
        })->implode('');

        return '<p><strong>'.e($title).' ('.$followUps->count().')</strong></p>'
            .'<table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:16px;">'
            .'<tr><th '.$head.'>Project</th><th '.$head.'>Lane</th><th '.$head.'>What to do</th><th '.$head.'>Due</th></tr>'
            .$rows
            .'</table>';
    }

    public function laneLabel(ProjectFollowUp $followUp): string
    {
        if ($followUp->zone_id) {
            return 'Zone'.($followUp->zone ? ': '.$followUp->zone->name : '');
        }

        return collect([$followUp->department?->name, $followUp->subDepartment?->name])
            ->filter()
            ->implode(' › ');
    }

    public function dueLabel(ProjectFollowUp $followUp, CarbonImmutable $date): string
    {
        $due = CarbonImmutable::parse($followUp->follow_up_date->toDateString(), self::TIMEZONE);
        $days = (int) $due->diffInDays($date);

        if ($days === 0) {
            return 'Today';
        }

        return $due->format('M j').' ('.$days.' '.($days === 1 ? 'day' : 'days').' ago)';
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Plan;

use App\Enums\TimeEntryType;
use App\Exceptions\Api\OverlappingTimeEntryApiException;
use App\Jobs\RecalculateSpentTimeForProject;
use App\Jobs\RecalculateSpentTimeForTask;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanCalendar;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\BillingContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PlanService
{
    /**
     * "Track this": creates a time entry from a plan item and links the two.
     * The plan item itself is not changed, and it never counts as tracked time on its own.
     *
     * @throws OverlappingTimeEntryApiException
     */
    public function track(PlanItem $item, Organization $organization, Member $member, Carbon $start, Carbon $end, ?string $description = null): TimeEntry
    {
        if ($organization->prevent_overlapping_time_entries) {
            $overlaps = TimeEntry::query()
                ->where('organization_id', '=', $organization->getKey())
                ->where('member_id', '=', $member->getKey())
                ->where('start', '<', $end)
                ->where(function (Builder $builder) use ($start): void {
                    $builder->whereNull('end')->orWhere('end', '>', $start);
                })
                ->exists();
            if ($overlaps) {
                throw new OverlappingTimeEntryApiException;
            }
        }

        /** @var Project|null $project */
        $project = $item->project_id !== null
            ? Project::query()->whereBelongsTo($organization, 'organization')->find($item->project_id)
            : null;
        /** @var Task|null $task */
        $task = $project !== null && $item->task_id !== null
            ? Task::query()->whereBelongsTo($project, 'project')->find($item->task_id)
            : null;

        $timeEntry = DB::transaction(function () use ($item, $organization, $member, $start, $end, $description, $project, $task): TimeEntry {
            $timeEntry = new TimeEntry;
            $timeEntry->type = TimeEntryType::Work;
            $timeEntry->description = mb_substr($description ?? $item->title, 0, 5000);
            $timeEntry->start = $start;
            $timeEntry->end = $end;
            $timeEntry->billable = $item->billable && app(BillingContract::class)->canUseBillableRates($organization);
            $timeEntry->tags = $item->tags ?? [];
            $timeEntry->project()->associate($project);
            $timeEntry->task()->associate($task);
            $timeEntry->client()->associate($project?->client);
            $timeEntry->member()->associate($member);
            $timeEntry->user_id = $member->user_id;
            $timeEntry->organization()->associate($organization);
            $timeEntry->setComputedAttributeValue('billable_rate');
            $timeEntry->save();

            $this->link($item, $timeEntry);

            return $timeEntry;
        });

        if ($project !== null) {
            RecalculateSpentTimeForProject::dispatch($project);
        }
        if ($task !== null) {
            RecalculateSpentTimeForTask::dispatch($task);
        }

        return $timeEntry;
    }

    /**
     * Links a time entry to a plan item. A time entry has at most one plan item, so an older link is replaced.
     */
    public function link(PlanItem $item, TimeEntry $timeEntry): void
    {
        DB::table('plan_item_time_entry')->upsert([
            [
                'time_entry_id' => $timeEntry->getKey(),
                'plan_item_id' => $item->getKey(),
                'created_at' => Carbon::now(),
            ],
        ], ['time_entry_id'], ['plan_item_id', 'created_at']);
    }

    public function unlink(PlanItem $item, TimeEntry $timeEntry): bool
    {
        return DB::table('plan_item_time_entry')
            ->where('time_entry_id', '=', $timeEntry->getKey())
            ->where('plan_item_id', '=', $item->getKey())
            ->delete() > 0;
    }

    /**
     * Local plan items always belong to a calendar. The first local calendar of the user is the default one,
     * it is created when the user adds their first plan item.
     */
    public function defaultCalendar(User $user, Organization $organization): PlanCalendar
    {
        /** @var PlanCalendar|null $calendar */
        $calendar = PlanCalendar::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereBelongsTo($user, 'user')
            ->where('source', '=', PlanCalendar::SOURCE_LOCAL)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
        if ($calendar !== null) {
            return $calendar;
        }

        $calendar = new PlanCalendar;
        $calendar->name = 'My plan';
        $calendar->color = '#3b82f6';
        $calendar->source = PlanCalendar::SOURCE_LOCAL;
        $calendar->user()->associate($user);
        $calendar->organization()->associate($organization);
        $calendar->save();

        return $calendar;
    }

    /**
     * The default tracking category of a calendar applies to all of its items whose category was not set by hand.
     */
    public function applyCalendarDefaults(PlanCalendar $calendar): void
    {
        PlanItem::query()
            ->where('calendar_id', '=', $calendar->getKey())
            ->where('category_is_custom', '=', false)
            ->update([
                'project_id' => $calendar->project_id,
                'task_id' => $calendar->task_id,
                'tags' => $calendar->tags === null ? null : json_encode($calendar->tags),
                'billable' => $calendar->billable,
            ]);
    }
}

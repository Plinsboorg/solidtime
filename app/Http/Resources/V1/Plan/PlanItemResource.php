<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Plan;

use App\Http\Resources\V1\BaseResource;
use App\Models\PlanItem;
use Illuminate\Http\Request;

/**
 * @property PlanItem $resource
 */
class PlanItemResource extends BaseResource
{
    /**
     * @return array<string, string|bool|int|null|array<string>|array<int>>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of plan item */
            'id' => $this->resource->id,
            /** Title */
            'title' => $this->resource->title,
            /** Description */
            'description' => $this->resource->description,
            /** Location (free text) */
            'location' => $this->resource->location,
            /** Link that belongs to the item */
            'url' => $this->resource->url,
            /** Link of the online meeting (Zoom, Google Meet, Teams, Zoho Meeting, ...) found in the url, location or description */
            'meeting_url' => $this->resource->meetingUrl(),
            /** Start (ISO 8601 format, UTC timezone, example: 2024-02-26T17:17:17Z). All-day items start at midnight UTC of their first day */
            'start' => $this->formatDateTime($this->resource->start),
            /** End (ISO 8601 format, UTC timezone, example: 2024-02-26T17:17:17Z). All-day items end at midnight UTC after their last day */
            'end' => $this->formatDateTime($this->resource->end),
            /** Whether the item is an all-day item (start and end are dates, not points in time) */
            'all_day' => $this->resource->all_day,
            /** Kind of the item (`event` or `reminder`) */
            'kind' => $this->resource->kind,
            /** Minutes before the start at which the owner is reminded */
            'reminders' => $this->resource->reminders ?? [],
            /** ID of the plan calendar */
            'calendar_id' => $this->resource->calendar_id,
            /** Whether the item is imported from an external calendar. Imported items are read-only except for their tracking category and reminders */
            'is_external' => $this->resource->isExternal(),
            /** ID of project (tracking category) */
            'project_id' => $this->resource->project_id,
            /** ID of task (tracking category) */
            'task_id' => $this->resource->task_id,
            /** List of tag IDs (tracking category) */
            'tags' => $this->resource->tags ?? [],
            /** Whether time tracked for this item is billable (tracking category) */
            'billable' => $this->resource->billable,
            /** ID that the occurrences of a recurring item share (null for single items) */
            'series_id' => $this->resource->series_id,
            /** Recurrence rule of the series (RFC 5545 RRULE) */
            'rrule' => $this->resource->series_id !== null ? $this->resource->rrule : null,
            /** @var array<string> $time_entry_ids IDs of the time entries that are linked to this plan item (what was actually tracked for it) */
            'time_entry_ids' => $this->resource->relationLoaded('timeEntries')
                ? $this->resource->timeEntries->pluck('id')->values()->all()
                : [],
            /** ID of organization */
            'organization_id' => $this->resource->organization_id,
            /** ID of the user that owns the item */
            'user_id' => $this->resource->user_id,
            /** @var string|null $created_at When the item was created */
            'created_at' => $this->formatDateTime($this->resource->created_at),
            /** @var string|null $updated_at When the item was last updated */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}

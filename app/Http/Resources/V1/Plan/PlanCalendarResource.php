<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Plan;

use App\Http\Resources\V1\BaseResource;
use App\Models\PlanCalendar;
use Illuminate\Http\Request;

/**
 * @property PlanCalendar $resource
 */
class PlanCalendarResource extends BaseResource
{
    /**
     * @return array<string, string|bool|int|null|array<string>>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of plan calendar */
            'id' => $this->resource->id,
            /** Name */
            'name' => $this->resource->name,
            /** Color (hex code) */
            'color' => $this->resource->color,
            /** Source of the calendar: `local` (edited in solidtime) or `ics` (read-only import of an iCal feed) */
            'source' => $this->resource->source,
            /** Whether the calendar is read-only */
            'is_read_only' => $this->resource->isReadOnly(),
            /** Whether an iCal feed address is stored. The address itself is a secret and is never returned */
            'has_ics_url' => $this->resource->ics_url !== null,
            /** @var string|null $ics_host Host name of the iCal feed, to recognize the calendar */
            'ics_host' => $this->resource->ics_url !== null ? (parse_url($this->resource->ics_url, PHP_URL_HOST) ?: null) : null,
            /** Whether the items of the calendar are shown */
            'is_visible' => $this->resource->is_visible,
            /** Default project for items of the calendar */
            'project_id' => $this->resource->project_id,
            /** Default task for items of the calendar */
            'task_id' => $this->resource->task_id,
            /** Default tags for items of the calendar */
            'tags' => $this->resource->tags ?? [],
            /** Default billable flag for items of the calendar */
            'billable' => $this->resource->billable,
            /** @var string|null $last_synced_at When the feed was last fetched */
            'last_synced_at' => $this->formatDateTime($this->resource->last_synced_at),
            /** Result of the last fetch (`ok` or `error`) */
            'last_sync_status' => $this->resource->last_sync_status,
            /** Error message of the last fetch */
            'last_sync_error' => $this->resource->last_sync_error,
            /** @var string|null $created_at When the calendar was created */
            'created_at' => $this->formatDateTime($this->resource->created_at),
            /** @var string|null $updated_at When the calendar was last updated */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}

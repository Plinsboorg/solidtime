<?php

declare(strict_types=1);

namespace App\Service\Plan;

use App\Models\PlanCalendar;
use App\Models\PlanItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only import of an iCal feed into the plan items of a calendar.
 *
 * The import can be repeated any number of times: an occurrence is identified by its UID and RECURRENCE-ID.
 * Only the fields that come from the feed are overwritten. The tracking category and the reminders that the owner set
 * in solidtime are kept, also when an occurrence disappears from the feed and comes back later.
 */
class PlanCalendarSyncService
{
    public function __construct(
        private readonly IcsFeedFetcher $fetcher,
        private readonly IcsParser $parser,
    ) {}

    /**
     * @return array{created: int, updated: int, deleted: int, not_modified: bool}
     *
     * @throws IcsFetchException
     */
    public function sync(PlanCalendar $calendar, bool $force = false): array
    {
        if ($calendar->source !== PlanCalendar::SOURCE_ICS || $calendar->ics_url === null) {
            throw new IcsFetchException('The calendar has no iCal address.');
        }

        try {
            $result = $this->run($calendar, $force);
            $calendar->last_sync_status = 'ok';
            $calendar->last_sync_error = null;
        } catch (IcsFetchException $exception) {
            $calendar->last_sync_status = 'error';
            $calendar->last_sync_error = $exception->getMessage();
            $calendar->last_synced_at = Carbon::now();
            $calendar->save();
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Plan calendar sync failed unexpectedly', [
                'calendar' => $calendar->getKey(),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            $calendar->last_sync_status = 'error';
            $calendar->last_sync_error = 'Unexpected error while reading the calendar.';
            $calendar->last_synced_at = Carbon::now();
            $calendar->save();
            throw new IcsFetchException('Unexpected error while reading the calendar.');
        }
        $calendar->last_synced_at = Carbon::now();
        $calendar->save();

        return $result;
    }

    /**
     * @return array{created: int, updated: int, deleted: int, not_modified: bool}
     *
     * @throws IcsFetchException
     */
    private function run(PlanCalendar $calendar, bool $force): array
    {
        // The window of stored occurrences moves with the calendar, so the first sync of a day always reads the whole feed
        if ($calendar->last_synced_at === null || ! $calendar->last_synced_at->isSameDay(Carbon::now())) {
            $force = true;
        }
        $feed = $this->fetcher->fetch(
            (string) $calendar->ics_url,
            $force ? null : $calendar->sync_etag,
            $force ? null : $calendar->sync_last_modified,
        );
        if ($feed['not_modified'] || $feed['body'] === null) {
            return ['created' => 0, 'updated' => 0, 'deleted' => 0, 'not_modified' => true];
        }

        $windowStart = Carbon::now()->utc()->startOfDay()->subDays((int) config('plan.ics.window_past_days'));
        $windowEnd = Carbon::now()->utc()->startOfDay()->addDays((int) config('plan.ics.window_future_days'));
        $occurrences = $this->parser->parse($feed['body'], $windowStart, $windowEnd);

        $created = 0;
        $updated = 0;
        $deleted = 0;

        DB::transaction(function () use ($calendar, $occurrences, $windowStart, $windowEnd, &$created, &$updated, &$deleted): void {
            /** @var array<string, PlanItem> $existing */
            $existing = [];
            PlanItem::withTrashed()
                ->where('calendar_id', '=', $calendar->getKey())
                ->whereNotNull('external_uid')
                ->get()
                ->each(function (PlanItem $item) use (&$existing): void {
                    $existing[$item->external_uid.'|'.$item->external_recurrence_id] = $item;
                });

            $seen = [];
            foreach ($occurrences as $occurrence) {
                $key = $occurrence['uid'].'|'.$occurrence['recurrence_id'];
                $seen[$key] = true;
                $item = $existing[$key] ?? null;

                if ($item === null) {
                    $item = new PlanItem;
                    $item->disableAuditing();
                    $item->user_id = $calendar->user_id;
                    $item->organization_id = $calendar->organization_id;
                    $item->calendar_id = $calendar->getKey();
                    $item->external_uid = $occurrence['uid'];
                    $item->external_recurrence_id = $occurrence['recurrence_id'];
                    $item->kind = PlanItem::KIND_EVENT;
                    // New items start with the default tracking category of their calendar
                    $item->project_id = $calendar->project_id;
                    $item->task_id = $calendar->task_id;
                    $item->tags = $calendar->tags;
                    $item->billable = $calendar->billable;
                    $this->applyOccurrence($item, $occurrence);
                    $item->save();
                    $created++;

                    continue;
                }

                $item->disableAuditing();
                $changed = false;
                if ($item->trashed()) {
                    $item->deleted_at = null;
                    $changed = true;
                }
                if ($item->external_hash !== $occurrence['hash']) {
                    $this->applyOccurrence($item, $occurrence);
                    $changed = true;
                }
                if ($changed) {
                    $item->save();
                    $updated++;
                }
            }

            // Occurrences inside the window that are no longer in the feed were deleted (or cancelled) in the external calendar.
            // Items outside the window are history and are kept.
            foreach ($existing as $key => $item) {
                if (isset($seen[$key]) || $item->trashed()) {
                    continue;
                }
                if ($item->end->lessThanOrEqualTo($windowStart) || $item->start->greaterThanOrEqualTo($windowEnd)) {
                    continue;
                }
                $item->disableAuditing();
                $item->delete();
                $deleted++;
            }
        });

        $calendar->sync_etag = $feed['etag'];
        $calendar->sync_last_modified = $feed['last_modified'];

        return ['created' => $created, 'updated' => $updated, 'deleted' => $deleted, 'not_modified' => false];
    }

    /**
     * @param  array{uid: string, recurrence_id: string, title: string, description: string|null, location: string|null, url: string|null, start: CarbonImmutable, end: CarbonImmutable, all_day: bool, hash: string}  $occurrence
     */
    private function applyOccurrence(PlanItem $item, array $occurrence): void
    {
        $item->title = $occurrence['title'];
        $item->description = $occurrence['description'];
        $item->location = $occurrence['location'];
        $item->url = $occurrence['url'];
        $item->start = Carbon::instance($occurrence['start']);
        $item->end = Carbon::instance($occurrence['end']);
        $item->all_day = $occurrence['all_day'];
        $item->external_hash = $occurrence['hash'];
    }
}

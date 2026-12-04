<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\PlanCalendarIsReadOnlyApiException;
use App\Exceptions\Api\PlanCalendarSyncFailedApiException;
use App\Http\Requests\V1\Plan\PlanCalendarStoreRequest;
use App\Http\Requests\V1\Plan\PlanCalendarUpdateRequest;
use App\Http\Resources\V1\Plan\PlanCalendarCollection;
use App\Http\Resources\V1\Plan\PlanCalendarResource;
use App\Models\Organization;
use App\Models\PlanCalendar;
use App\Service\Plan\IcsFeedFetcher;
use App\Service\Plan\IcsFetchException;
use App\Service\Plan\PlanCalendarSyncService;
use App\Service\Plan\PlanService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

/**
 * Plan calendars are private: every endpoint only ever sees the calendars of the authenticated user.
 * There is no permission that lets another member (not even an owner or admin) access them.
 */
class PlanCalendarController extends Controller
{
    /**
     * @throws AuthorizationException
     */
    private function authorizePlan(Organization $organization, ?PlanCalendar $calendar = null): void
    {
        // The Plan column sits next to the own time entries, so it needs the same basic permission
        $this->checkPermission($organization, 'time-entries:view:own');
        if ($calendar !== null
            && ($calendar->organization_id !== $organization->getKey() || $calendar->user_id !== $this->user()->getKey())) {
            throw new AuthorizationException('Plan calendar does not belong to user');
        }
    }

    /**
     * Get your plan calendars
     *
     * Plan calendars group the items of the Plan column. A calendar is either `local` (items are created and edited in solidtime)
     * or `ics` (a read-only import of the iCal feed of an external calendar, for example Zoho Calendar or Google Calendar).
     * Calendars are private: you only ever get your own.
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanCalendars
     */
    public function index(Organization $organization): PlanCalendarCollection
    {
        $this->authorizePlan($organization);

        $calendars = PlanCalendar::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereBelongsTo($this->user(), 'user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return new PlanCalendarCollection($calendars);
    }

    /**
     * Create plan calendar
     *
     * For an `ics` calendar the feed is read once right away; a feed that can not be read is rejected.
     *
     * @throws AuthorizationException|PlanCalendarSyncFailedApiException
     *
     * @operationId createPlanCalendar
     */
    public function store(Organization $organization, PlanCalendarStoreRequest $request, PlanCalendarSyncService $syncService, IcsFeedFetcher $fetcher): PlanCalendarResource
    {
        $this->authorizePlan($organization);

        $calendar = new PlanCalendar;
        $calendar->name = $request->input('name');
        $calendar->color = $request->input('color');
        $calendar->source = $request->input('source', PlanCalendar::SOURCE_LOCAL);
        $calendar->is_visible = $request->boolean('is_visible', true);
        $calendar->project_id = $request->input('project_id');
        $calendar->task_id = $request->input('task_id');
        $calendar->tags = $request->input('tags');
        $calendar->billable = $request->boolean('billable');
        $calendar->user()->associate($this->user());
        $calendar->organization()->associate($organization);

        if ($calendar->source === PlanCalendar::SOURCE_ICS) {
            try {
                $calendar->ics_url = $fetcher->normalizeUrl((string) $request->input('ics_url'));
                $calendar->save();
                $syncService->sync($calendar, true);
            } catch (IcsFetchException $exception) {
                if ($calendar->exists) {
                    $calendar->delete();
                }
                throw new PlanCalendarSyncFailedApiException($exception->getMessage());
            }
        } else {
            $calendar->save();
        }

        return new PlanCalendarResource($calendar);
    }

    /**
     * Update plan calendar
     *
     * Only the fields that are sent are changed. A changed default tracking category (project, task, tags, billable) is applied
     * to all items of the calendar whose tracking category was not set by hand.
     *
     * @throws AuthorizationException|PlanCalendarSyncFailedApiException
     *
     * @operationId updatePlanCalendar
     */
    public function update(Organization $organization, PlanCalendar $planCalendar, PlanCalendarUpdateRequest $request, PlanService $planService, PlanCalendarSyncService $syncService, IcsFeedFetcher $fetcher): PlanCalendarResource
    {
        $this->authorizePlan($organization, $planCalendar);

        foreach (['name', 'color'] as $field) {
            if ($request->has($field)) {
                $planCalendar->{$field} = $request->input($field);
            }
        }
        if ($request->has('is_visible')) {
            $planCalendar->is_visible = $request->boolean('is_visible');
        }

        $categoryChanged = false;
        if ($request->has('project_id')) {
            $planCalendar->project_id = $request->input('project_id');
            if (! $request->has('task_id')) {
                // The task belongs to the old project
                $planCalendar->task_id = null;
            }
            $categoryChanged = true;
        }
        if ($request->has('task_id')) {
            $planCalendar->task_id = $request->input('task_id');
            $categoryChanged = true;
        }
        if ($request->has('tags')) {
            $planCalendar->tags = $request->input('tags');
            $categoryChanged = true;
        }
        if ($request->has('billable')) {
            $planCalendar->billable = $request->boolean('billable');
            $categoryChanged = true;
        }

        $urlChanged = false;
        if ($planCalendar->source === PlanCalendar::SOURCE_ICS && $request->filled('ics_url')) {
            try {
                $newUrl = $fetcher->normalizeUrl((string) $request->input('ics_url'));
            } catch (IcsFetchException $exception) {
                throw new PlanCalendarSyncFailedApiException($exception->getMessage());
            }
            if ($newUrl !== $planCalendar->ics_url) {
                $planCalendar->ics_url = $newUrl;
                $planCalendar->sync_etag = null;
                $planCalendar->sync_last_modified = null;
                $urlChanged = true;
            }
        }

        $planCalendar->save();

        if ($categoryChanged) {
            $planService->applyCalendarDefaults($planCalendar);
        }
        if ($urlChanged) {
            try {
                $syncService->sync($planCalendar, true);
            } catch (IcsFetchException) {
                // The error is stored on the calendar and returned with it
            }
        }

        return new PlanCalendarResource($planCalendar);
    }

    /**
     * Delete plan calendar
     *
     * Deletes the calendar and all of its plan items. Time entries that were tracked for these items are kept.
     *
     * @throws AuthorizationException
     *
     * @operationId deletePlanCalendar
     */
    public function destroy(Organization $organization, PlanCalendar $planCalendar): JsonResponse
    {
        $this->authorizePlan($organization, $planCalendar);

        $planCalendar->delete();

        return response()->json(null, 204);
    }

    /**
     * Synchronize plan calendar
     *
     * Reads the iCal feed of an `ics` calendar now instead of waiting for the next scheduled import.
     *
     * @throws AuthorizationException|PlanCalendarIsReadOnlyApiException|PlanCalendarSyncFailedApiException
     *
     * @operationId syncPlanCalendar
     */
    public function sync(Organization $organization, PlanCalendar $planCalendar, PlanCalendarSyncService $syncService): PlanCalendarResource
    {
        $this->authorizePlan($organization, $planCalendar);

        try {
            $syncService->sync($planCalendar, true);
        } catch (IcsFetchException $exception) {
            throw new PlanCalendarSyncFailedApiException($exception->getMessage());
        }

        return new PlanCalendarResource($planCalendar);
    }
}

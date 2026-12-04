<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\OverlappingTimeEntryApiException;
use App\Exceptions\Api\PlanItemIsReadOnlyApiException;
use App\Http\Requests\V1\Plan\PlanItemLinkRequest;
use App\Http\Requests\V1\Plan\PlanItemStoreRequest;
use App\Http\Requests\V1\Plan\PlanItemTrackRequest;
use App\Http\Requests\V1\Plan\PlanItemUpdateRequest;
use App\Http\Requests\V1\Plan\PlanRangeRequest;
use App\Http\Resources\V1\Plan\PlanCalendarResource;
use App\Http\Resources\V1\Plan\PlanItemCollection;
use App\Http\Resources\V1\Plan\PlanItemResource;
use App\Http\Resources\V1\TimeEntry\TimeEntryResource;
use App\Models\Audit;
use App\Models\Organization;
use App\Models\PlanCalendar;
use App\Models\PlanItem;
use App\Models\TimeEntry;
use App\Service\Plan\PlanSeriesService;
use App\Service\Plan\PlanService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Plan items are private: every endpoint only ever sees the items of the authenticated user.
 * There is no permission that lets another member (not even an owner or admin) access them.
 */
class PlanItemController extends Controller
{
    /**
     * Fields of an imported item that come from the external calendar and can not be changed here.
     */
    private const array EXTERNAL_FIELDS = ['title', 'description', 'location', 'url', 'start', 'end', 'all_day', 'kind', 'calendar_id', 'rrule'];

    /**
     * @throws AuthorizationException
     */
    private function authorizePlan(Organization $organization, string $permission, ?PlanItem $item = null): void
    {
        $this->checkPermission($organization, $permission);
        if ($item !== null
            && ($item->organization_id !== $organization->getKey() || $item->user_id !== $this->user()->getKey())) {
            throw new AuthorizationException('Plan item does not belong to user');
        }
    }

    /**
     * Get your plan items in a time range
     *
     * Returns the items of your Plan column that overlap the range from `start` (inclusive) to `end` (exclusive), ordered by start.
     * Plan items are what is supposed to happen (calendar events and reminders); they never count as tracked time.
     * `time_entry_ids` lists the time entries that were tracked for an item. Items of hidden calendars are included.
     * With `deleted=true` the deleted items of the range are returned instead (they can be restored).
     * Plan items are private: you only ever get your own.
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanItems
     */
    public function index(Organization $organization, PlanRangeRequest $request): PlanItemCollection
    {
        $this->authorizePlan($organization, 'time-entries:view:own');

        $query = $request->boolean('deleted') ? PlanItem::onlyTrashed() : PlanItem::query();
        $items = $query
            ->ownedBy($this->user(), $organization)
            ->overlapping($request->getStart(), $request->getEnd())
            ->with('timeEntries:id')
            ->orderBy('start')
            ->orderBy('id')
            ->get();

        return new PlanItemCollection($items);
    }

    /**
     * Get both columns (Plan and Tracked) for a time range
     *
     * One call for a day or a range of days: your plan items, your time entries and your plan calendars.
     * `plan_items[].time_entry_ids` and `time_entries[].plan_item_id` connect what was planned with what was tracked.
     * Plan items are returned when they overlap the range, time entries when they start inside the range
     * (a running time entry has `end: null`). Convert the user's local day boundaries to UTC for `start` and `end`.
     *
     * @return array{data: array{plan_items: array<int, mixed>, time_entries: array<int, mixed>, calendars: array<int, mixed>}}
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanOverview
     */
    public function overview(Organization $organization, PlanRangeRequest $request): array
    {
        $this->authorizePlan($organization, 'time-entries:view:own');
        $user = $this->user();
        $start = $request->getStart();
        $end = $request->getEnd();

        $items = PlanItem::query()
            ->ownedBy($user, $organization)
            ->overlapping($start, $end)
            ->with('timeEntries:id')
            ->orderBy('start')
            ->orderBy('id')
            ->get();

        $timeEntries = TimeEntry::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('user_id', '=', $user->getKey())
            ->where('start', '>=', $start)
            ->where('start', '<', $end)
            ->orderBy('start')
            ->orderBy('id')
            ->limit(5000)
            ->get();

        /** @var array<string, string> $links */
        $links = DB::table('plan_item_time_entry')
            ->join('plan_items', 'plan_items.id', '=', 'plan_item_time_entry.plan_item_id')
            ->whereNull('plan_items.deleted_at')
            ->whereIn('time_entry_id', $timeEntries->pluck('id')->all())
            ->pluck('plan_item_id', 'time_entry_id')
            ->all();

        $calendars = PlanCalendar::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereBelongsTo($user, 'user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return [
            'data' => [
                'plan_items' => $items->map(fn (PlanItem $item): array => (new PlanItemResource($item))->toArray($request))->all(),
                'time_entries' => $timeEntries->map(fn (TimeEntry $timeEntry): array => array_merge(
                    (new TimeEntryResource($timeEntry))->toArray($request),
                    ['plan_item_id' => $links[$timeEntry->getKey()] ?? null],
                ))->all(),
                'calendars' => $calendars->map(fn (PlanCalendar $calendar): array => (new PlanCalendarResource($calendar))->toArray($request))->all(),
            ],
        ];
    }

    /**
     * Get plan item
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanItem
     */
    public function show(Organization $organization, PlanItem $planItem): PlanItemResource
    {
        $this->authorizePlan($organization, 'time-entries:view:own', $planItem);

        return new PlanItemResource($planItem->load('timeEntries:id'));
    }

    /**
     * Create plan item
     *
     * Creates an event or reminder in one of your local plan calendars (your default calendar when `calendar_id` is omitted).
     * Without a tracking category (project, task, tags, billable) the item gets the default category of its calendar.
     * A plan item never counts as tracked time; use "track" to create a time entry from it.
     * With `rrule` the item repeats: it is the first occurrence, and every further occurrence is created as a plan item of its own.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId createPlanItem
     */
    public function store(Organization $organization, PlanItemStoreRequest $request, PlanService $planService, PlanSeriesService $seriesService): PlanItemResource
    {
        $rule = $this->rule($request, $seriesService);
        $this->authorizePlan($organization, 'time-entries:create:own');
        $user = $this->user();

        /** @var PlanCalendar $calendar */
        $calendar = $request->input('calendar_id') !== null
            ? PlanCalendar::query()->findOrFail((string) $request->input('calendar_id'))
            : $planService->defaultCalendar($user, $organization);

        $item = new PlanItem;
        $item->title = $request->input('title');
        $item->description = $request->input('description');
        $item->location = $request->input('location');
        $item->url = $request->input('url');
        $item->all_day = $request->boolean('all_day');
        $item->kind = $request->input('kind', PlanItem::KIND_EVENT);
        $item->reminders = $request->input('reminders');
        [$item->start, $item->end] = $this->normalizeRange(
            Carbon::parse((string) $request->input('start'))->utc(),
            Carbon::parse((string) $request->input('end'))->utc(),
            $item->all_day,
        );

        if ($request->hasAny(['project_id', 'task_id', 'tags', 'billable'])) {
            $item->project_id = $request->input('project_id');
            $item->task_id = $request->input('task_id');
            $item->tags = $request->input('tags');
            $item->billable = $request->boolean('billable');
            $item->category_is_custom = true;
        } else {
            $item->project_id = $calendar->project_id;
            $item->task_id = $calendar->task_id;
            $item->tags = $calendar->tags;
            $item->billable = $calendar->billable;
        }

        $item->calendar()->associate($calendar);
        $item->user()->associate($user);
        $item->organization()->associate($organization);
        $item->save();

        if ($rule !== null) {
            $seriesService->startSeries($item, $rule);
        }

        return new PlanItemResource($item->load('timeEntries:id'));
    }

    /**
     * Update plan item
     *
     * Only the fields that are sent are changed (to move an item, send the new `start` and `end`).
     * Changing or moving a plan item never changes the time entries that are linked to it.
     * Items that are imported from an external calendar (`is_external`) are read-only except for
     * their tracking category (`project_id`, `task_id`, `tags`, `billable`) and `reminders`.
     * For an occurrence of a recurring item, `scope` decides whether the change applies to this occurrence only,
     * to this and the following occurrences, or to all of them (a changed time is applied as the same shift).
     *
     * @throws AuthorizationException|PlanItemIsReadOnlyApiException|ValidationException
     *
     * @operationId updatePlanItem
     */
    public function update(Organization $organization, PlanItem $planItem, PlanItemUpdateRequest $request, PlanSeriesService $seriesService): PlanItemResource
    {
        $this->authorizePlan($organization, 'time-entries:update:own', $planItem);
        $scope = (string) $request->input('scope', PlanSeriesService::SCOPE_THIS);
        $originalStart = $planItem->start->copy();
        $originalDuration = (int) $planItem->start->diffInSeconds($planItem->end);

        if ($planItem->isExternal() && $request->hasAny(self::EXTERNAL_FIELDS)) {
            throw new PlanItemIsReadOnlyApiException;
        }

        foreach (['title', 'description', 'location', 'url', 'kind'] as $field) {
            if ($request->has($field)) {
                $planItem->{$field} = $request->input($field);
            }
        }
        if ($request->has('calendar_id') && $request->input('calendar_id') !== null) {
            $planItem->calendar_id = $request->input('calendar_id');
        }
        if ($request->has('reminders')) {
            $planItem->reminders = $request->input('reminders');
        }
        if ($request->hasAny(['start', 'end', 'all_day'])) {
            $allDay = $request->has('all_day') ? $request->boolean('all_day') : $planItem->all_day;
            $start = $request->has('start') ? Carbon::parse((string) $request->input('start'))->utc() : $planItem->start->copy();
            $end = $request->has('end') ? Carbon::parse((string) $request->input('end'))->utc() : $planItem->end->copy();
            if ($end->lessThanOrEqualTo($start)) {
                throw ValidationException::withMessages(['end' => [__('validation.after', ['attribute' => 'end', 'date' => 'start'])]]);
            }
            [$planItem->start, $planItem->end] = $this->normalizeRange($start, $end, $allDay);
            $planItem->all_day = $allDay;
        }

        if ($request->hasAny(['project_id', 'task_id', 'tags', 'billable'])) {
            if ($request->has('project_id')) {
                $planItem->project_id = $request->input('project_id');
                if (! $request->has('task_id')) {
                    // The task belongs to the old project
                    $planItem->task_id = null;
                }
            }
            if ($request->has('task_id')) {
                if ($request->input('task_id') !== null && ! $request->has('project_id')) {
                    throw ValidationException::withMessages(['project_id' => [__('validation.required_with', ['attribute' => 'project id', 'values' => 'task id'])]]);
                }
                $planItem->task_id = $request->input('task_id');
            }
            if ($request->has('tags')) {
                $planItem->tags = $request->input('tags');
            }
            if ($request->has('billable')) {
                $planItem->billable = $request->boolean('billable');
            }
            $planItem->category_is_custom = true;
        }

        // What the other occurrences of the series get: the changed fields, and a changed time as shift and length
        $changedFields = array_intersect_key($planItem->getDirty(), array_flip(['title', 'description', 'location', 'url', 'kind', 'reminders', 'calendar_id', 'project_id', 'task_id', 'tags', 'billable', 'category_is_custom', 'all_day']));
        foreach (['reminders', 'tags'] as $jsonField) {
            if (array_key_exists($jsonField, $changedFields)) {
                $changedFields[$jsonField] = $planItem->getAttribute($jsonField);
            }
        }
        $shiftSeconds = (int) $originalStart->diffInSeconds($planItem->start);
        $newDuration = (int) $planItem->start->diffInSeconds($planItem->end);

        $planItem->save();

        if ($request->has('rrule') && ! $planItem->isExternal()) {
            $rule = $this->rule($request, $seriesService);
            if ($rule !== $planItem->rrule || ($rule !== null && $planItem->series_id === null)) {
                // Replaces the following occurrences, with this (already changed) occurrence as their template
                $seriesService->changeRule($planItem, $rule);
                $scope = $scope === PlanSeriesService::SCOPE_ALL ? PlanSeriesService::SCOPE_ALL : PlanSeriesService::SCOPE_THIS;
            }
        }
        if ($scope !== PlanSeriesService::SCOPE_THIS && $planItem->series_id !== null) {
            $seriesService->propagate($planItem, $scope, $changedFields, $shiftSeconds, $newDuration !== $originalDuration ? $newDuration : null);
        }

        return new PlanItemResource($planItem->load('timeEntries:id'));
    }

    /**
     * Delete plan item
     *
     * Time entries that were tracked for the item are kept. Items that are imported from an external calendar can not be deleted here.
     * For an occurrence of a recurring item the query parameter `scope` (`this`, `following` or `all`) decides which occurrences are deleted; the default is this occurrence only.
     *
     * @throws AuthorizationException|PlanItemIsReadOnlyApiException|ValidationException
     *
     * @operationId deletePlanItem
     */
    public function destroy(Organization $organization, PlanItem $planItem, Request $request, PlanSeriesService $seriesService): JsonResponse
    {
        $this->authorizePlan($organization, 'time-entries:delete:own', $planItem);

        if ($planItem->isExternal()) {
            throw new PlanItemIsReadOnlyApiException;
        }
        $scope = $request->input('scope', PlanSeriesService::SCOPE_THIS);
        if (! in_array($scope, [PlanSeriesService::SCOPE_THIS, PlanSeriesService::SCOPE_FOLLOWING, PlanSeriesService::SCOPE_ALL], true)) {
            throw ValidationException::withMessages(['scope' => ['The scope must be this, following or all.']]);
        }

        $seriesService->delete($planItem, $scope);

        return response()->json(null, 204);
    }

    /**
     * Restore deleted plan item
     *
     * Brings a deleted plan item back, including its links to time entries.
     *
     * @throws AuthorizationException
     *
     * @operationId restorePlanItem
     */
    public function restore(Organization $organization, PlanItem $planItem): PlanItemResource
    {
        $this->authorizePlan($organization, 'time-entries:update:own', $planItem);

        if ($planItem->trashed()) {
            $planItem->restore();
        }

        return new PlanItemResource($planItem->load('timeEntries:id'));
    }

    /**
     * Get history of plan item
     *
     * The recorded changes of a plan item, newest first: what was changed (old and new values), when,
     * and through which client (`user_agent`; requests of an agent carry the user agent of the agent).
     * Changes made by the import of an external calendar are not recorded.
     * The history is only recorded when auditing is enabled on the server (`AUDITING_ENABLED=true`).
     *
     * @return array{data: array<int, array{event: string, old_values: object, new_values: object, actor_id: string|null, user_agent: string|null, created_at: string|null}>}
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanItemHistory
     */
    public function history(Organization $organization, PlanItem $planItem): array
    {
        $this->authorizePlan($organization, 'time-entries:view:own', $planItem);

        $audits = Audit::query()
            ->where('auditable_type', '=', $planItem->getMorphClass())
            ->where('auditable_id', '=', $planItem->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return [
            'data' => $audits->map(fn (Audit $audit): array => [
                'event' => (string) $audit->event,
                'old_values' => (object) $audit->old_values,
                'new_values' => (object) $audit->new_values,
                'actor_id' => $audit->actor_id,
                'user_agent' => $audit->user_agent,
                'created_at' => $audit->created_at?->toIso8601ZuluString(),
            ])->all(),
        ];
    }

    /**
     * Track plan item
     *
     * "Track this": creates a time entry from the plan item and links the two. The time entry gets the time range of the
     * plan item (or the `start` and `end` you send, when it happened at a different time than planned), its title as
     * description and its tracking category (project, task, tags, billable). All-day items need an explicit `start` and `end`.
     *
     * @return array{data: array{time_entry: array<string, mixed>, plan_item: array<string, mixed>}}
     *
     * @throws AuthorizationException|OverlappingTimeEntryApiException|ValidationException
     *
     * @operationId trackPlanItem
     */
    public function track(Organization $organization, PlanItem $planItem, PlanItemTrackRequest $request, PlanService $planService): array
    {
        $this->authorizePlan($organization, 'time-entries:create:own', $planItem);

        if ($request->input('start') !== null) {
            $start = Carbon::parse((string) $request->input('start'))->utc();
            $end = $request->input('end') !== null
                ? Carbon::parse((string) $request->input('end'))->utc()
                : $start->copy()->addSeconds((int) $planItem->start->diffInSeconds($planItem->end));
        } elseif ($planItem->all_day) {
            throw ValidationException::withMessages(['start' => ['All-day plan items need a start and end to be tracked.']]);
        } else {
            $start = $planItem->start->copy();
            $end = $planItem->end->copy();
        }

        $timeEntry = $planService->track($planItem, $organization, $this->member($organization), $start, $end, $request->input('description'));

        return $this->linkResponse($planItem, $timeEntry, $request);
    }

    /**
     * Link time entry to plan item
     *
     * Connects one of your existing time entries with the plan item ("this is what I tracked for it").
     * A time entry is linked to at most one plan item; an older link of the time entry is replaced.
     * Neither the time entry nor the plan item is changed.
     *
     * @return array{data: array{time_entry: array<string, mixed>, plan_item: array<string, mixed>}}
     *
     * @throws AuthorizationException
     *
     * @operationId linkPlanItemTimeEntry
     */
    public function link(Organization $organization, PlanItem $planItem, PlanItemLinkRequest $request, PlanService $planService): array
    {
        $this->authorizePlan($organization, 'time-entries:update:own', $planItem);

        /** @var TimeEntry $timeEntry */
        $timeEntry = TimeEntry::query()->findOrFail((string) $request->input('time_entry_id'));
        $planService->link($planItem, $timeEntry);

        return $this->linkResponse($planItem, $timeEntry, $request);
    }

    /**
     * Unlink time entry from plan item
     *
     * Removes the connection only. Neither the time entry nor the plan item is deleted or changed.
     *
     * @throws AuthorizationException
     *
     * @operationId unlinkPlanItemTimeEntry
     */
    public function unlink(Organization $organization, PlanItem $planItem, TimeEntry $timeEntry, PlanService $planService): JsonResponse
    {
        $this->authorizePlan($organization, 'time-entries:update:own', $planItem);
        if ($timeEntry->organization_id !== $organization->getKey() || $timeEntry->user_id !== $this->user()->getKey()) {
            throw new AuthorizationException('Time entry does not belong to user');
        }

        $planService->unlink($planItem, $timeEntry);

        return response()->json(null, 204);
    }

    /**
     * The validated recurrence rule of the request (null when there is none).
     *
     * @throws ValidationException
     */
    private function rule(Request $request, PlanSeriesService $seriesService): ?string
    {
        $rule = $request->input('rrule');
        if (! is_string($rule) || trim($rule) === '') {
            return null;
        }
        try {
            return $seriesService->normalizeRule($rule);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['rrule' => [$exception->getMessage()]]);
        }
    }

    /**
     * @return array{data: array{time_entry: array<string, mixed>, plan_item: array<string, mixed>}}
     */
    private function linkResponse(PlanItem $planItem, TimeEntry $timeEntry, Request $request): array
    {
        return [
            'data' => [
                'time_entry' => array_merge(
                    (new TimeEntryResource($timeEntry))->toArray($request),
                    ['plan_item_id' => $planItem->getKey()],
                ),
                'plan_item' => (new PlanItemResource($planItem->load('timeEntries:id')))->toArray($request),
            ],
        ];
    }

    /**
     * All-day items are stored as whole UTC days.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function normalizeRange(Carbon $start, Carbon $end, bool $allDay): array
    {
        if (! $allDay) {
            return [$start, $end];
        }
        $start = $start->copy()->startOfDay();
        $normalizedEnd = $end->copy()->startOfDay();
        if ($end->greaterThan($normalizedEnd)) {
            $normalizedEnd->addDay();
        }
        if ($normalizedEnd->lessThanOrEqualTo($start)) {
            $normalizedEnd = $start->copy()->addDay();
        }

        return [$start, $normalizedEnd];
    }
}

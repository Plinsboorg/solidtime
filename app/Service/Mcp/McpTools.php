<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Service\PermissionStore;
use App\Service\TimezoneService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The tools of the solidtime MCP server (fork feature).
 *
 * Every tool is a thin wrapper around the REST API: the call is dispatched to the same route a browser or script
 * would use, with the token of the caller. Validation, permissions and privacy are therefore exactly those of the API;
 * an agent can do nothing that its user could not do with the same token.
 *
 * Times: the tools accept local times of the user ("2026-01-05T09:00", in the timezone of the user's profile) as well
 * as times with an offset or "Z", and return both UTC and local times.
 */
class McpTools
{
    private const string DATE_TIME = 'Date and time. Either local time of the user without offset ("2026-01-05T09:00", interpreted in the timezone of the user\'s solidtime profile) or with an offset/Z ("2026-01-05T08:00:00Z").';

    public function __construct(
        private readonly TimezoneService $timezoneService,
        private readonly PermissionStore $permissionStore,
    ) {}

    /**
     * @return list<array{name: string, title: string, description: string, inputSchema: array<string, mixed>, annotations?: array<string, mixed>}>
     */
    public function definitions(): array
    {
        $organization = [
            'organization_id' => [
                'type' => 'string',
                'description' => 'ID of the organization. Optional: defaults to the current organization of the user.',
            ],
        ];
        $category = [
            'project_id' => ['type' => ['string', 'null'], 'description' => 'ID of the project (see list_categories). null removes the project.'],
            'task_id' => ['type' => ['string', 'null'], 'description' => 'ID of a task of that project. Needs project_id.'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'IDs of tags (see list_categories).'],
            'billable' => ['type' => 'boolean', 'description' => 'Whether the time is billable.'],
        ];
        $planFields = [
            'title' => ['type' => 'string', 'description' => 'Title of the plan item.'],
            'start' => ['type' => 'string', 'description' => self::DATE_TIME.' For all-day items a date ("2026-01-05") is enough.'],
            'end' => ['type' => 'string', 'description' => self::DATE_TIME.' Exclusive. For all-day items: the last day ("2026-01-05" for a one-day item).'],
            'all_day' => ['type' => 'boolean', 'description' => 'All-day item (dates instead of points in time).'],
            'description' => ['type' => ['string', 'null'], 'description' => 'Notes.'],
            'location' => ['type' => ['string', 'null'], 'description' => 'Place (free text).'],
            'url' => ['type' => ['string', 'null'], 'description' => 'Link, for example of an online meeting.'],
            'kind' => ['type' => 'string', 'enum' => ['event', 'reminder'], 'description' => '"event" (default) or "reminder" (a note to self).'],
            'reminders' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Minutes before the start at which the user is reminded, for example [10]. [] removes the reminder.'],
            'calendar_id' => ['type' => 'string', 'description' => 'ID of a local plan calendar (see get_day → calendars). Defaults to the user\'s default calendar.'],
            'rrule' => ['type' => ['string', 'null'], 'description' => 'Recurrence rule (RFC 5545 RRULE) to repeat the item, for example "FREQ=WEEKLY;BYDAY=MO,WE" or "FREQ=DAILY;COUNT=5". Every occurrence becomes a plan item of its own (same series_id). On update: replaces the occurrences after this one; null stops the repetition after this one.'],
        ];
        $scope = [
            'scope' => ['type' => 'string', 'enum' => ['this', 'following', 'all'], 'description' => 'For an occurrence of a recurring item (series_id is set): apply to "this" occurrence only (default), to this and the "following" ones, or to "all".'],
        ];

        return [
            [
                'name' => 'get_day',
                'title' => 'Get both columns of a day',
                'description' => 'Returns the Plan column (plan items: calendar events and reminders, what is supposed to happen) and the Tracked column (time entries, what actually happened) of the user for one day or a range of days, plus the plan calendars. plan_items[].time_entry_ids and time_entries[].plan_item_id connect what was planned with what was tracked. Plan items never count as tracked time. A running timer is a time entry with end = null. Start here to see a day.',
                'inputSchema' => $this->schema(array_merge([
                    'date' => ['type' => 'string', 'description' => 'First day, as a local date of the user ("2026-01-05"). Defaults to today.'],
                    'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 62, 'description' => 'Number of days. Defaults to 1.'],
                ], $organization)),
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'list_categories',
                'title' => 'List projects, tasks and tags',
                'description' => 'Returns the projects (with their tasks and client) and tags that can be used as tracking category (project_id, task_id, tags) of plan items and time entries, and the member ID of the user.',
                'inputSchema' => $this->schema($organization),
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'plan_create',
                'title' => 'Create plan item',
                'description' => 'Creates an event or reminder in the Plan column of the user. It does not count as tracked time. Without a tracking category the item gets the default category of its calendar.',
                'inputSchema' => $this->schema(array_merge($planFields, $category, $organization), ['title', 'start', 'end']),
            ],
            [
                'name' => 'plan_update',
                'title' => 'Update or move plan item',
                'description' => 'Changes a plan item. Only the fields that are sent are changed; to move an item send start and end. Linked time entries are never changed by this. Items imported from an external calendar (is_external) only allow project_id, task_id, tags, billable and reminders.',
                'inputSchema' => $this->schema(array_merge(['id' => ['type' => 'string', 'description' => 'ID of the plan item.']], $planFields, $scope, $category, $organization), ['id']),
            ],
            [
                'name' => 'plan_delete',
                'title' => 'Delete plan item',
                'description' => 'Deletes a plan item. Time entries tracked for it are kept. The item can be brought back with plan_restore. Imported items (is_external) can not be deleted.',
                'inputSchema' => $this->schema(array_merge(['id' => ['type' => 'string', 'description' => 'ID of the plan item.']], $scope, $organization), ['id']),
                'annotations' => ['destructiveHint' => true],
            ],
            [
                'name' => 'plan_restore',
                'title' => 'Restore deleted plan item',
                'description' => 'Brings a deleted plan item back, including its links to time entries.',
                'inputSchema' => $this->schema(array_merge(['id' => ['type' => 'string', 'description' => 'ID of the deleted plan item.']], $organization), ['id']),
            ],
            [
                'name' => 'plan_history',
                'title' => 'History of a plan item',
                'description' => 'Returns the recorded changes of a plan item (old and new values, time, client), newest first. Useful to see or undo what was changed.',
                'inputSchema' => $this->schema(array_merge(['id' => ['type' => 'string', 'description' => 'ID of the plan item.']], $organization), ['id']),
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'track_from_plan',
                'title' => 'Track a plan item',
                'description' => 'Creates a time entry from a plan item and links the two ("Track this"). The time entry gets the time range of the plan item unless start/end are given (when it happened at a different time than planned), its title as description and its tracking category. All-day items need start and end.',
                'inputSchema' => $this->schema(array_merge([
                    'id' => ['type' => 'string', 'description' => 'ID of the plan item.'],
                    'start' => ['type' => 'string', 'description' => 'Actual start. '.self::DATE_TIME],
                    'end' => ['type' => 'string', 'description' => 'Actual end. '.self::DATE_TIME.' Defaults to start + planned duration.'],
                    'description' => ['type' => 'string', 'description' => 'Description of the time entry. Defaults to the title of the plan item.'],
                ], $organization), ['id']),
            ],
            [
                'name' => 'plan_link',
                'title' => 'Link time entry to plan item',
                'description' => 'Connects an existing time entry of the user with a plan item ("this is what was tracked for it"). A time entry has at most one plan item; an older link is replaced. Nothing else is changed.',
                'inputSchema' => $this->schema(array_merge([
                    'plan_item_id' => ['type' => 'string'],
                    'time_entry_id' => ['type' => 'string'],
                ], $organization), ['plan_item_id', 'time_entry_id']),
            ],
            [
                'name' => 'plan_unlink',
                'title' => 'Unlink time entry from plan item',
                'description' => 'Removes the connection between a time entry and a plan item. Neither of them is deleted or changed.',
                'inputSchema' => $this->schema(array_merge([
                    'plan_item_id' => ['type' => 'string'],
                    'time_entry_id' => ['type' => 'string'],
                ], $organization), ['plan_item_id', 'time_entry_id']),
            ],
            [
                'name' => 'time_entry_create',
                'title' => 'Create time entry',
                'description' => 'Creates a time entry (tracked time) for the user. Without end a timer is started (only one timer can run). With plan_item_id the new time entry is linked to that plan item.',
                'inputSchema' => $this->schema(array_merge([
                    'start' => ['type' => 'string', 'description' => self::DATE_TIME],
                    'end' => ['type' => 'string', 'description' => self::DATE_TIME.' Omit to start a running timer.'],
                    'description' => ['type' => 'string', 'description' => 'What was worked on.'],
                    'plan_item_id' => ['type' => 'string', 'description' => 'ID of a plan item to link the time entry to.'],
                ], $category, $organization), ['start']),
            ],
            [
                'name' => 'time_entry_update',
                'title' => 'Update time entry',
                'description' => 'Changes a time entry of the user. Only the fields that are sent are changed. To stop the running timer set end to the stop time.',
                'inputSchema' => $this->schema(array_merge([
                    'id' => ['type' => 'string', 'description' => 'ID of the time entry.'],
                    'start' => ['type' => 'string', 'description' => self::DATE_TIME],
                    'end' => ['type' => 'string', 'description' => self::DATE_TIME],
                    'description' => ['type' => 'string'],
                ], $category, $organization), ['id']),
            ],
            [
                'name' => 'time_entry_delete',
                'title' => 'Delete time entry',
                'description' => 'Deletes a time entry of the user. This can not be undone.',
                'inputSchema' => $this->schema(array_merge(['id' => ['type' => 'string', 'description' => 'ID of the time entry.']], $organization), ['id']),
                'annotations' => ['destructiveHint' => true],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    public function call(string $name, array $arguments, User $user, Request $request): array
    {
        $organization = $this->organization($user, $arguments);
        $timezone = $this->timezoneService->getTimezoneFromUser($user)->getName();
        $base = '/api/v1/organizations/'.$organization->getKey();

        switch ($name) {
            case 'get_day':
                $date = isset($arguments['date']) ? $this->localDate((string) $arguments['date'], $timezone) : CarbonImmutable::now($timezone)->startOfDay();
                $days = max(1, min(62, (int) ($arguments['days'] ?? 1)));
                $data = $this->api($request, 'GET', $base.'/plan', [
                    'start' => $this->utc($date),
                    'end' => $this->utc($date->addDays($days)),
                ])['data'] ?? [];

                return [
                    'timezone' => $timezone,
                    'from' => $date->toDateString(),
                    'to' => $date->addDays($days - 1)->toDateString(),
                    'now' => CarbonImmutable::now($timezone)->format('Y-m-d\TH:i:sP'),
                    'plan_items' => array_map(fn (array $item): array => $this->withLocalTimes($item, $timezone), $data['plan_items'] ?? []),
                    'time_entries' => array_map(fn (array $entry): array => $this->withLocalTimes($entry, $timezone), $data['time_entries'] ?? []),
                    'calendars' => $data['calendars'] ?? [],
                ];

            case 'list_categories':
                return $this->categories($user, $organization);

            case 'plan_create':
                $this->require($arguments, ['title', 'start', 'end']);
                $body = $this->planBody($arguments, $timezone, (bool) ($arguments['all_day'] ?? false));

                return ['plan_item' => $this->withLocalTimes($this->api($request, 'POST', $base.'/plan-items', $body)['data'], $timezone)];

            case 'plan_update':
                $this->require($arguments, ['id']);
                $allDay = array_key_exists('all_day', $arguments)
                    ? (bool) $arguments['all_day']
                    : (bool) ($this->api($request, 'GET', $base.'/plan-items/'.$this->id($arguments['id']))['data']['all_day'] ?? false);
                $body = $this->planBody($arguments, $timezone, $allDay);

                return ['plan_item' => $this->withLocalTimes($this->api($request, 'PUT', $base.'/plan-items/'.$this->id($arguments['id']), $body)['data'], $timezone)];

            case 'plan_delete':
                $this->require($arguments, ['id']);
                $scope = in_array($arguments['scope'] ?? null, ['following', 'all'], true) ? '?scope='.$arguments['scope'] : '';
                $this->api($request, 'DELETE', $base.'/plan-items/'.$this->id($arguments['id']).$scope);

                return ['deleted' => true, 'id' => $arguments['id'], 'hint' => 'plan_restore brings the item back'];

            case 'plan_restore':
                $this->require($arguments, ['id']);

                return ['plan_item' => $this->withLocalTimes($this->api($request, 'POST', $base.'/plan-items/'.$this->id($arguments['id']).'/restore')['data'], $timezone)];

            case 'plan_history':
                $this->require($arguments, ['id']);

                return ['history' => $this->api($request, 'GET', $base.'/plan-items/'.$this->id($arguments['id']).'/history')['data'] ?? []];

            case 'track_from_plan':
                $this->require($arguments, ['id']);
                $body = [];
                foreach (['start', 'end'] as $field) {
                    if (isset($arguments[$field])) {
                        $body[$field] = $this->utc($this->dateTime((string) $arguments[$field], $timezone));
                    }
                }
                if (isset($arguments['description'])) {
                    $body['description'] = (string) $arguments['description'];
                }
                $data = $this->api($request, 'POST', $base.'/plan-items/'.$this->id($arguments['id']).'/track', $body)['data'];

                return [
                    'time_entry' => $this->withLocalTimes($data['time_entry'], $timezone),
                    'plan_item' => $this->withLocalTimes($data['plan_item'], $timezone),
                ];

            case 'plan_link':
                $this->require($arguments, ['plan_item_id', 'time_entry_id']);
                $data = $this->api($request, 'POST', $base.'/plan-items/'.$this->id($arguments['plan_item_id']).'/time-entries', [
                    'time_entry_id' => (string) $arguments['time_entry_id'],
                ])['data'];

                return ['plan_item' => $this->withLocalTimes($data['plan_item'], $timezone)];

            case 'plan_unlink':
                $this->require($arguments, ['plan_item_id', 'time_entry_id']);
                $this->api($request, 'DELETE', $base.'/plan-items/'.$this->id($arguments['plan_item_id']).'/time-entries/'.$this->id($arguments['time_entry_id']));

                return ['unlinked' => true];

            case 'time_entry_create':
                $this->require($arguments, ['start']);
                $member = $this->member($user, $organization);
                $body = [
                    'member_id' => $member->getKey(),
                    'start' => $this->utc($this->dateTime((string) $arguments['start'], $timezone)),
                    'end' => isset($arguments['end']) ? $this->utc($this->dateTime((string) $arguments['end'], $timezone)) : null,
                    'description' => (string) ($arguments['description'] ?? ''),
                    'billable' => (bool) ($arguments['billable'] ?? false),
                    'project_id' => $arguments['project_id'] ?? null,
                    'task_id' => $arguments['task_id'] ?? null,
                    'tags' => $arguments['tags'] ?? [],
                ];
                $timeEntry = $this->api($request, 'POST', $base.'/time-entries', $body)['data'];
                if (isset($arguments['plan_item_id'])) {
                    $this->api($request, 'POST', $base.'/plan-items/'.$this->id($arguments['plan_item_id']).'/time-entries', [
                        'time_entry_id' => $timeEntry['id'],
                    ]);
                    $timeEntry['plan_item_id'] = $arguments['plan_item_id'];
                }

                return ['time_entry' => $this->withLocalTimes($timeEntry, $timezone)];

            case 'time_entry_update':
                $this->require($arguments, ['id']);
                $body = Arr::only($arguments, ['description', 'project_id', 'task_id', 'tags', 'billable']);
                foreach (['start', 'end'] as $field) {
                    if (isset($arguments[$field])) {
                        $body[$field] = $this->utc($this->dateTime((string) $arguments[$field], $timezone));
                    }
                }

                return ['time_entry' => $this->withLocalTimes($this->api($request, 'PUT', $base.'/time-entries/'.$this->id($arguments['id']), $body)['data'], $timezone)];

            case 'time_entry_delete':
                $this->require($arguments, ['id']);
                $this->api($request, 'DELETE', $base.'/time-entries/'.$this->id($arguments['id']));

                return ['deleted' => true, 'id' => $arguments['id']];
        }

        throw new McpToolException('Unknown tool: '.$name);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function schema(array $properties, array $required = []): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass : $properties,
            'additionalProperties' => false,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $fields
     *
     * @throws McpToolException
     */
    private function require(array $arguments, array $fields): void
    {
        foreach ($fields as $field) {
            if (! isset($arguments[$field]) || $arguments[$field] === '') {
                throw new McpToolException('Missing argument: '.$field);
            }
        }
    }

    /**
     * @throws McpToolException
     */
    private function id(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^[0-9a-fA-F-]{36}$/', $value) !== 1) {
            throw new McpToolException('Not a valid ID: '.(is_scalar($value) ? (string) $value : gettype($value)));
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @throws McpToolException
     */
    private function organization(User $user, array $arguments): Organization
    {
        $organizationId = $arguments['organization_id'] ?? $user->current_team_id;
        if (! is_string($organizationId) || $organizationId === '') {
            throw new McpToolException('The user has no current organization. Pass organization_id.');
        }
        /** @var Organization|null $organization */
        $organization = Organization::query()->find($this->id($organizationId));
        if ($organization === null || $this->permissionStore->getMember($organization, $user) === null) {
            throw new McpToolException('Organization not found or the user is not a member of it.');
        }

        return $organization;
    }

    /**
     * @throws McpToolException
     */
    private function member(User $user, Organization $organization): Member
    {
        $member = $this->permissionStore->getMember($organization, $user);
        if ($member === null) {
            throw new McpToolException('The user is not a member of the organization.');
        }

        return $member;
    }

    /**
     * @throws McpToolException
     */
    private function dateTime(string $value, string $timezone): CarbonImmutable
    {
        try {
            // Carbon keeps an explicit offset/Z of the value and uses the given timezone only for local times
            return CarbonImmutable::parse($value, $timezone);
        } catch (Throwable) {
            throw new McpToolException('Not a valid date/time: '.$value.' (expected for example "2026-01-05T09:00" or "2026-01-05T08:00:00Z")');
        }
    }

    /**
     * @throws McpToolException
     */
    private function localDate(string $value, string $timezone): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            throw new McpToolException('Not a valid date: '.$value.' (expected "2026-01-05")');
        }
        try {
            return CarbonImmutable::parse(substr($value, 0, 10), $timezone)->startOfDay();
        } catch (Throwable) {
            throw new McpToolException('Not a valid date: '.$value.' (expected "2026-01-05")');
        }
    }

    private function utc(CarbonImmutable $value): string
    {
        return $value->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    private function planBody(array $arguments, string $timezone, bool $allDay): array
    {
        $body = Arr::only($arguments, ['title', 'description', 'location', 'url', 'all_day', 'kind', 'reminders', 'calendar_id', 'project_id', 'task_id', 'tags', 'billable', 'rrule', 'scope']);
        if ($allDay) {
            // All-day items are dates: start is the first day, end (as given by the agent) the last day
            if (isset($arguments['start'])) {
                $body['start'] = substr($this->localDate((string) $arguments['start'], 'UTC')->toDateString(), 0, 10).'T00:00:00Z';
            }
            if (isset($arguments['end'])) {
                $body['end'] = $this->localDate((string) $arguments['end'], 'UTC')->addDay()->toDateString().'T00:00:00Z';
            }
        } else {
            foreach (['start', 'end'] as $field) {
                if (isset($arguments[$field])) {
                    $body[$field] = $this->utc($this->dateTime((string) $arguments[$field], $timezone));
                }
            }
        }

        return $body;
    }

    /**
     * Adds the local times of the user next to the UTC times of the API.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withLocalTimes(array $row, string $timezone): array
    {
        if (($row['all_day'] ?? false) === true) {
            // Dates, not points in time
            $row['start_date'] = substr((string) $row['start'], 0, 10);
            $row['last_date'] = CarbonImmutable::parse((string) $row['end'], 'UTC')->subDay()->toDateString();

            return $row;
        }
        foreach (['start', 'end'] as $field) {
            if (isset($row[$field]) && is_string($row[$field])) {
                $row[$field.'_local'] = CarbonImmutable::parse($row[$field])->setTimezone($timezone)->format('Y-m-d\TH:i:sP');
            }
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function categories(User $user, Organization $organization): array
    {
        $seesAllProjects = $this->permissionStore->userHas($organization, $user, 'projects:view:all');
        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereNull('archived_at')
            ->when(! $seesAllProjects, function (Builder $builder) use ($user): void {
                /** @var Builder<Project> $builder */
                $builder->visibleByEmployee($user);
            })
            ->with(['client:id,name'])
            ->orderBy('name')
            ->get();
        $tasks = Task::query()
            ->whereIn('project_id', $projects->pluck('id')->all())
            ->whereNull('done_at')
            ->orderBy('name')
            ->get()
            ->groupBy('project_id');

        return [
            'organization' => ['id' => $organization->getKey(), 'name' => $organization->name],
            'member_id' => $this->permissionStore->getMember($organization, $user)?->getKey(),
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->getKey(),
                'name' => $project->name,
                'client' => $project->client?->name,
                'is_billable' => $project->is_billable,
                'tasks' => ($tasks->get($project->getKey()) ?? collect())->map(fn (Task $task): array => [
                    'id' => $task->getKey(),
                    'name' => $task->name,
                ])->values()->all(),
            ])->values()->all(),
            'tags' => Tag::query()
                ->whereBelongsTo($organization, 'organization')
                ->orderBy('name')
                ->get()
                ->map(fn (Tag $tag): array => ['id' => $tag->getKey(), 'name' => $tag->name])
                ->all(),
        ];
    }

    /**
     * Dispatches a call to the REST API as the calling user and returns the decoded JSON.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    private function api(Request $request, string $method, string $uri, array $data = []): array
    {
        $isQuery = $method === 'GET';
        $subRequest = Request::create(
            $uri,
            $method,
            $isQuery ? $data : [],
            $request->cookies->all(),
            [],
            array_merge($request->server->all(), [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ]),
            $isQuery ? null : json_encode($data === [] ? new \stdClass : $data, JSON_THROW_ON_ERROR),
        );
        $subRequest->headers->set('Authorization', (string) $request->headers->get('Authorization'));
        $subRequest->setUserResolver($request->getUserResolver());

        // Form requests are built from the request that is bound in the container
        app()->instance('request', $subRequest);
        try {
            /** @var Response $response */
            $response = Route::dispatch($subRequest);
        } finally {
            app()->instance('request', $request);
        }

        $status = $response->getStatusCode();
        $content = (string) $response->getContent();
        /** @var array<string, mixed>|null $decoded */
        $decoded = $content === '' ? [] : json_decode($content, true);
        if ($status >= 400) {
            $message = is_array($decoded) ? (string) ($decoded['message'] ?? 'Request failed') : 'Request failed';
            if (is_array($decoded) && isset($decoded['errors']) && is_array($decoded['errors'])) {
                $message .= ' '.json_encode($decoded['errors']);
            }
            if ($status === 403) {
                $message = 'Not allowed: '.$message;
            } elseif ($status === 404) {
                $message = 'Not found.';
            }
            throw new McpToolException($message.' (HTTP '.$status.')');
        }

        return is_array($decoded) ? $decoded : [];
    }
}

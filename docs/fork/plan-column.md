# The Plan column (fork)

This fork adds a second column to the solidtime calendar. Every day shows:

- **Plan** – what is supposed to happen: calendar events (imported from Zoho, Google and other calendars, or created
  here) and reminders.
- **Tracked** – what actually happened: the time entries solidtime already has.

A plan item never counts as tracked time. Reports, totals and billing read time entries only. "Track this" turns a
plan item into a time entry and links the two, so a plan that shifted (planned in the morning, done in the evening)
stays recognisable as the same thing.

Everything else in solidtime works as upstream. The fork is based on solidtime v0.23.0.

## Using it

Open **Calendar**.

| Action | How |
| --- | --- |
| Show one column only | Toolbar: `Plan` / `Both` / `Tracked` |
| Add a plan item | Drag on the Plan column (touch: tap), or right-click → *Add Plan Item* |
| Move / resize | Drag the item or its top/bottom edge. Touch: open the item and change the time |
| Edit | Click the item |
| Track it | ▶ on the item, right-click → *Track this*, or the button in the dialog |
| See the connection | Hover a linked plan item or time entry; touch: tap the ✓ badge of the plan item |
| Link an existing time entry | Right-click the time entry → *Link to Plan Item*, or in the dialog of the plan item |
| Unlink | Right-click the time entry → *Unlink from Plan Item*, or *Unlink* in the dialog |

A plan item has a title, time (or all day), location, link, notes, a reminder, a repetition and a **tracking
category**: project, task, tags and the billable flag. The tracking category is what "Track this" copies into the
time entry. An item without one can still be tracked; the time entry then has no project.

Moving, changing or deleting a plan item never changes a time entry. Deleting a time entry removes its link.

### Calendars

Toolbar → **Calendars**. A calendar has a name, a colour, a visibility switch and an optional default project that
its items are tracked on.

- **Local calendars** are edited in solidtime. The first one ("My plan") is created with the first plan item.
- **Imported calendars** are read-only copies of an iCal feed. Their items can be tracked and can carry a tracking
  category and a reminder, but their time and text are changed in the original calendar.

To import a calendar, paste its private iCal address:

- Google Calendar: Settings → the calendar → *Integrate calendar* → *Secret address in iCal format*.
- Zoho Calendar: the private iCal URL from the sharing settings of the calendar. Whether it is offered depends on
  what the organization admin allows.
- Any other calendar that offers an `.ics` / `webcal://` address works the same way.

The address is a secret. It is stored encrypted and is never returned by the API. Feeds are read again every
15 minutes (`PLAN_ICS_SYNC_INTERVAL_MINUTES`) and on *Import now*. Recurring events are expanded for 90 days back and
365 days ahead. An event that disappears from the feed disappears from the plan; if it comes back, the tracking
category it had here comes back with it.

### Repeating items

*Repeat* in the dialog: daily, weekdays, weekly, every two weeks, monthly, yearly, with an optional end. Every
occurrence is a plan item of its own and can be moved, tracked and linked separately. When an occurrence is saved or
deleted the dialog asks whether that applies to this one, this and the following, or all.

Through the API any RFC 5545 rule with a daily or longer frequency can be used (`rrule`).

### Reminders

A reminder shows a browser notification and a message in solidtime, as long as solidtime is open in a browser tab.
The browser asks for permission when the first reminder is set. There is no push to devices where solidtime is
closed.

## Who can see what

Plan items and plan calendars belong to one user and are visible to that user only. There is no permission that
gives another member, an admin or the owner of the organization access to them: every plan endpoint filters on the
authenticated user, and the tests assert that an owner gets nothing and can change nothing.

Time entries keep the visibility solidtime gives them. A time entry created with "Track this" is an ordinary time
entry on its project, visible to whoever can see that project's time. Its description is the title of the plan item,
so do not track an item whose title should stay private, or change the description afterwards.

Server administrators with database access, and super admins through the admin panel's audit log, can read plan data
like any other data of the instance.

## For agents

An agent works with the API token of a user (Profile → API Tokens) and sees exactly what that user sees.

### MCP

`POST /api/mcp` is an MCP server (streamable HTTP, stateless). For Claude Code:

```
claude mcp add --transport http solidtime https://<host>/api/mcp --header "Authorization: Bearer <api token>"
```

| Tool | Purpose |
| --- | --- |
| `get_day` | Both columns of a day or a range of days, with the links between them, and the calendars |
| `list_categories` | Projects with their tasks, and tags, to use as tracking category |
| `plan_create`, `plan_update`, `plan_delete` | Plan items (`rrule` to repeat, `scope` for series) |
| `plan_restore`, `plan_history` | Bring a deleted item back; see what changed |
| `track_from_plan` | "Track this", optionally at a different time than planned |
| `plan_link`, `plan_unlink` | Connect a time entry and a plan item |
| `time_entry_create`, `time_entry_update`, `time_entry_delete` | Tracked time (no `end` starts a timer) |

Times can be given as local time of the user (`2026-01-05T09:00`, in the timezone of the profile) or with an offset.
Results carry both UTC and local times. Every tool calls the REST API as the user, so validation and permissions are
those of the API.

### REST

All under `/api/v1/organizations/{organization}`:

| Method and path | |
| --- | --- |
| `GET /plan?start=&end=` | Plan items, time entries and calendars of the range in one call |
| `GET /plan-items?start=&end=[&deleted=true]` | Plan items that overlap the range |
| `POST /plan-items` · `GET|PUT|DELETE /plan-items/{id}` | Create, read, change (partial), delete |
| `POST /plan-items/{id}/track` | Create a linked time entry |
| `POST /plan-items/{id}/time-entries` · `DELETE /plan-items/{id}/time-entries/{timeEntry}` | Link, unlink |
| `POST /plan-items/{id}/restore` · `GET /plan-items/{id}/history` | Undo a delete; change history |
| `GET|POST /plan-calendars` · `PUT|DELETE /plan-calendars/{id}` · `POST /plan-calendars/{id}/sync` | Calendars |

The endpoints are described in the generated API documentation (`/docs/api`).

### Seeing and undoing what an agent did

- Deleting a plan item is a soft delete; `restore` brings it back with its links.
- With `AUDITING_ENABLED=true` every change of a plan item is recorded with the old and new values, the time and the
  user agent of the client. `GET /plan-items/{id}/history` (tool `plan_history`) returns it. Give the agent its own
  API token and user agent to tell its changes from yours. Changes that an imported calendar makes are not recorded,
  and a change applied to a whole series is recorded on the occurrence it was made on.
- Time entries are covered by solidtime's own audit log. A deleted time entry is gone.

## Running the fork

### Image

`docker/fork/build.sh [tag]` builds the image from the committed state of the current branch. It needs docker only:
composer and npm run in containers. The image is the official `solidtime/solidtime:0.23.0` with the application code
replaced (`docker/fork/Dockerfile`), so the runtime is pinned and does not change on its own.

```
docker/fork/build.sh solidtime-plan:0.23.0-plan-1
```

In the compose file of the instance replace `solidtime/solidtime:...` with that tag for the `app`, `scheduler` and
`queue` services, then:

```
docker compose up -d
docker compose exec -T -e CONTAINER_MODE=cli scheduler php artisan migrate --force
```

The scheduler container has to run: it reads the imported calendars and extends repeating items. API tokens need a
personal access client once per instance: `php artisan passport:client --personal`.

### Settings (environment)

| Variable | Default | |
| --- | --- | --- |
| `PLAN_ICS_SYNC_INTERVAL_MINUTES` | 15 | How often imported calendars are read |
| `PLAN_ICS_WINDOW_PAST_DAYS` / `PLAN_ICS_WINDOW_FUTURE_DAYS` | 90 / 365 | Window in which imported events are stored |
| `PLAN_ICS_ALLOW_PRIVATE_HOSTS` | false | Allow feeds on private network addresses |
| `PLAN_SERIES_HORIZON_DAYS` | 400 | How far ahead repeating items are stored |
| `AUDITING_ENABLED` | false (upstream default) | Record the change history |

Feed addresses are entered by users and fetched by the server, so addresses that resolve to private, loopback or
link-local networks are refused unless `PLAN_ICS_ALLOW_PRIVATE_HOSTS` is set.

### Data

Three tables, none of them upstream's: `plan_calendars`, `plan_items`, `plan_item_time_entry`. No upstream table is
altered. They are removed with their user and organization through foreign keys. Dropping the three tables removes
the feature's data without touching anything else.

### Following upstream

Merge the upstream tag into the fork and raise `BASE_IMAGE` in `docker/fork/Dockerfile` and `docker/fork/build.sh`
to the same version. The fork's code lives in its own files; the upstream files it touches are:

- `resources/js/packages/ui/src/FullCalendar/TimeEntryCalendar.vue` – the two columns, dialogs and menus (the
  largest overlap; the additions are marked "Fork")
- `resources/js/packages/ui/src/FullCalendar/CalendarToolbar.vue`, `useCalendarGrid.ts` – a slot and one selector
- `resources/js/Pages/Calendar.vue`, `resources/js/Layouts/AppLayout.vue`, `resources/js/packages/ui/src/index.ts`
- `routes/api.php`, `app/Console/Kernel.php`, `app/Providers/AppServiceProvider.php`, `lang/en/exceptions.php`
- `composer.json` / `composer.lock` (adds `sabre/vobject`)

The generated API client (`resources/js/packages/api`) and `openapi.json` are not regenerated; the frontend calls the
plan endpoints through the client's axios instance.

## Not part of this

- Writing back to Zoho or Google (two-way sync). Imports are read-only.
- Tracking online calls automatically when they end.
- A feed of plan items for other calendar apps, and push notifications to phones.
- Sharing plan items between users.

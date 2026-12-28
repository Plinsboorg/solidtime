# Private projects (fork)

A project has one of three visibility levels:

| Level | Who sees the project, its tasks and its time entries |
| --- | --- |
| **Public** | Every member of the organization |
| **Team & management** | Its project members, plus managers, admins and the owner of the organization (upstream's non-public project, formerly labelled "Private") |
| **Private** | Only the person it belongs to. Nobody else, whatever their role: owner, admins and managers included |

## Rules

- Creating a project as Private makes it private to whoever creates it. An existing project can be made Private by
  anybody who can edit it, as long as nobody else tracks time on it and it has no other members. It then belongs to
  that person.
- Only the person a private project belongs to can track time on it. Nobody can book time of somebody else on it or
  move an entry of somebody else onto it (`private_project_of_other_user`). A private project has no other members.
- For everybody else the project does not exist: it is missing from project lists, time entry lists, reports, charts,
  exports, shared reports and the agent tools, and its ID answers 404. Totals in reports leave its time out.
- Shared (public) reports never contain private time, not even the time of the person who shared the report.
- When a person leaves the organization, or deletes their account, their private projects are deleted with all their
  tasks and time entries. Private data never passes to a placeholder or to whoever a placeholder is merged into.
- Time entries **without a project** are not private. Put private time on a private project.

## Limits

- Anyone with access to the server or the database can read everything. So can super admins in the admin panel
  (`/admin`) and its audit log.
- The organization export of the owner contains the private projects of the owner only, and an import of it creates
  them as Team & management projects (the export format has no field for it).

## How it works

Column `projects.private_user_id` (nullable, the user the project belongs to). Global scopes on `Project`,
`Task`, `ProjectMember` and `TimeEntry` (`app/Models/Scopes/`) hide the private projects of other users and
everything in them from every Eloquent query, so lists, reports, validation and route model binding all follow the
same rule. `App\Service\PrivateProjects` decides whom a query runs for:

- an authenticated user: their own private projects, nobody else's
- an HTTP request without a user (shared reports): no private project
- console, queue and scheduler: everything (system code)
- `PrivateProjects::bypass(fn () => ...)`: everything. Used by deleting an organization or a user, removing a member,
  placeholders and merging.

New code that queries the database directly (`DB::table`, `DB::select`) bypasses the scopes and has to apply the rule
itself. The only raw query on time entries today (`DashboardService::lastSevenDays`) reads the user's own entries.

API: `is_private` on the project resource and on `POST`/`PUT /projects`. Tests: `PrivateProjectEndpointTest`.

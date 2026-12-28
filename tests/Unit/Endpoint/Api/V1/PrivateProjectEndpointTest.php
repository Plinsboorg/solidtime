<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Enums\TimeEntryAggregationType;
use App\Enums\TimeEntryAggregationTypeInterval;
use App\Enums\Weekday;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Report;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\DeletionService;
use App\Service\Dto\ReportPropertiesDto;
use App\Service\MemberService;
use App\Service\PrivateProjects;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;

/**
 * Fork: private projects. A private project, its tasks and its time entries are visible to the user it belongs to
 * and to nobody else, whatever their role.
 */
class PrivateProjectEndpointTest extends ApiEndpointTestAbstract
{
    /**
     * The owner of the organization has a private project with a task and a time entry, plus a team project with
     * a time entry. The manager is the one that must not see the private parts.
     *
     * @return object{owner: User, ownerMember: Member, manager: User, managerMember: Member, organization: Organization, privateProject: Project, privateTask: Task, privateEntry: TimeEntry, teamProject: Project, teamEntry: TimeEntry}
     */
    private function scenario(): object
    {
        $data = $this->createUserWithRole(Role::Manager);
        $privateProject = Project::factory()->forOrganization($data->organization)->privateTo($data->owner)->create(['name' => 'Personal']);
        $privateTask = Task::factory()->forOrganization($data->organization)->forProject($privateProject)->create();
        $privateEntry = TimeEntry::factory()->forOrganization($data->organization)->forMember($data->ownerMember)
            ->forTask($privateTask)->startWithDuration(Carbon::now()->subHours(3), 3600)->create();
        $teamProject = Project::factory()->forOrganization($data->organization)->create(['name' => 'Work']);
        $teamEntry = TimeEntry::factory()->forOrganization($data->organization)->forMember($data->ownerMember)
            ->forProject($teamProject)->startWithDuration(Carbon::now()->subHours(5), 1800)->create();

        return (object) [
            'owner' => $data->owner,
            'ownerMember' => $data->ownerMember,
            'manager' => $data->user,
            'managerMember' => $data->member,
            'organization' => $data->organization,
            'privateProject' => $privateProject,
            'privateTask' => $privateTask,
            'privateEntry' => $privateEntry,
            'teamProject' => $teamProject,
            'teamEntry' => $teamEntry,
        ];
    }

    public function test_project_list_hides_private_projects_of_others_and_shows_own(): void
    {
        $s = $this->scenario();

        Passport::actingAs($s->manager);
        $response = $this->getJson(route('api.v1.projects.index', [$s->organization->getKey()]));
        $response->assertOk();
        $this->assertSame([$s->teamProject->getKey()], collect($response->json('data'))->pluck('id')->all());

        Passport::actingAs($s->owner);
        $response = $this->getJson(route('api.v1.projects.index', [$s->organization->getKey()]));
        $response->assertOk();
        $projects = collect($response->json('data'))->keyBy('id');
        $this->assertCount(2, $projects);
        $this->assertTrue($projects[$s->privateProject->getKey()]['is_private']);
        $this->assertFalse($projects[$s->privateProject->getKey()]['is_public']);
        $this->assertFalse($projects[$s->teamProject->getKey()]['is_private']);
    }

    public function test_private_project_of_other_user_can_not_be_read_changed_or_deleted(): void
    {
        $s = $this->scenario();
        Passport::actingAs($s->manager);

        $this->getJson(route('api.v1.projects.show', [$s->organization->getKey(), $s->privateProject->getKey()]))
            ->assertNotFound();
        $this->putJson(route('api.v1.projects.update', [$s->organization->getKey(), $s->privateProject->getKey()]), [
            'name' => 'Taken over',
            'color' => '#ef5350',
            'is_billable' => false,
            'client_id' => null,
            'is_private' => false,
        ])->assertNotFound();
        $this->deleteJson(route('api.v1.projects.destroy', [$s->organization->getKey(), $s->privateProject->getKey()]))
            ->assertNotFound();
        $this->getJson(route('api.v1.project-members.index', [$s->organization->getKey(), $s->privateProject->getKey()]))
            ->assertNotFound();

        $this->assertDatabaseHas('projects', [
            'id' => $s->privateProject->getKey(),
            'name' => 'Personal',
            'private_user_id' => $s->owner->getKey(),
        ]);
    }

    public function test_time_entries_of_private_projects_of_others_are_hidden_from_lists_and_reports(): void
    {
        $s = $this->scenario();

        Passport::actingAs($s->manager);
        $response = $this->getJson(route('api.v1.time-entries.index', [$s->organization->getKey()]));
        $response->assertOk();
        $this->assertSame([$s->teamEntry->getKey()], collect($response->json('data'))->pluck('id')->all());

        $response = $this->getJson(route('api.v1.time-entries.aggregate', [$s->organization->getKey(), 'group' => 'project']));
        $response->assertOk();
        $this->assertSame(1800, $response->json('data.seconds'));
        $this->assertSame([$s->teamProject->getKey()], collect($response->json('data.grouped_data'))->pluck('key')->all());

        $response = $this->getJson(route('api.v1.time-entries.index', [
            $s->organization->getKey(),
            'project_ids' => [$s->privateProject->getKey()],
        ]));
        $response->assertStatus(422);

        $response = $this->getJson(route('api.v1.tasks.index', [$s->organization->getKey()]));
        $response->assertOk();
        $this->assertSame([], collect($response->json('data'))->pluck('id')->all());

        $response = $this->getJson(route('api.v1.charts.latest-team-activity', ['organization' => $s->organization]));
        $response->assertOk();
        $this->assertSame([$s->teamEntry->getKey()], collect($response->json())->pluck('time_entry_id')->all());

        Passport::actingAs($s->owner);
        $response = $this->getJson(route('api.v1.time-entries.index', [$s->organization->getKey()]));
        $response->assertOk();
        $this->assertCount(2, $response->json('data'));
        $response = $this->getJson(route('api.v1.time-entries.aggregate', [$s->organization->getKey()]));
        $this->assertSame(5400, $response->json('data.seconds'));
    }

    public function test_time_entry_of_private_project_of_other_user_can_not_be_changed_or_deleted(): void
    {
        $s = $this->scenario();
        Passport::actingAs($s->manager);

        $this->putJson(route('api.v1.time-entries.update', [$s->organization->getKey(), $s->privateEntry->getKey()]), [
            'description' => 'seen',
        ])->assertNotFound();
        $this->deleteJson(route('api.v1.time-entries.destroy', [$s->organization->getKey(), $s->privateEntry->getKey()]))
            ->assertNotFound();
        $this->patchJson(route('api.v1.time-entries.update-multiple', [$s->organization->getKey()]), [
            'ids' => [$s->privateEntry->getKey()],
            'changes' => ['description' => 'seen'],
        ]);
        $this->deleteJson(route('api.v1.time-entries.destroy-multiple', [$s->organization->getKey(), 'ids' => [$s->privateEntry->getKey()]]));

        $this->assertDatabaseHas('time_entries', [
            'id' => $s->privateEntry->getKey(),
            'description' => $s->privateEntry->description,
        ]);
    }

    public function test_public_shared_report_does_not_contain_private_time_entries(): void
    {
        $s = $this->scenario();
        $reportDto = new ReportPropertiesDto;
        $reportDto->start = Carbon::now()->subDay();
        $reportDto->end = Carbon::now();
        $reportDto->group = TimeEntryAggregationType::Project;
        $reportDto->subGroup = TimeEntryAggregationType::Task;
        $reportDto->historyGroup = TimeEntryAggregationTypeInterval::Day;
        $reportDto->weekStart = Weekday::Monday;
        $reportDto->timezone = 'UTC';
        $report = Report::factory()->forOrganization($s->organization)->public()->create([
            'public_until' => null,
            'properties' => $reportDto,
        ]);

        $response = $this->getJson(route('api.v1.public.reports.show'), ['X-Api-Key' => $report->share_secret]);

        $response->assertOk();
        $this->assertSame(1800, $response->json('data.seconds'));
    }

    public function test_nobody_else_can_track_time_on_a_private_project(): void
    {
        $s = $this->scenario();

        // The manager does not even find the project
        Passport::actingAs($s->manager);
        $this->postJson(route('api.v1.time-entries.store', [$s->organization->getKey()]), [
            'member_id' => $s->managerMember->getKey(),
            'project_id' => $s->privateProject->getKey(),
            'start' => Carbon::now()->subHour()->toIso8601ZuluString(),
            'end' => Carbon::now()->toIso8601ZuluString(),
            'billable' => false,
        ])->assertStatus(422)->assertJsonValidationErrors(['project_id']);

        // The owner of the project can not book time of somebody else on it
        Passport::actingAs($s->owner);
        $this->postJson(route('api.v1.time-entries.store', [$s->organization->getKey()]), [
            'member_id' => $s->managerMember->getKey(),
            'project_id' => $s->privateProject->getKey(),
            'start' => Carbon::now()->subHour()->toIso8601ZuluString(),
            'end' => Carbon::now()->toIso8601ZuluString(),
            'billable' => false,
        ])->assertStatus(400)->assertJsonPath('key', 'private_project_of_other_user');

        // ... nor move an entry of somebody else onto it
        $managerEntry = TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->startWithDuration(Carbon::now()->subHours(8), 600)->create();
        $this->putJson(route('api.v1.time-entries.update', [$s->organization->getKey(), $managerEntry->getKey()]), [
            'project_id' => $s->privateProject->getKey(),
        ])->assertStatus(400)->assertJsonPath('key', 'private_project_of_other_user');

        // ... nor move a private entry to somebody else
        $this->putJson(route('api.v1.time-entries.update', [$s->organization->getKey(), $s->privateEntry->getKey()]), [
            'member_id' => $s->managerMember->getKey(),
        ])->assertStatus(400)->assertJsonPath('key', 'private_project_of_other_user');

        // Their own entries are fine
        $this->postJson(route('api.v1.time-entries.store', [$s->organization->getKey()]), [
            'member_id' => $s->ownerMember->getKey(),
            'project_id' => $s->privateProject->getKey(),
            'start' => Carbon::now()->subHour()->toIso8601ZuluString(),
            'end' => Carbon::now()->toIso8601ZuluString(),
            'billable' => false,
        ])->assertCreated();
    }

    public function test_a_private_project_has_no_other_members(): void
    {
        $s = $this->scenario();
        Passport::actingAs($s->owner);

        $this->postJson(route('api.v1.project-members.store', [$s->organization->getKey(), $s->privateProject->getKey()]), [
            'member_id' => $s->managerMember->getKey(),
        ])->assertStatus(400)->assertJsonPath('key', 'private_project_of_other_user');

        $response = $this->postJson(route('api.v1.project-members.store', [$s->organization->getKey(), $s->privateProject->getKey()]), [
            'member_id' => $s->ownerMember->getKey(),
        ]);
        $response->assertCreated();

        // The membership can not be reached by others through its ID
        Passport::actingAs($s->manager);
        $this->putJson(route('api.v1.project-members.update', [$s->organization->getKey(), $response->json('data.id')]), [
            'billable_rate' => 1000,
        ])->assertNotFound();
        $this->deleteJson(route('api.v1.project-members.destroy', [$s->organization->getKey(), $response->json('data.id')]))
            ->assertNotFound();
        $this->assertDatabaseHas('project_members', ['id' => $response->json('data.id')]);
    }

    public function test_project_can_be_created_private_and_made_private_or_not(): void
    {
        $s = $this->scenario();
        Passport::actingAs($s->manager);

        $response = $this->postJson(route('api.v1.projects.store', [$s->organization->getKey()]), [
            'name' => 'Manager private',
            'color' => '#ef5350',
            'is_billable' => false,
            'client_id' => null,
            'is_public' => true,
            'is_private' => true,
        ]);
        $response->assertCreated();
        $response->assertJsonPath('data.is_private', true);
        $response->assertJsonPath('data.is_public', false);
        $this->assertDatabaseHas('projects', [
            'id' => $response->json('data.id'),
            'private_user_id' => $s->manager->getKey(),
        ]);

        // The organization owner does not see the private project of the manager either
        Passport::actingAs($s->owner);
        $this->getJson(route('api.v1.projects.show', [$s->organization->getKey(), $response->json('data.id')]))
            ->assertNotFound();

        // A team project that only its owner tracks time on can be made private, and back
        $update = fn (bool $private) => $this->putJson(route('api.v1.projects.update', [$s->organization->getKey(), $s->teamProject->getKey()]), [
            'name' => 'Work',
            'color' => '#ef5350',
            'is_billable' => false,
            'client_id' => null,
            'is_private' => $private,
        ]);
        $update(true)->assertOk()->assertJsonPath('data.is_private', true);
        $update(false)->assertOk()->assertJsonPath('data.is_private', false);

        // ... but not once somebody else tracks time on it
        TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->forProject($s->teamProject)->startWithDuration(Carbon::now()->subHours(9), 600)->create();
        $update(true)->assertStatus(400)->assertJsonPath('key', 'project_can_not_be_made_private');
        $this->assertDatabaseHas('projects', ['id' => $s->teamProject->getKey(), 'private_user_id' => null]);
    }

    public function test_private_projects_leave_with_their_member(): void
    {
        $s = $this->scenario();
        $managerProject = Project::factory()->forOrganization($s->organization)->privateTo($s->manager)->create();
        ProjectMember::factory()->forProject($managerProject)->forMember($s->managerMember)->create();
        TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->forProject($managerProject)->startWithDuration(Carbon::now()->subHours(9), 600)->create();

        // Removed by the owner, whose own queries can not see the project
        Passport::actingAs($s->owner);
        $this->deleteJson(route('api.v1.members.destroy', [$s->organization->getKey(), $s->managerMember->getKey(), 'delete_related' => 'true']))
            ->assertNoContent();

        $this->assertDatabaseMissing('projects', ['id' => $managerProject->getKey()]);
        $this->assertDatabaseMissing('time_entries', ['project_id' => $managerProject->getKey()]);
        $this->assertDatabaseHas('projects', ['id' => $s->privateProject->getKey()]);
    }

    public function test_private_projects_are_not_passed_to_the_placeholder_of_a_member(): void
    {
        $s = $this->scenario();
        $managerProject = Project::factory()->forOrganization($s->organization)->privateTo($s->manager)->create();
        TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->forProject($managerProject)->startWithDuration(Carbon::now()->subHours(9), 600)->create();
        $teamEntry = TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->forProject($s->teamProject)->startWithDuration(Carbon::now()->subHours(10), 600)->create();

        app(MemberService::class)->makeMemberToPlaceholder($s->managerMember);

        $this->assertDatabaseMissing('projects', ['id' => $managerProject->getKey()]);
        $this->assertDatabaseHas('time_entries', ['id' => $teamEntry->getKey()]);
    }

    public function test_organization_with_private_projects_of_others_can_be_deleted_by_its_owner(): void
    {
        $s = $this->scenario();
        $managerProject = Project::factory()->forOrganization($s->organization)->privateTo($s->manager)->create();
        TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->forProject($managerProject)->startWithDuration(Carbon::now()->subHours(9), 600)->create();

        // Inside a request of the owner, whose own queries can not see the private project of the manager
        Passport::actingAs($s->owner);
        $this->getJson(route('api.v1.projects.index', [$s->organization->getKey()]))->assertOk();
        app(DeletionService::class)->deleteOrganization($s->organization);

        $this->assertDatabaseMissing('projects', ['organization_id' => $s->organization->getKey()]);
        $this->assertDatabaseMissing('time_entries', ['organization_id' => $s->organization->getKey()]);
    }

    public function test_user_with_private_projects_can_delete_their_account(): void
    {
        $s = $this->scenario();
        $managerProject = Project::factory()->forOrganization($s->organization)->privateTo($s->manager)->create();
        TimeEntry::factory()->forOrganization($s->organization)->forMember($s->managerMember)
            ->forProject($managerProject)->startWithDuration(Carbon::now()->subHours(9), 600)->create();

        Passport::actingAs($s->manager);
        app(DeletionService::class)->deleteUser($s->manager);

        $this->assertDatabaseMissing('users', ['id' => $s->manager->getKey()]);
        $this->assertDatabaseMissing('projects', ['id' => $managerProject->getKey()]);
    }

    public function test_system_code_sees_everything_and_bypass_works_inside_a_request(): void
    {
        $s = $this->scenario();

        // Console context (no HTTP route): no filter
        $this->assertSame(2, Project::query()->whereBelongsTo($s->organization, 'organization')->count());
        $this->assertSame(2, TimeEntry::query()->whereBelongsTo($s->organization, 'organization')->count());

        // A request of the manager: filtered, bypass sees everything
        Passport::actingAs($s->manager);
        $this->getJson(route('api.v1.projects.index', [$s->organization->getKey()]))->assertOk();
        $this->assertSame(1, Project::query()->whereBelongsTo($s->organization, 'organization')->count());
        $this->assertSame(1, TimeEntry::query()->whereBelongsTo($s->organization, 'organization')->count());
        $this->assertSame(0, Task::query()->whereBelongsTo($s->organization, 'organization')->count());
        $this->assertSame(2, PrivateProjects::bypass(fn () => Project::query()->whereBelongsTo($s->organization, 'organization')->count()));
    }
}

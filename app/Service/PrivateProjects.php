<?php

declare(strict_types=1);

namespace App\Service;

use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Scopes\PrivateProjectScope;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Fork: private projects.
 *
 * A project with a private_user_id belongs to that user alone: the project, its tasks and its time entries are
 * hidden from everybody else, whatever their role (owner, admin and manager included). The rule is applied as a
 * global scope on Project, Task and TimeEntry, so every Eloquent query (lists, reports, charts, exports, route model
 * binding, validation) follows it.
 *
 * Who the query runs for:
 * - an authenticated user: sees the private projects of their own and no other ones
 * - an HTTP request without a user (public shared reports): sees no private project at all
 * - console, queue and scheduler (no HTTP route): system code, sees everything
 * - code wrapped in bypass(): sees everything (deleting an organization, a member, reassigning entities)
 */
class PrivateProjects
{
    private static int $bypassDepth = 0;

    /**
     * Run code that has to see the private projects of everybody (system operations, never output to a user).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function bypass(Closure $callback): mixed
    {
        self::$bypassDepth++;
        try {
            return $callback();
        } finally {
            self::$bypassDepth--;
        }
    }

    /**
     * Null: no filter. Empty string: hide every private project. Otherwise: the ID of the user that may see their own.
     */
    public static function viewerId(): ?string
    {
        if (self::$bypassDepth > 0) {
            return null;
        }
        $userId = Auth::id();
        if ($userId !== null) {
            return (string) $userId;
        }
        if (self::inHttpRequest()) {
            return '';
        }

        return null;
    }

    private static function inHttpRequest(): bool
    {
        if (! app()->bound('request')) {
            return false;
        }

        return app('request')->route() !== null;
    }

    /**
     * Delete the private projects of a user in an organization, with their tasks, members and time entries.
     * Used when the user leaves the organization or deletes their account: private data does not pass to anybody.
     */
    public static function deleteOwnedBy(User $user, Organization $organization): void
    {
        self::bypass(function () use ($user, $organization): void {
            $projectIds = Project::query()
                ->whereBelongsTo($organization, 'organization')
                ->where('private_user_id', '=', $user->getKey())
                ->pluck('id');
            if ($projectIds->isEmpty()) {
                return;
            }
            TimeEntry::query()->whereIn('project_id', $projectIds)->delete();
            Task::query()->whereIn('project_id', $projectIds)->delete();
            ProjectMember::query()->whereIn('project_id', $projectIds)->delete();
            Project::query()->whereIn('id', $projectIds)->delete();
        });
    }

    /**
     * The project as stored, whether or not the current user may see it.
     */
    public static function findProjectUnscoped(?string $projectId): ?Project
    {
        if ($projectId === null) {
            return null;
        }

        /** @var Project|null $project */
        $project = Project::query()->withoutGlobalScope(PrivateProjectScope::class)->find($projectId);

        return $project;
    }
}

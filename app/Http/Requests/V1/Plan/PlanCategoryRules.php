<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Models\Organization;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * Validation rules of the "tracking category" (project, task, tags, billable) that plan items and plan calendars carry.
 * The visibility rules are the ones of time entries: an employee can only pick projects that are visible to them.
 *
 * @property Organization $organization Organization from model binding
 */
trait PlanCategoryRules
{
    /**
     * @return array<string, array<mixed>>
     */
    protected function categoryRules(): array
    {
        return [
            // ID of the project that tracked time of this item should go to
            'project_id' => [
                'nullable',
                'string',
                'required_with:task_id',
                ExistsEloquent::make(Project::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Project> $builder */
                    $builder = $builder->whereBelongsTo($this->organization, 'organization');

                    $permissionStore = app(PermissionStore::class);
                    if (! $permissionStore->has($this->organization, 'time-entries:create:all')
                        && ! $permissionStore->has($this->organization, 'projects:view:all')) {
                        $builder = $builder->visibleByEmployee(Auth::user());
                    }

                    return $builder;
                })->uuid(),
            ],
            // ID of the task that tracked time of this item should go to
            'task_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Task::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Task> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
                $this->taskBelongsToProjectRule($this->organization, 'project_id'),
            ],
            // List of tag IDs
            'tags' => [
                'nullable',
                'array',
            ],
            'tags.*' => [
                ExistsEloquent::make(Tag::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Tag> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
            ],
            // Whether time tracked for this item is billable
            'billable' => [
                'boolean',
            ],
        ];
    }
}

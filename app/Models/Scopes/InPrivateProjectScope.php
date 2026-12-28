<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Service\PrivateProjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Fork: hides tasks and time entries that belong to a private project of another user.
 * See App\Service\PrivateProjects.
 *
 * The check is a plain query builder subquery on purpose: an Eloquent whereHas('project') would apply the
 * project scope inside the subquery and turn the check into its opposite.
 *
 * @implements Scope<Model>
 */
class InPrivateProjectScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $viewerId = PrivateProjects::viewerId();
        if ($viewerId === null) {
            return;
        }
        $projectIdColumn = $model->qualifyColumn('project_id');
        $builder->whereNotExists(function (QueryBuilder $query) use ($projectIdColumn, $viewerId): void {
            $query->selectRaw('1')
                ->from('projects as private_projects')
                ->whereColumn('private_projects.id', $projectIdColumn)
                ->whereNotNull('private_projects.private_user_id');
            if ($viewerId !== '') {
                $query->where('private_projects.private_user_id', '!=', $viewerId);
            }
        });
    }
}

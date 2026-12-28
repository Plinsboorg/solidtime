<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Service\PrivateProjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Fork: hides the private projects of other users. See App\Service\PrivateProjects.
 *
 * @implements Scope<Model>
 */
class PrivateProjectScope implements Scope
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
        $column = $model->qualifyColumn('private_user_id');
        $builder->where(function (Builder $builder) use ($column, $viewerId): void {
            $builder->whereNull($column);
            if ($viewerId !== '') {
                $builder->orWhere($column, '=', $viewerId);
            }
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\TimeEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanItemLinkRequest extends BaseFormRequest
{
    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            // ID of one of your own time entries
            'time_entry_id' => [
                'required',
                'string',
                ExistsEloquent::make(TimeEntry::class, null, function (Builder $builder): Builder {
                    /** @var Builder<TimeEntry> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization')
                        ->where('user_id', '=', Auth::id());
                })->uuid(),
            ],
        ];
    }
}

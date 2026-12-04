<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanItemUpdateRequest extends BaseFormRequest
{
    use PlanItemRules;

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->itemRules(false), [
            // For an occurrence of a recurring item: apply the change to `this` occurrence only (default), to this and the `following` occurrences, or to `all` occurrences. A changed `rrule` always applies from this occurrence on
            'scope' => [
                'string',
                'in:this,following,all',
            ],
        ]);
    }
}

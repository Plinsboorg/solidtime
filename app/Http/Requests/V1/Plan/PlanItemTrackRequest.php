<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanItemTrackRequest extends BaseFormRequest
{
    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            // Start of the time entry (UTC). Defaults to the start of the plan item, for when things happened at a different time than planned
            'start' => [
                'nullable',
                'required_with:end',
                'date_format:Y-m-d\TH:i:s\Z',
            ],
            // End of the time entry (UTC). Defaults to the end of the plan item
            'end' => [
                'nullable',
                'date_format:Y-m-d\TH:i:s\Z',
                'after:start',
            ],
            // Description of the time entry. Defaults to the title of the plan item
            'description' => [
                'nullable',
                'string',
                'max:5000',
            ],
        ];
    }
}

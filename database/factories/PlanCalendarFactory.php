<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanCalendar;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanCalendar>
 */
class PlanCalendarFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->words(2, true),
            'color' => '#3b82f6',
            'source' => PlanCalendar::SOURCE_LOCAL,
            'is_visible' => true,
            'user_id' => User::factory(),
            'organization_id' => Organization::factory(),
        ];
    }

    public function forMember(Member $member): self
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $member->user_id,
            'organization_id' => $member->organization_id,
        ]);
    }

    public function ics(string $url = 'https://calendar.example.com/feed.ics'): self
    {
        return $this->state(fn (array $attributes): array => [
            'source' => PlanCalendar::SOURCE_ICS,
            'ics_url' => $url,
        ]);
    }
}

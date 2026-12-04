<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\PlanItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * An item of the Plan column: something that is supposed to happen (calendar event or reminder).
 * Plan items are private to their owner and never count as tracked time.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string|null $calendar_id
 * @property string $title
 * @property string|null $description
 * @property string|null $location
 * @property string|null $url
 * @property Carbon $start
 * @property Carbon $end
 * @property bool $all_day
 * @property string $kind
 * @property array<int>|null $reminders
 * @property string|null $project_id
 * @property string|null $task_id
 * @property array<string>|null $tags
 * @property bool $billable
 * @property bool $category_is_custom
 * @property string|null $external_uid
 * @property string|null $external_recurrence_id
 * @property string|null $external_hash
 * @property string|null $series_id
 * @property string|null $rrule
 * @property Carbon|null $series_original_start
 * @property-read int|null $time_entries_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User $user
 * @property-read Organization $organization
 * @property-read PlanCalendar|null $calendar
 * @property-read Project|null $project
 * @property-read Task|null $task
 * @property-read Collection<int, TimeEntry> $timeEntries
 *
 * @method static PlanItemFactory factory()
 * @method Builder<PlanItem> ownedBy(User $user, Organization $organization)
 * @method Builder<PlanItem> overlapping(Carbon $start, Carbon $end)
 */
class PlanItem extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<PlanItemFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    public const string KIND_EVENT = 'event';

    public const string KIND_REMINDER = 'reminder';

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'title' => 'string',
        'start' => 'datetime',
        'end' => 'datetime',
        'all_day' => 'bool',
        'reminders' => 'array',
        'tags' => 'array',
        'billable' => 'bool',
        'category_is_custom' => 'bool',
        'series_original_start' => 'datetime',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => self::KIND_EVENT,
        'all_day' => false,
        'billable' => false,
        'category_is_custom' => false,
    ];

    /**
     * @var array<string>
     */
    protected array $auditExclude = [
        'external_hash',
    ];

    public function getAuditOwnerUserId(): ?string
    {
        return $this->getAttributes()['user_id'] ?? null;
    }

    /**
     * Imported items mirror an external calendar: their time, title and text can not be edited here.
     */
    public function isExternal(): bool
    {
        return $this->external_uid !== null;
    }

    /**
     * Link of an online meeting (Zoom, Google Meet, Microsoft Teams, Zoho Meeting, ...), if the item has one.
     */
    public function meetingUrl(): ?string
    {
        $haystack = implode(' ', array_filter([$this->url, $this->location, $this->description]));
        if ($haystack === '') {
            return null;
        }
        $pattern = '~https?://(?:[\w-]+\.)*(?:zoom\.us|zoom\.com|meet\.google\.com|teams\.microsoft\.com|teams\.live\.com|meeting\.zoho\.(?:com|eu|in)|meet\.zoho\.(?:com|eu|in)|meet\.jit\.si|whereby\.com|webex\.com)/[^\s<>"\')\]]*~i';
        if (preg_match($pattern, $haystack, $matches) === 1) {
            return rtrim($matches[0], '.,;');
        }

        return null;
    }

    /**
     * @param  Builder<PlanItem>  $builder
     */
    public function scopeOwnedBy(Builder $builder, User $user, Organization $organization): void
    {
        $builder->where('plan_items.user_id', '=', $user->getKey())
            ->where('plan_items.organization_id', '=', $organization->getKey());
    }

    /**
     * Items that intersect the half-open range [start, end).
     *
     * @param  Builder<PlanItem>  $builder
     */
    public function scopeOverlapping(Builder $builder, Carbon $start, Carbon $end): void
    {
        $builder->where('plan_items.start', '<', $end)
            ->where('plan_items.end', '>', $start);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /**
     * @return BelongsTo<PlanCalendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(PlanCalendar::class, 'calendar_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /**
     * Time entries that were tracked for this plan item.
     *
     * @return BelongsToMany<TimeEntry, $this>
     */
    public function timeEntries(): BelongsToMany
    {
        return $this->belongsToMany(TimeEntry::class, 'plan_item_time_entry', 'plan_item_id', 'time_entry_id');
    }
}

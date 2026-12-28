<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\PlanCalendarFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A calendar of the Plan column. Calendars are private to their owner.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string $name
 * @property string $color
 * @property string $source
 * @property string|null $ics_url
 * @property bool $is_visible
 * @property string|null $project_id
 * @property string|null $task_id
 * @property array<string>|null $tags
 * @property bool $billable
 * @property Carbon|null $last_synced_at
 * @property string|null $last_sync_status
 * @property string|null $last_sync_error
 * @property string|null $sync_etag
 * @property string|null $sync_last_modified
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Organization $organization
 * @property-read Project|null $project
 * @property-read Task|null $task
 *
 * @method static PlanCalendarFactory factory()
 */
class PlanCalendar extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<PlanCalendarFactory> */
    use HasFactory;

    use HasUuids;

    public const string SOURCE_LOCAL = 'local';

    public const string SOURCE_ICS = 'ics';

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'name' => 'string',
        'color' => 'string',
        'ics_url' => 'encrypted',
        'is_visible' => 'bool',
        'tags' => 'array',
        'billable' => 'bool',
        'last_synced_at' => 'datetime',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'source' => self::SOURCE_LOCAL,
        'is_visible' => true,
        'billable' => false,
    ];

    /**
     * The feed URL is a secret and the sync state is noise.
     *
     * @var array<string>
     */
    protected array $auditExclude = [
        'ics_url',
        'last_synced_at',
        'last_sync_status',
        'last_sync_error',
        'sync_etag',
        'sync_last_modified',
    ];

    public function getAuditOwnerUserId(): ?string
    {
        return $this->getAttributes()['user_id'] ?? null;
    }

    public function isReadOnly(): bool
    {
        return $this->source !== self::SOURCE_LOCAL;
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
     * @return HasMany<PlanItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PlanItem::class, 'calendar_id');
    }
}

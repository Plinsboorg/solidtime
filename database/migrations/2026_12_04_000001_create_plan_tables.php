<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables of the "Plan" calendar column (fork-only feature).
 * They are kept separate from the upstream tables on purpose: nothing here alters an upstream table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_calendars', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnUpdate()->cascadeOnDelete();
            $table->uuid('organization_id');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('name', 255);
            $table->string('color', 16);
            // "local" calendars are edited in solidtime, "ics" calendars are read-only imports of an iCal feed
            $table->string('source', 16)->default('local');
            // Encrypted (the URL of a private iCal feed is a secret)
            $table->text('ics_url')->nullable();
            $table->boolean('is_visible')->default(true);
            // Default tracking category for plan items of this calendar
            $table->uuid('project_id')->nullable();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnUpdate()->nullOnDelete();
            $table->uuid('task_id')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks')->cascadeOnUpdate()->nullOnDelete();
            $table->jsonb('tags')->nullable();
            $table->boolean('billable')->default(false);
            // Sync state
            $table->dateTime('last_synced_at')->nullable();
            $table->string('last_sync_status', 16)->nullable();
            $table->text('last_sync_error')->nullable();
            $table->string('sync_etag', 512)->nullable();
            $table->string('sync_last_modified', 128)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'organization_id']);
        });

        Schema::create('plan_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnUpdate()->cascadeOnDelete();
            $table->uuid('organization_id');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnUpdate()->cascadeOnDelete();
            $table->uuid('calendar_id')->nullable();
            $table->foreign('calendar_id')->references('id')->on('plan_calendars')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('title', 500);
            $table->text('description')->nullable();
            $table->string('location', 1000)->nullable();
            $table->string('url', 2000)->nullable();
            // UTC. For all-day items: midnight of the first day up to midnight after the last day (floating dates).
            $table->dateTime('start');
            $table->dateTime('end');
            $table->boolean('all_day')->default(false);
            // "event" or "reminder"
            $table->string('kind', 16)->default('event');
            // Minutes before the start at which the owner wants to be reminded
            $table->jsonb('reminders')->nullable();
            // Tracking category (copied into the time entry by "Track this")
            $table->uuid('project_id')->nullable();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnUpdate()->nullOnDelete();
            $table->uuid('task_id')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks')->cascadeOnUpdate()->nullOnDelete();
            $table->jsonb('tags')->nullable();
            $table->boolean('billable')->default(false);
            // Set once the owner changed the tracking category by hand, so calendar defaults no longer apply
            $table->boolean('category_is_custom')->default(false);
            // Identity of an imported item inside its calendar
            $table->string('external_uid', 1000)->nullable();
            $table->string('external_recurrence_id', 64)->nullable();
            $table->string('external_hash', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'organization_id', 'start']);
            $table->index(['user_id', 'organization_id', 'end']);
            $table->unique(['calendar_id', 'external_uid', 'external_recurrence_id'], 'plan_items_external_unique');
        });

        Schema::create('plan_item_time_entry', function (Blueprint $table): void {
            // A time entry is linked to at most one plan item, a plan item can have several time entries
            $table->uuid('time_entry_id')->primary();
            $table->foreign('time_entry_id')->references('id')->on('time_entries')->cascadeOnUpdate()->cascadeOnDelete();
            $table->uuid('plan_item_id');
            $table->foreign('plan_item_id')->references('id')->on('plan_items')->cascadeOnUpdate()->cascadeOnDelete();
            $table->dateTime('created_at')->nullable();

            $table->index('plan_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_item_time_entry');
        Schema::dropIfExists('plan_items');
        Schema::dropIfExists('plan_calendars');
    }
};

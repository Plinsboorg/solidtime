<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring local plan items. Every occurrence is a row of its own (like the occurrences of imported calendars),
 * the rows of one recurring item share a series_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_items', function (Blueprint $table): void {
            $table->uuid('series_id')->nullable();
            // RFC 5545 recurrence rule of the series, for example "FREQ=WEEKLY;BYDAY=MO,WE"
            $table->string('rrule', 500)->nullable();
            // Start of the occurrence as the rule scheduled it (stays the same when the occurrence is moved)
            $table->dateTime('series_original_start')->nullable();

            $table->index(['series_id', 'series_original_start']);
        });
    }

    public function down(): void
    {
        Schema::table('plan_items', function (Blueprint $table): void {
            $table->dropIndex(['series_id', 'series_original_start']);
            $table->dropColumn(['series_id', 'rrule', 'series_original_start']);
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fork: private projects. A project with a private_user_id is visible to that user only (with its tasks and time
 * entries), whatever the role of anybody else. See App\Service\PrivateProjects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->uuid('private_user_id')->nullable();
            // Restrict: the private projects of a user are deleted explicitly before the user goes away
            $table->foreign('private_user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->index('private_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropForeign(['private_user_id']);
            $table->dropIndex(['private_user_id']);
            $table->dropColumn('private_user_id');
        });
    }
};

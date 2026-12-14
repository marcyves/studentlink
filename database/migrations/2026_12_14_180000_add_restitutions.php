<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rubrics', function (Blueprint $table) {
            $table->string('kind')->default('peer')->after('project_id');
            $table->unique(['project_id', 'kind']);
        });

        Schema::create('restitution_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('draft');
            $table->timestamp('launched_at')->nullable();
            $table->timestamps();

            $table->unique('project_id');
        });

        Schema::create('restitution_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restitution_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('round');
            $table->foreignId('consultant_group_id')->constrained('groups')->cascadeOnDelete();
            $table->foreignId('direction_group_id')->constrained('groups')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['restitution_plan_id', 'round', 'consultant_group_id'], 'restitution_pair_consultant_unique');
            $table->unique(['restitution_plan_id', 'round', 'direction_group_id'], 'restitution_pair_direction_unique');
        });

        Schema::table('peer_evaluations', function (Blueprint $table) {
            $table->foreignId('restitution_pair_id')
                ->nullable()
                ->after('reviewee_user_id')
                ->constrained('restitution_pairs')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('peer_evaluations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('restitution_pair_id');
        });

        Schema::dropIfExists('restitution_pairs');
        Schema::dropIfExists('restitution_plans');

        Schema::table('rubrics', function (Blueprint $table) {
            $table->dropUnique(['project_id', 'kind']);
            $table->dropColumn('kind');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restitution_pairs', function (Blueprint $table) {
            $table->unsignedSmallInteger('active_round')->nullable()->after('round');
            $table->timestamp('retired_at')->nullable()->after('direction_group_id');
        });

        DB::table('restitution_pairs')->update([
            'active_round' => DB::raw('round'),
        ]);

        Schema::table('restitution_pairs', function (Blueprint $table) {
            $table->dropUnique('restitution_pair_consultant_unique');
            $table->dropUnique('restitution_pair_direction_unique');
            $table->unique(
                ['restitution_plan_id', 'active_round', 'consultant_group_id'],
                'restitution_pair_consultant_live_unique',
            );
            $table->unique(
                ['restitution_plan_id', 'active_round', 'direction_group_id'],
                'restitution_pair_direction_live_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('restitution_pairs', function (Blueprint $table) {
            $table->dropUnique('restitution_pair_consultant_live_unique');
            $table->dropUnique('restitution_pair_direction_live_unique');
        });

        DB::table('restitution_pairs')->whereNotNull('retired_at')->delete();

        Schema::table('restitution_pairs', function (Blueprint $table) {
            $table->dropColumn(['active_round', 'retired_at']);
            $table->unique(
                ['restitution_plan_id', 'round', 'consultant_group_id'],
                'restitution_pair_consultant_unique',
            );
            $table->unique(
                ['restitution_plan_id', 'round', 'direction_group_id'],
                'restitution_pair_direction_unique',
            );
        });
    }
};

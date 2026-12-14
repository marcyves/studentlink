<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('subject_mode')->default('shared')->after('deliverable_type');
            $table->string('subject_file_path')->nullable()->after('subject_mode');
            $table->string('subject_original_name')->nullable()->after('subject_file_path');
        });

        Schema::table('groups', function (Blueprint $table) {
            $table->string('subject_file_path')->nullable()->after('invite_code');
            $table->string('subject_original_name')->nullable()->after('subject_file_path');
        });
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn(['subject_file_path', 'subject_original_name']);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['subject_mode', 'subject_file_path', 'subject_original_name']);
        });
    }
};

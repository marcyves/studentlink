<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->foreignId('submitted_by')
                ->nullable()
                ->after('group_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        Schema::create('submission_archives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('submission_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('archived');
            $table->string('url', 2048)->nullable();
            $table->string('file_path')->nullable();
            $table->string('original_name')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('archived_at');
            $table->timestamps();
        });

        Schema::create('submission_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['submission_id', 'user_id']);
        });

        $postedByCreator = DB::table('submissions')
            ->join('groups', 'groups.id', '=', 'submissions.group_id')
            ->where('submissions.status', 'submitted')
            ->whereNull('submissions.submitted_by')
            ->select('submissions.id', 'groups.created_by')
            ->get();

        foreach ($postedByCreator as $row) {
            DB::table('submissions')
                ->where('id', $row->id)
                ->update(['submitted_by' => $row->created_by]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_change_requests');
        Schema::dropIfExists('submission_archives');

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
        });
    }
};

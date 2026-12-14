<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studentlink_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_upload_megabytes')->default(20);
        });
    }

    public function down(): void
    {
        Schema::table('studentlink_settings', function (Blueprint $table) {
            $table->dropColumn('max_upload_megabytes');
        });
    }
};

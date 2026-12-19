<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agency_requests', function (Blueprint $table) {
            $table->dropColumn(['father_name', 'father_job']);
        });
    }

    public function down(): void
    {
        Schema::table('agency_requests', function (Blueprint $table) {
            $table->string('father_name');
            $table->string('father_job');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('transaction_id', 100)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('payments')->whereRaw('CHAR_LENGTH(transaction_id) > 50')->exists()) {
            throw new RuntimeException('Cannot shrink payment transaction IDs while values exceed 50 characters.');
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->string('transaction_id', 50)->change();
        });
    }
};

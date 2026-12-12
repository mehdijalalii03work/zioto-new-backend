<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('api_token')->select('id')->chunkById(1000, function (Collection $users): void {
            DB::table('users')->whereIn('id', $users->pluck('id'))->update(['api_token' => null]);
        });
    }

    public function down(): void
    {
        // Plaintext tokens are intentionally not recoverable.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('serial_prefix', 30)->nullable();
        });

        $prefixCounts = [];

        DB::table('rahkaran_serials')
            ->select(['product_id', 'serial'])
            ->orderBy('id')
            ->cursor()
            ->each(function (object $serial) use (&$prefixCounts): void {
                if (! preg_match('/^([a-z]+)(?=\d)/i', $serial->serial, $matches)) {
                    return;
                }

                $prefix = strtolower($matches[1]);
                $prefixCounts[$serial->product_id][$prefix] = ($prefixCounts[$serial->product_id][$prefix] ?? 0) + 1;
            });

        foreach ($prefixCounts as $productId => $counts) {
            arsort($counts);
            $prefixes = array_keys($counts);
            $mostCommonCount = reset($counts);

            if (($counts[$prefixes[1] ?? ''] ?? 0) === $mostCommonCount) {
                continue;
            }

            DB::table('products')
                ->where('id', $productId)
                ->whereNull('serial_prefix')
                ->update(['serial_prefix' => $prefixes[0]]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('serial_prefix');
        });
    }
};

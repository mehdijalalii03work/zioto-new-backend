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
        Schema::table('shipping_methods', function (Blueprint $table): void {
            $table->string('display_name', 100)->nullable()->after('name');
        });

        DB::table('shipping_methods')->where('code', 'tipax')->update([
            'name' => 'ارسال به آدرس (تیپاکس)',
            'display_name' => 'ارسال به آدرس',
        ]);
        DB::table('shipping_methods')->where('code', 'digiexpress_address')->update([
            'name' => 'ارسال به آدرس (دیجی‌اکسپرس)',
            'display_name' => 'ارسال به آدرس',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('shipping_methods')->where('code', 'tipax')->update(['name' => 'تیپاکس']);
        DB::table('shipping_methods')->where('code', 'digiexpress_address')->update(['name' => 'ارسال به آدرس']);

        Schema::table('shipping_methods', function (Blueprint $table): void {
            $table->dropColumn('display_name');
        });
    }
};

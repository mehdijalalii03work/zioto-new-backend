<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gmail_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->nullable();
            $table->text('refresh_token');
            $table->string('history_id')->nullable();
            $table->timestamp('watch_expires_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('parspack_invoices', function (Blueprint $table): void {
            $table->id();
            $table->string('invoice_number')->unique();
            $table->string('gmail_message_id')->unique();
            $table->string('subject')->nullable();
            $table->string('service_name')->nullable();
            $table->unsignedBigInteger('amount_toman')->nullable();
            $table->string('status')->default('unpaid');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parspack_invoices');
        Schema::dropIfExists('gmail_connections');
    }
};

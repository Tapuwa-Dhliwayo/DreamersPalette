<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_editorial_passes', function (Blueprint $table) {
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->boolean('pause_requested')->default(false);
            $table->unsignedBigInteger('active_request_id')->nullable();
            $table->longText('pending_reply')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->index(['connection_id', 'status', 'id']);
            $table->index(['status', 'retry_at', 'lease_until']);
            $table->index(['author_id', 'acknowledged_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('studio_editorial_passes', function (Blueprint $table) {
            $table->dropIndex(['connection_id', 'status', 'id']);
            $table->dropIndex(['status', 'retry_at', 'lease_until']);
            $table->dropIndex(['author_id', 'acknowledged_at', 'status']);
            $table->dropColumn(['retry_at', 'lease_until', 'retry_count', 'pause_requested', 'active_request_id', 'pending_reply', 'acknowledged_at']);
        });
    }
};
